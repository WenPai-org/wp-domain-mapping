<?php
/**
 * WordPress runtime hooks and URL sanitization helpers for WP_Domain_Mapping_Dual_Host.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Dual_Host_Hooks_Trait {

	/**
	 * Registers early admin, login, frontend, and URL generation hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'login_init', array( $this, 'enforce_runtime_routing' ), 1 );
		add_action( 'admin_init', array( $this, 'enforce_runtime_routing' ), 1 );
		add_action( 'template_redirect', array( $this, 'enforce_runtime_routing' ), 1 );

		add_filter( 'admin_url', array( $this, 'filter_admin_url' ), 20, 3 );
		add_filter( 'login_url', array( $this, 'filter_login_url' ), 20, 1 );
		add_filter( 'site_url', array( $this, 'filter_site_url_for_auth' ), 20, 4 );
	}

	/**
	 * Enforces dual-host routing during WordPress runtime and unhooks legacy admin redirects when active.
	 *
	 * @return void
	 */
	public function enforce_runtime_routing() {
		$blog_id = function_exists( 'get_current_blog_id' ) ? max( 1, (int) get_current_blog_id() ) : 1;
		$hosts   = self::get_site_hosts( $blog_id );
		if ( ! $hosts['dual_host_active'] ) {
			return;
		}

		if ( class_exists( 'WP_Domain_Mapping_Core' ) ) {
			$core = WP_Domain_Mapping_Core::get_instance();
			remove_action( 'admin_init', array( $core, 'redirect_admin' ), 10 );
			remove_action( 'login_head', array( $core, 'redirect_login_to_orig' ), 10 );
		}

		$decision = self::evaluate_request( array( 'blog_id' => $blog_id ) );
		if ( 'pass' !== $decision['action'] && ! empty( $decision['target_url'] ) ) {
			wp_redirect( $decision['target_url'], $decision['status_code'] );
			exit;
		}
	}

	/**
	 * Rewrites generated admin_url() links to use admin_host when dual-host is active.
	 *
	 * @param string   $url     Generated admin URL.
	 * @param string   $path    Relative path.
	 * @param int|null $blog_id Target blog ID.
	 * @return string
	 */
	public function filter_admin_url( $url, $path = '', $blog_id = null ) {
		$target_blog = $blog_id ? (int) $blog_id : ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 );
		return self::rewrite_url_host_for_admin( (string) $url, $target_blog );
	}

	/**
	 * Rewrites generated login_url() links to use admin_host when dual-host is active.
	 *
	 * @param string $login_url Generated login URL.
	 * @return string
	 */
	public function filter_login_url( $login_url ) {
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		return self::rewrite_url_host_for_admin( (string) $login_url, $blog_id );
	}

	/**
	 * Rewrites site_url() for login/login_post/admin schemes when dual-host is active.
	 *
	 * @param string      $url     Generated site URL.
	 * @param string      $path    Path relative to site URL.
	 * @param string|null $scheme  URL scheme context.
	 * @param int|null    $blog_id Blog ID.
	 * @return string
	 */
	public function filter_site_url_for_auth( $url, $path = '', $scheme = null, $blog_id = null ) {
		if ( ! in_array( $scheme, array( 'login', 'login_post', 'admin' ), true ) ) {
			return $url;
		}
		$target_blog = $blog_id ? (int) $blog_id : ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 );
		return self::rewrite_url_host_for_admin( (string) $url, $target_blog );
	}

	/**
	 * Strips port suffix and normalizes an HTTP Host header.
	 *
	 * @param string $host Raw HTTP_HOST value.
	 * @return string
	 */
	private static function strip_port( $host ) {
		$host = strtolower( trim( (string) $host ) );
		if ( '' === $host || false !== strpos( $host, '/' ) ) {
			return '';
		}
		return (string) preg_replace( '/:\d+$/', '', $host );
	}

	/**
	 * Sanitizes REQUEST_URI to prevent CRLF injection and protocol-relative open redirects.
	 *
	 * @param string $uri Raw REQUEST_URI.
	 * @return string
	 */
	private static function sanitize_relative_uri( $uri ) {
		$uri = str_replace( array( "\r", "\n", "\0" ), '', (string) $uri );
		return '/' . ltrim( $uri, "/\\ \t" );
	}

	/**
	 * Preserves subdirectory blog path when redirecting to a shared original network domain.
	 *
	 * @param string $safe_uri Sanitized URI.
	 * @param array  $hosts    Resolved site hosts.
	 * @return string
	 */
	private static function build_admin_uri( $safe_uri, array $hosts ) {
		$orig_path = $hosts['original_path'];
		if ( '/' !== $orig_path && $hosts['admin_host'] === $hosts['original_domain'] && 0 !== strpos( $safe_uri, $orig_path ) ) {
			return rtrim( $orig_path, '/' ) . $safe_uri;
		}
		return $safe_uri;
	}

	/**
	 * Strips subdirectory blog path prefix when redirecting public traffic to a root mapped domain.
	 *
	 * @param string $safe_uri Sanitized URI.
	 * @param string $path     Blog original path.
	 * @return string
	 */
	private static function strip_blog_path_prefix( $safe_uri, $path ) {
		if ( '/' !== $path && '' !== $path && 0 === strpos( $safe_uri, $path ) ) {
			return '/' . ltrim( substr( $safe_uri, strlen( $path ) ), '/' );
		}
		return $safe_uri;
	}

	/**
	 * Rewrites the host and scheme of an admin/login URL to match active admin_host.
	 *
	 * @param string $url     Absolute URL.
	 * @param int    $blog_id Target blog ID.
	 * @return string
	 */
	private static function rewrite_url_host_for_admin( $url, $blog_id ) {
		$hosts = self::get_site_hosts( $blog_id );
		if ( ! $hosts['dual_host_active'] || '' === $hosts['admin_host'] ) {
			return $url;
		}
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return $url;
		}
		$scheme = $hosts['force_admin_https'] ? 'https' : ( isset( $parsed['scheme'] ) ? $parsed['scheme'] : 'https' );
		$path   = isset( $parsed['path'] ) ? $parsed['path'] : '/';
		$query  = isset( $parsed['query'] ) ? '?' . $parsed['query'] : '';

		return $scheme . '://' . $hosts['admin_host'] . $path . $query;
	}

	/**
	 * Formats a standardized routing decision structure.
	 *
	 * @param string      $action      Decision action.
	 * @param string|null $target_url  Redirect URL if any.
	 * @param int         $status_code HTTP status code.
	 * @param array       $hosts       Site hosts record.
	 * @param string      $kind        Classified request kind.
	 * @param string      $reason      Decision reason code.
	 * @return array{action:string,target_url:string|null,status_code:int,public_host:string,admin_host:string,request_kind:string,reason:string}
	 */
	private static function decision( $action, $target_url, $status_code, array $hosts, $kind, $reason ) {
		return array(
			'action'       => (string) $action,
			'target_url'   => $target_url,
			'status_code'  => (int) $status_code,
			'public_host'  => (string) $hosts['public_host'],
			'admin_host'   => (string) $hosts['admin_host'],
			'request_kind' => (string) $kind,
			'reason'       => (string) $reason,
		);
	}
}
