<?php
/**
 * Clean-room Cross-Domain SSO for WP Domain Mapping v3.0.
 *
 * Implements a security-first HMAC-SHA256 single-use token exchange protocol
 * across mapped independent domains without fragile hidden iframes.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-v3-cross-domain-sso-hooks.php';

class WPDM_V3_Cross_Domain_SSO {

	use WPDM_V3_Cross_Domain_SSO_Hooks_Trait;

	/** Network site option storing SSO configuration. */
	const OPTION_KEY = 'dm_sso_settings';

	/** Network site option storing per-network CSPRNG signing key. */
	const SIGNING_KEY_OPTION = 'dm_sso_signing_key';

	/** REST API namespace. */
	const REST_NAMESPACE = 'wp-domain-mapping/v1';

	/** Query parameter carrying signed one-time SSO token. */
	const QUERY_TOKEN = 'wpdm_sso';

	/** Query parameter initiating subsite-to-main-site SSO handoff. */
	const QUERY_INIT = 'wpdm_sso_init';

	/** @var self|null */
	private static $instance = null;

	/** @var callable|null Optional clock override for deterministic unit tests. */
	private static $clock = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->register_hooks();
	}

	/** Overrides Unix timestamp clock in tests; pass null to restore time(). */
	public static function set_clock( ?callable $clock ): void {
		self::$clock = $clock;
	}

	/** Returns current Unix timestamp. */
	public static function now(): int {
		return null !== self::$clock ? (int) call_user_func( self::$clock ) : time();
	}

	/** Default safe opt-in configuration. */
	public static function default_settings(): array {
		return array(
			'enabled'              => false,
			'token_ttl'            => 120,
			'sync_logout'          => true,
			'show_login_button'    => false,
			'button_label'         => __( '主站账号登录', 'wp-domain-mapping' ),
			'allowed_blog_ids'     => array(),
			'shared_cookie_domain' => '',
			'rate_limit_per_min'   => 30,
		);
	}

	/** Validates a strict RFC hostname (no scheme, port, path, userinfo, or IP literal). */
	public static function validate_hostname( string $host ): string {
		$host = strtolower( trim( $host ) );
		if ( '' === $host || strlen( $host ) > 253 ) {
			return '';
		}
		if ( false !== strpos( $host, '://' ) || false !== strpos( $host, '/' ) || false !== strpos( $host, ':' ) || false !== strpos( $host, '@' ) ) {
			return '';
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		if ( ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/', $host ) ) {
			return '';
		}
		return $host;
	}

	/** Sanitizes and clamps settings array cleanly. */
	public static function sanitize_settings( array $raw ): array {
		$defaults = self::default_settings();
		$ttl      = isset( $raw['token_ttl'] ) ? (int) $raw['token_ttl'] : (int) $defaults['token_ttl'];
		$ttl      = max( 60, min( 300, $ttl ) );

		$rate = isset( $raw['rate_limit_per_min'] ) ? (int) $raw['rate_limit_per_min'] : (int) $defaults['rate_limit_per_min'];
		$rate = max( 10, min( 120, $rate ) );

		$raw_label = isset( $raw['button_label'] ) ? sanitize_text_field( (string) $raw['button_label'] ) : '';
		$label     = '' !== $raw_label ? mb_substr( $raw_label, 0, 48 ) : (string) $defaults['button_label'];

		$blog_ids = array();
		if ( isset( $raw['allowed_blog_ids'] ) ) {
			$items = is_array( $raw['allowed_blog_ids'] )
				? $raw['allowed_blog_ids']
				: ( preg_split( '/[\s,，]+/', (string) $raw['allowed_blog_ids'], -1, PREG_SPLIT_NO_EMPTY ) ?: array() );
			foreach ( $items as $item ) {
				$raw_item = trim( (string) $item );
				if ( preg_match( '/^\d+$/', $raw_item ) ) {
					$bid = (int) $raw_item;
					if ( $bid > 0 ) {
						$blog_ids[ $bid ] = $bid;
					}
				}
			}
			ksort( $blog_ids );
		}

		$cookie_raw    = isset( $raw['shared_cookie_domain'] ) ? trim( (string) $raw['shared_cookie_domain'] ) : '';
		$cookie_domain = '' !== $cookie_raw ? self::validate_hostname( $cookie_raw ) : '';

		return array(
			'enabled'              => ! empty( $raw['enabled'] ),
			'token_ttl'            => $ttl,
			'sync_logout'          => array_key_exists( 'sync_logout', $raw ) ? (bool) $raw['sync_logout'] : (bool) $defaults['sync_logout'],
			'show_login_button'    => ! empty( $raw['show_login_button'] ),
			'button_label'         => $label,
			'allowed_blog_ids'     => array_values( $blog_ids ),
			'shared_cookie_domain' => $cookie_domain,
			'rate_limit_per_min'   => $rate,
		);
	}

	/** Returns normalized settings from network option dm_sso_settings. */
	public static function get_settings(): array {
		$stored = function_exists( 'get_site_option' ) ? get_site_option( self::OPTION_KEY, array() ) : array();
		$stored = is_array( $stored ) ? $stored : array();
		return self::sanitize_settings( array_merge( self::default_settings(), $stored ) );
	}

	/** Validates and persists network option dm_sso_settings. */
	public static function update_settings( array $raw ) {
		$cookie_raw = isset( $raw['shared_cookie_domain'] ) ? trim( (string) $raw['shared_cookie_domain'] ) : '';
		if ( '' !== $cookie_raw && '' === self::validate_hostname( $cookie_raw ) ) {
			return new WP_Error(
				'dm_sso_invalid_cookie_domain',
				__( '共享根域名格式无效，请填写合法域名且不要包含协议、端口或路径。', 'wp-domain-mapping' ),
				array( 'status' => 400 )
			);
		}
		$clean = self::sanitize_settings( $raw );
		if ( function_exists( 'update_site_option' ) ) {
			update_site_option( self::OPTION_KEY, $clean );
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'dm_sso_cookie_cfg', 'domain_mapping' );
		}
		return $clean;
	}

	/** Returns true only when cross-domain SSO is explicitly enabled. */
	public static function is_enabled(): bool {
		$settings = self::get_settings();
		return ! empty( $settings['enabled'] );
	}

	/** Resolves shared cookie domain (`.root`) only when enabled and host matches root on a dot boundary. */
	public static function resolve_cookie_domain( string $host, ?array $settings = null ): string {
		$cfg  = null !== $settings ? self::sanitize_settings( $settings ) : self::get_settings();
		$root = (string) ( $cfg['shared_cookie_domain'] ?? '' );
		$host = strtolower( rtrim( trim( $host ), '.' ) );
		if ( empty( $cfg['enabled'] ) || '' === $root || '' === $host ) {
			return '';
		}
		if ( $host === $root || ( strlen( $host ) > strlen( $root ) + 1 && '.' . $root === substr( $host, -( strlen( $root ) + 1 ) ) ) ) {
			return '.' . $root;
		}
		return '';
	}

	/** Derives per-network HMAC signing secret from wp_salt('auth') + network key. */
	private static function get_signing_secret(): string {
		$net_key = function_exists( 'get_site_option' ) ? (string) get_site_option( self::SIGNING_KEY_OPTION, '' ) : '';
		if ( strlen( $net_key ) < 32 ) {
			$net_key = bin2hex( random_bytes( 32 ) );
			if ( function_exists( 'update_site_option' ) ) {
				update_site_option( self::SIGNING_KEY_OPTION, $net_key );
			}
		}
		$salt = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : ( defined( 'AUTH_SALT' ) ? (string) AUTH_SALT : '' );
		return hash_hmac( 'sha256', 'wpdm_v3_sso_key|' . $net_key, $salt );
	}

	/** Builds site transient key for single-use token record. */
	private static function token_transient_key( string $token_id ): string {
		return 'dm_sso_tok_' . substr( hash( 'sha256', $token_id ), 0, 32 );
	}

	/** Checks whether target blog exists, is active, and passes allowed_blog_ids filter. */
	public static function is_allowed_blog( int $blog_id ): bool {
		if ( $blog_id <= 0 ) {
			return false;
		}
		$site = function_exists( 'get_site' ) ? get_site( $blog_id ) : ( function_exists( 'get_blog_details' ) ? get_blog_details( $blog_id ) : null );
		if ( ! is_object( $site ) ) {
			return false;
		}
		if ( ! empty( $site->deleted ) || ! empty( $site->archived ) || ! empty( $site->spam ) ) {
			return false;
		}
		$allowed = self::get_settings()['allowed_blog_ids'];
		return empty( $allowed ) || in_array( $blog_id, $allowed, true );
	}

	/** Returns normalized allowed hostnames for a blog (mapped domains + registered domain). */
	public static function get_allowed_hosts_for_blog( int $blog_id ): array {
		global $wpdb;
		if ( $blog_id <= 0 ) {
			return array();
		}
		$hosts = array();
		if ( function_exists( 'dm_get_domains_by_blog_id' ) ) {
			foreach ( (array) dm_get_domains_by_blog_id( $blog_id ) as $row ) {
				if ( is_object( $row ) && ! empty( $row->domain ) ) {
					$hosts[] = strtolower( rtrim( (string) $row->domain, '.' ) );
				}
			}
		}
		$details = function_exists( 'get_blog_details' ) ? get_blog_details( $blog_id ) : null;
		if ( is_object( $details ) ) {
			if ( ! empty( $details->domain ) ) {
				$hosts[] = strtolower( rtrim( (string) $details->domain, '.' ) );
			}
			foreach ( array( 'siteurl', 'home' ) as $url_prop ) {
				if ( ! empty( $details->$url_prop ) ) {
					$uhost = wp_parse_url( (string) $details->$url_prop, PHP_URL_HOST );
					if ( is_string( $uhost ) && '' !== $uhost ) {
						$hosts[] = strtolower( rtrim( $uhost, '.' ) );
					}
				}
			}
		}
		$site = function_exists( 'get_site' ) ? get_site( $blog_id ) : null;
		if ( is_object( $site ) && ! empty( $site->domain ) ) {
			$hosts[] = strtolower( rtrim( (string) $site->domain, '.' ) );
		} elseif ( empty( $hosts ) && is_object( $wpdb ) && ! empty( $wpdb->blogs ) ) {
			$orig = $wpdb->get_row( $wpdb->prepare( "SELECT domain FROM {$wpdb->blogs} WHERE blog_id = %d LIMIT 1", $blog_id ) );
			if ( is_object( $orig ) && ! empty( $orig->domain ) ) {
				$hosts[] = strtolower( rtrim( (string) $orig->domain, '.' ) );
			}
		}
		if ( class_exists( 'WP_Domain_Mapping_Dual_Host' ) ) {
			$policy = WP_Domain_Mapping_Dual_Host::get_network_policy();
			if ( ! empty( $policy['enabled'] ) ) {
				$dh = WP_Domain_Mapping_Dual_Host::get_site_hosts( $blog_id );
				if ( ! empty( $dh['admin_host'] ) ) {
					$hosts[] = strtolower( rtrim( (string) $dh['admin_host'], '.' ) );
				}
			}
		}
		return array_values( array_unique( array_filter( $hosts ) ) );
	}

	/** Strictly validates redirect URL against target blog mapped/registered host allowlist. */
	public static function is_allowed_redirect_url( string $url, int $blog_id ): bool {
		$url = trim( $url );
		if ( '' === $url || $blog_id <= 0 ) {
			return false;
		}
		if ( preg_match( '/[\x00-\x1F\x7F\\\\]/', $url ) || 0 === strpos( $url, '//' ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( rtrim( (string) $parts['host'], '.' ) ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$allowed = self::get_allowed_hosts_for_blog( $blog_id );
		return in_array( $host, $allowed, true );
	}

	/** Resolves canonical default redirect URL for target blog (mapped primary first). */
	public static function resolve_default_redirect_url( int $blog_id ): string {
		$scheme = ( function_exists( 'is_ssl' ) && is_ssl() ) ? 'https://' : 'http://';
		if ( function_exists( 'dm_get_domains_by_blog_id' ) ) {
			$rows = (array) dm_get_domains_by_blog_id( $blog_id );
			foreach ( $rows as $row ) {
				if ( is_object( $row ) && ! empty( $row->domain ) && 1 === (int) ( $row->active ?? 0 ) ) {
					return $scheme . strtolower( rtrim( (string) $row->domain, '.' ) ) . '/';
				}
			}
		}
		$site = function_exists( 'get_site' ) ? get_site( $blog_id ) : ( function_exists( 'get_blog_details' ) ? get_blog_details( $blog_id ) : null );
		if ( is_object( $site ) && ! empty( $site->domain ) ) {
			$path = ! empty( $site->path ) ? '/' . ltrim( (string) $site->path, '/' ) : '/';
			return $scheme . strtolower( rtrim( (string) $site->domain, '.' ) ) . $path;
		}
		return '';
	}

	/** Issues a 32-byte CSPRNG + HMAC-SHA256 signed single-use token stored in site transient. */
	public static function issue_token( int $user_id, int $target_blog_id, string $redirect_to = '' ) {
		if ( $user_id <= 0 ) {
			return new WP_Error( 'dm_sso_invalid_user', __( '用户身份无效，无法签发单点登录令牌。', 'wp-domain-mapping' ), array( 'status' => 401 ) );
		}
		if ( ! self::is_allowed_blog( $target_blog_id ) ) {
			return new WP_Error( 'dm_sso_invalid_blog', __( '目标站点不存在、已停用或未在允许列表中。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}
		$target_url = '' !== trim( $redirect_to ) ? trim( $redirect_to ) : self::resolve_default_redirect_url( $target_blog_id );
		if ( ! self::is_allowed_redirect_url( $target_url, $target_blog_id ) ) {
			return new WP_Error( 'dm_sso_invalid_redirect', __( '跳转地址不在目标站点受信任域名白名单内。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
		}

		$settings = self::get_settings();
		$now      = self::now();
		$ttl      = (int) $settings['token_ttl'];
		$exp      = $now + $ttl;
		$token_id = bin2hex( random_bytes( 32 ) );
		$payload  = $token_id . '.' . $target_blog_id . '.' . $exp;
		$sig      = hash_hmac( 'sha256', $payload, self::get_signing_secret() );

		$record = array(
			'token_id'       => $token_id,
			'user_id'        => $user_id,
			'target_blog_id' => $target_blog_id,
			'redirect_to'    => $target_url,
			'issued_at'      => $now,
			'expires_at'     => $exp,
		);
		if ( function_exists( 'set_site_transient' ) ) {
			set_site_transient( self::token_transient_key( $token_id ), $record, $ttl );
		}

		return $payload . '.' . $sig;
	}

	/** Verifies HMAC, expiry, blog match, and atomically burns transient BEFORE returning user_id. */
	public static function consume_token( string $signed_token, int $expected_blog_id = 0 ) {
		$signed_token = trim( $signed_token );
		if ( ! preg_match( '/^([a-f0-9]{64})\.(\d+)\.(\d+)\.([a-f0-9]{64})$/', $signed_token, $m ) ) {
			return new WP_Error( 'dm_sso_invalid_token', __( '单点登录令牌格式无效。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
		}
		$token_id      = $m[1];
		$token_blog_id = (int) $m[2];
		$expires_at    = (int) $m[3];
		$provided_sig  = $m[4];

		$expected_sig = hash_hmac( 'sha256', "{$token_id}.{$token_blog_id}.{$expires_at}", self::get_signing_secret() );
		if ( ! hash_equals( $expected_sig, $provided_sig ) ) {
			return new WP_Error( 'dm_sso_invalid_signature', __( '单点登录令牌签名校验失败。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}
		if ( $expected_blog_id > 0 && $token_blog_id !== $expected_blog_id ) {
			return new WP_Error( 'dm_sso_blog_mismatch', __( '单点登录令牌与当前目标站点不匹配。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}

		$tkey = self::token_transient_key( $token_id );
		$now  = self::now();
		if ( $now > $expires_at ) {
			if ( function_exists( 'delete_site_transient' ) ) {
				delete_site_transient( $tkey );
			}
			return new WP_Error( 'dm_sso_token_expired', __( '单点登录令牌已过期，请重新发起登录。', 'wp-domain-mapping' ), array( 'status' => 401 ) );
		}

		$record = function_exists( 'get_site_transient' ) ? get_site_transient( $tkey ) : false;
		if ( ! is_array( $record ) ) {
			return new WP_Error( 'dm_sso_token_replayed', __( '单点登录令牌已失效或已被使用。', 'wp-domain-mapping' ), array( 'status' => 409 ) );
		}

		// Atomic burn BEFORE returning user_id guarantees single-use replay protection.
		$burned = function_exists( 'delete_site_transient' ) ? (bool) delete_site_transient( $tkey ) : false;
		if ( ! $burned ) {
			return new WP_Error( 'dm_sso_token_replayed', __( '单点登录令牌已被消费。', 'wp-domain-mapping' ), array( 'status' => 409 ) );
		}

		if ( empty( $record['token_id'] ) || ! hash_equals( (string) $record['token_id'], $token_id ) ) {
			return new WP_Error( 'dm_sso_invalid_token', __( '单点登录令牌校验不一致。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}
		if ( (int) ( $record['expires_at'] ?? 0 ) < $now ) {
			return new WP_Error( 'dm_sso_token_expired', __( '单点登录令牌已过期。', 'wp-domain-mapping' ), array( 'status' => 401 ) );
		}
		$rec_blog_id  = (int) ( $record['target_blog_id'] ?? 0 );
		$rec_user_id  = (int) ( $record['user_id'] ?? 0 );
		$rec_redirect = (string) ( $record['redirect_to'] ?? '' );
		if ( $rec_user_id <= 0 || $rec_blog_id !== $token_blog_id || ! self::is_allowed_blog( $rec_blog_id ) || ! self::is_allowed_redirect_url( $rec_redirect, $rec_blog_id ) ) {
			return new WP_Error( 'dm_sso_invalid_token', __( '单点登录令牌载荷无效。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}
		if ( function_exists( 'get_userdata' ) ) {
			$user_obj = get_userdata( $rec_user_id );
			if ( ! $user_obj || ( function_exists( 'is_user_spammy' ) && is_user_spammy( $user_obj ) ) ) {
				return new WP_Error( 'dm_sso_invalid_user', __( '目标账号不存在或状态异常。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
			}
		}

		return array(
			'user_id'        => $rec_user_id,
			'target_blog_id' => $rec_blog_id,
			'redirect_to'    => $rec_redirect,
		);
	}

	/** Transient-backed 60s sliding-window rate limiter per IP + route. */
	public static function check_rate_limit( string $ip, string $route ) {
		$ip    = '' !== trim( $ip ) ? trim( $ip ) : 'unknown';
		$route = sanitize_key( $route );
		$limit = (int) self::get_settings()['rate_limit_per_min'];
		$now   = self::now();
		$key   = 'dm_sso_rl_' . substr( hash( 'sha256', $route . '|' . $ip ), 0, 24 );

		$raw  = function_exists( 'get_site_transient' ) ? get_site_transient( $key ) : array();
		$hits = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $ts ) {
				if ( (int) $ts > ( $now - 60 ) ) {
					$hits[] = (int) $ts;
				}
			}
		}

		if ( count( $hits ) >= $limit ) {
			return new WP_Error(
				'dm_sso_rate_limited',
				__( '单点登录请求过于频繁，请稍后再试。', 'wp-domain-mapping' ),
				array( 'status' => 429, 'retry_after' => max( 1, 60 - ( $now - (int) min( $hits ) ) ) )
			);
		}

		$hits[] = $now;
		if ( function_exists( 'set_site_transient' ) ) {
			set_site_transient( $key, $hits, 60 );
		}
		return true;
	}

	/** Builds target URL carrying one-time signed token query parameter. */
	public static function build_sso_url( string $signed_token, int $target_blog_id, string $redirect_to = '' ): string {
		$base = '' !== trim( $redirect_to ) ? trim( $redirect_to ) : self::resolve_default_redirect_url( $target_blog_id );
		if ( '' === $base ) {
			return '';
		}
		if ( function_exists( 'add_query_arg' ) ) {
			return (string) add_query_arg( self::QUERY_TOKEN, $signed_token, $base );
		}
		$parts = explode( '#', $base, 2 );
		$frag  = isset( $parts[1] ) ? '#' . $parts[1] : '';
		return $parts[0] . ( false === strpos( $parts[0], '?' ) ? '?' : '&' ) . self::QUERY_TOKEN . '=' . rawurlencode( $signed_token ) . $frag;
	}
}
