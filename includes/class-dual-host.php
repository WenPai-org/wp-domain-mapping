<?php
/**
 * Public/Admin Dual-Host routing policy for ICP-verified and cross-border networks.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-dual-host-hooks.php';

/**
 * Dual-host policy configuration and pure request routing evaluator.
 */
class WP_Domain_Mapping_Dual_Host {

	use WP_Domain_Mapping_Dual_Host_Hooks_Trait;

	/** Site option storing network-wide dual-host policy defaults. */
	const NETWORK_POLICY_OPTION = 'dm_dual_host_policy';

	/** Site option storing per-blog admin_host overrides: array<int, string>. */
	const SITE_ADMIN_HOSTS_OPTION = 'dm_site_admin_hosts';

	/** Optional per-blog option fallback key for admin_host. */
	const BLOG_ADMIN_HOST_OPTION = 'dm_admin_host';

	/**
	 * Singleton instance.
	 *
	 * @var WP_Domain_Mapping_Dual_Host|null
	 */
	private static $instance = null;

	/**
	 * Returns singleton instance and registers runtime hooks.
	 *
	 * @return WP_Domain_Mapping_Dual_Host
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->register_hooks();
	}

	/**
	 * Returns normalized network-level dual-host policy settings.
	 *
	 * @return array{enabled:bool,network_admin_host:string,block_public_login:bool,force_admin_https:bool,redirect_public_from_admin_host:bool}
	 */
	public static function get_network_policy() {
		$raw = function_exists( 'get_site_option' ) ? get_site_option( self::NETWORK_POLICY_OPTION, array() ) : array();
		$raw = is_array( $raw ) ? $raw : array();

		return array(
			'enabled'                         => ! empty( $raw['enabled'] ),
			'network_admin_host'              => isset( $raw['network_admin_host'] ) ? trim( (string) $raw['network_admin_host'] ) : '',
			'block_public_login'              => array_key_exists( 'block_public_login', $raw ) ? (bool) $raw['block_public_login'] : true,
			'force_admin_https'               => array_key_exists( 'force_admin_https', $raw ) ? (bool) $raw['force_admin_https'] : true,
			'redirect_public_from_admin_host' => array_key_exists( 'redirect_public_from_admin_host', $raw ) ? (bool) $raw['redirect_public_from_admin_host'] : true,
		);
	}

	/**
	 * Validates and saves network-level dual-host policy settings.
	 *
	 * @param array $raw Raw policy fields.
	 * @return array|WP_Error Saved policy array or WP_Error on invalid host template.
	 */
	public static function update_network_policy( array $raw ) {
		$current    = self::get_network_policy();
		$admin_host = array_key_exists( 'network_admin_host', $raw )
			? strtolower( trim( (string) $raw['network_admin_host'] ) )
			: $current['network_admin_host'];

		if ( '' !== $admin_host && 'original' !== $admin_host ) {
			$probe_host = str_replace( array( '{blog_id}', '{subdomain}' ), array( '2', 'sub2' ), $admin_host );
			$validation = WP_Domain_Mapping_Checker::validate_bindable_host( $probe_host );
			if ( ! $validation['valid'] ) {
				return new WP_Error(
					'dm_invalid_network_admin_host',
					implode( ' ', $validation['errors'] ),
					array( 'status' => 400 )
				);
			}
		}

		$clean = array(
			'enabled'                         => array_key_exists( 'enabled', $raw ) ? (bool) $raw['enabled'] : $current['enabled'],
			'network_admin_host'              => $admin_host,
			'block_public_login'              => array_key_exists( 'block_public_login', $raw ) ? (bool) $raw['block_public_login'] : $current['block_public_login'],
			'force_admin_https'               => array_key_exists( 'force_admin_https', $raw ) ? (bool) $raw['force_admin_https'] : $current['force_admin_https'],
			'redirect_public_from_admin_host' => array_key_exists( 'redirect_public_from_admin_host', $raw ) ? (bool) $raw['redirect_public_from_admin_host'] : $current['redirect_public_from_admin_host'],
		);

		update_site_option( self::NETWORK_POLICY_OPTION, $clean );

		return $clean;
	}

	/**
	 * Sets or clears a per-site dedicated admin_host.
	 *
	 * @param int    $blog_id    Target blog ID.
	 * @param string $admin_host Valid hostname, or empty string to remove override.
	 * @return string|WP_Error Normalized saved host (or empty string) or WP_Error.
	 */
	public static function set_site_admin_host( $blog_id, $admin_host ) {
		$blog_id    = max( 1, (int) $blog_id );
		$admin_host = trim( (string) $admin_host );

		$map      = function_exists( 'get_site_option' ) ? get_site_option( self::SITE_ADMIN_HOSTS_OPTION, array() ) : array();
		$map      = is_array( $map ) ? $map : array();
		$old_host = isset( $map[ $blog_id ] ) ? strtolower( trim( (string) $map[ $blog_id ] ) ) : '';

		if ( '' === $admin_host ) {
			unset( $map[ $blog_id ] );
			update_site_option( self::SITE_ADMIN_HOSTS_OPTION, $map );
			if ( function_exists( 'delete_blog_option' ) ) {
				delete_blog_option( $blog_id, self::BLOG_ADMIN_HOST_OPTION );
			}
			dm_clear_domain_cache( $blog_id, '' !== $old_host ? array( $old_host ) : array() );
			return '';
		}

		$validation = WP_Domain_Mapping_Checker::validate_bindable_host( $admin_host );
		if ( ! $validation['valid'] ) {
			return new WP_Error(
				'dm_invalid_admin_host',
				implode( ' ', $validation['errors'] ),
				array( 'status' => 400 )
			);
		}

		$normalized      = $validation['domain'];
		$map[ $blog_id ] = $normalized;
		update_site_option( self::SITE_ADMIN_HOSTS_OPTION, $map );
		if ( function_exists( 'update_blog_option' ) ) {
			update_blog_option( $blog_id, self::BLOG_ADMIN_HOST_OPTION, $normalized );
		}
		dm_clear_domain_cache( $blog_id, array_values( array_filter( array( $old_host, $normalized ) ) ) );

		return $normalized;
	}

	/**
	 * Resolves original_domain, public_host, admin_host, and active dual-host policy for a blog.
	 *
	 * @param int $blog_id Target blog ID.
	 * @return array<string, mixed>
	 */
	public static function get_site_hosts( $blog_id ) {
		$blog_id = max( 1, (int) $blog_id );
		$policy  = self::get_network_policy();
		$blog    = self::fetch_blog_record( $blog_id );

		$original_domain = isset( $blog['domain'] ) ? strtolower( (string) $blog['domain'] ) : '';
		$original_path   = isset( $blog['path'] ) && '' !== (string) $blog['path'] ? (string) $blog['path'] : '/';

		$rows           = ( function_exists( 'dm_table_exists' ) && ! dm_table_exists( 'domains' ) )
			? array()
			: dm_get_domains_by_blog_id( $blog_id );
		$rows           = is_array( $rows ) ? $rows : array();
		$primary_domain = null;
		$mapped_domains = array();

		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) || empty( $row->domain ) ) {
				continue;
			}
			$dom              = strtolower( (string) $row->domain );
			$is_primary       = ! empty( $row->active );
			$mapped_domains[] = array(
				'domain'     => $dom,
				'is_primary' => $is_primary,
				'active'     => $is_primary ? 1 : 0,
			);
			if ( $is_primary && null === $primary_domain ) {
				$primary_domain = $dom;
			}
		}

		$public_host = $primary_domain;
		if ( null === $public_host && ! empty( $mapped_domains ) && get_site_option( 'dm_no_primary_domain', 0 ) ) {
			$public_host = $mapped_domains[0]['domain'];
		}
		if ( null === $public_host || '' === $public_host ) {
			$public_host = $original_domain;
		}

		$site_override = self::read_site_override_host( $blog_id );
		$admin_host    = '';

		if ( '' !== $site_override ) {
			$admin_host = $site_override;
		} elseif ( $policy['enabled'] && '' !== $policy['network_admin_host'] ) {
			$admin_host = self::expand_network_admin_host( $policy['network_admin_host'], $blog_id, $original_domain );
		}

		return array(
			'blog_id'                         => $blog_id,
			'original_domain'                 => $original_domain,
			'original_path'                   => $original_path,
			'primary_domain'                  => $primary_domain,
			'mapped_domains'                  => $mapped_domains,
			'public_host'                     => (string) $public_host,
			'admin_host'                      => (string) $admin_host,
			'site_admin_host_override'        => $site_override,
			'dual_host_active'                => ( '' !== $admin_host ),
			'block_public_login'              => $policy['block_public_login'],
			'force_admin_https'               => $policy['force_admin_https'],
			'redirect_public_from_admin_host' => $policy['redirect_public_from_admin_host'],
		);
	}

	/**
	 * Evaluates an HTTP request against the site's Public/Admin dual-host policy.
	 *
	 * @param array $context Optional keys: blog_id, request_host, request_uri, is_ssl, is_main_site, permanent_redirect.
	 * @return array{action:string,target_url:string|null,status_code:int,public_host:string,admin_host:string,request_kind:string,reason:string}
	 */
	public static function evaluate_request( array $context = array() ) {
		$blog_id      = isset( $context['blog_id'] )
			? max( 1, (int) $context['blog_id'] )
			: ( function_exists( 'get_current_blog_id' ) ? max( 1, (int) get_current_blog_id() ) : 1 );
		$raw_host     = isset( $context['request_host'] )
			? (string) $context['request_host']
			: ( isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '' );
		$request_host = self::strip_port( $raw_host );
		$raw_uri      = isset( $context['request_uri'] )
			? (string) $context['request_uri']
			: ( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/' );
		$safe_uri     = self::sanitize_relative_uri( $raw_uri );
		$is_ssl       = array_key_exists( 'is_ssl', $context )
			? (bool) $context['is_ssl']
			: ( function_exists( 'is_ssl' ) && is_ssl() );
		$is_main      = array_key_exists( 'is_main_site', $context )
			? (bool) $context['is_main_site']
			: ( function_exists( 'is_main_site' ) && is_main_site( $blog_id ) );
		$permanent    = array_key_exists( 'permanent_redirect', $context )
			? (bool) $context['permanent_redirect']
			: (bool) get_site_option( 'dm_301_redirect', 0 );

		$hosts = self::get_site_hosts( $blog_id );
		$kind  = self::classify_request_uri( $safe_uri );

		if ( ! $hosts['dual_host_active'] || '' === $request_host ) {
			return self::decision( 'pass', null, 200, $hosts, $kind, 'dual_host_inactive' );
		}
		if ( 'exempt' === $kind ) {
			return self::decision( 'pass', null, 200, $hosts, $kind, 'exempt_endpoint' );
		}

		if ( 'admin' === $kind ) {
			$scheme = ( $hosts['force_admin_https'] || $is_ssl ) ? 'https' : 'http';
			if ( $request_host !== $hosts['admin_host'] && $hosts['block_public_login'] ) {
				$target_uri = self::build_admin_uri( $safe_uri, $hosts );
				return self::decision( 'redirect_to_admin_host', $scheme . '://' . $hosts['admin_host'] . $target_uri, 302, $hosts, $kind, 'public_host_admin_blocked' );
			}
			if ( $request_host === $hosts['admin_host'] && $hosts['force_admin_https'] && ! $is_ssl ) {
				return self::decision( 'redirect_to_admin_host', 'https://' . $hosts['admin_host'] . $safe_uri, 302, $hosts, $kind, 'admin_host_https_enforced' );
			}
			return self::decision( 'pass', null, 200, $hosts, $kind, 'on_admin_host' );
		}

		if ( $is_main ) {
			return self::decision( 'pass', null, 200, $hosts, $kind, 'main_site_public_exempt' );
		}

		if (
			$hosts['redirect_public_from_admin_host'] &&
			'' !== $hosts['public_host'] &&
			$hosts['public_host'] !== $hosts['admin_host'] &&
			$request_host === $hosts['admin_host']
		) {
			$scheme     = $is_ssl ? 'https' : 'http';
			$public_uri = self::strip_blog_path_prefix( $safe_uri, $hosts['original_path'] );
			$code       = $permanent ? 301 : 302;
			return self::decision( 'redirect_to_public_host', $scheme . '://' . $hosts['public_host'] . $public_uri, $code, $hosts, $kind, 'admin_host_public_traffic_redirected' );
		}

		return self::decision( 'pass', null, 200, $hosts, $kind, 'on_public_host' );
	}

	/**
	 * Classifies a sanitized request URI into 'admin', 'exempt', or 'public'.
	 *
	 * @param string $uri Relative URI starting with '/'.
	 * @return string
	 */
	public static function classify_request_uri( $uri ) {
		$parts = explode( '?', (string) $uri, 2 );
		$path  = strtolower( $parts[0] );
		$query = isset( $parts[1] ) ? $parts[1] : '';

		if (
			false !== strpos( $path, '/wp-admin/admin-ajax.php' ) ||
			0 === strpos( $path, '/wp-json/' ) ||
			'/wp-json' === $path ||
			false !== strpos( $path, '/wp-cron.php' ) ||
			false !== strpos( $path, '/xmlrpc.php' )
		) {
			return 'exempt';
		}

		if ( '' !== $query ) {
			parse_str( $query, $qvars );
			if ( isset( $qvars['dm'] ) || isset( $qvars['wpdm_sso'] ) || isset( $qvars['wpdm_sso_init'] ) || isset( $qvars['rest_route'] ) || ( isset( $qvars['preview'] ) && 'true' === (string) $qvars['preview'] ) || isset( $qvars['customize_changeset_uuid'] ) ) {
				return 'exempt';
			}
		}

		if (
			false !== strpos( $path, '/wp-login.php' ) ||
			'/wp-admin' === $path ||
			0 === strpos( $path, '/wp-admin/' ) ||
			(bool) preg_match( '#^/[^/]+/wp-admin(?:/|$)#', $path )
		) {
			return 'admin';
		}

		return 'public';
	}

	/**
	 * Reads explicit site-level admin_host override if valid.
	 *
	 * @param int $blog_id Blog ID.
	 * @return string
	 */
	private static function read_site_override_host( $blog_id ) {
		$map       = function_exists( 'get_site_option' ) ? get_site_option( self::SITE_ADMIN_HOSTS_OPTION, array() ) : array();
		$candidate = ( is_array( $map ) && ! empty( $map[ $blog_id ] ) ) ? (string) $map[ $blog_id ] : '';
		if ( '' === $candidate && function_exists( 'get_blog_option' ) ) {
			$candidate = (string) get_blog_option( $blog_id, self::BLOG_ADMIN_HOST_OPTION, '' );
		}
		if ( '' === $candidate ) {
			return '';
		}
		$valid = WP_Domain_Mapping_Checker::validate_bindable_host( $candidate );
		return $valid['valid'] ? $valid['domain'] : '';
	}

	/**
	 * Expands network_admin_host template ('original', '{blog_id}', '{subdomain}', or literal host).
	 *
	 * @param string $template        Configured network template.
	 * @param int    $blog_id         Blog ID.
	 * @param string $original_domain Blog's original domain.
	 * @return string
	 */
	private static function expand_network_admin_host( $template, $blog_id, $original_domain ) {
		if ( 'original' === $template ) {
			$check = WP_Domain_Mapping_Checker::validate_bindable_host( $original_domain );
			return $check['valid'] ? $check['domain'] : '';
		}

		$sub      = preg_replace( '/[^a-z0-9-]/', '', strtolower( (string) explode( '.', $original_domain )[0] ) );
		$expanded = str_replace(
			array( '{blog_id}', '{subdomain}' ),
			array( (string) $blog_id, '' !== $sub ? $sub : 'site' . $blog_id ),
			$template
		);
		$check    = WP_Domain_Mapping_Checker::validate_bindable_host( $expanded );

		return $check['valid'] ? $check['domain'] : '';
	}

	/**
	 * Fetches basic blog domain/path details without requiring full multisite bootstrap in unit tests.
	 *
	 * @param int $blog_id Blog ID.
	 * @return array{domain:string,path:string}
	 */
	private static function fetch_blog_record( $blog_id ) {
		if ( function_exists( 'get_site' ) ) {
			$site = get_site( $blog_id );
			if ( is_object( $site ) && ! empty( $site->domain ) ) {
				return array(
					'domain' => (string) $site->domain,
					'path'   => isset( $site->path ) ? (string) $site->path : '/',
				);
			}
		}

		global $wpdb;
		if ( is_object( $wpdb ) && ! empty( $wpdb->blogs ) ) {
			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT domain, path FROM {$wpdb->blogs} WHERE blog_id = %d LIMIT 1", $blog_id )
			);
			if ( is_object( $row ) && ! empty( $row->domain ) ) {
				return array(
					'domain' => (string) $row->domain,
					'path'   => isset( $row->path ) ? (string) $row->path : '/',
				);
			}
		}

		return array( 'domain' => '', 'path' => '/' );
	}
}
