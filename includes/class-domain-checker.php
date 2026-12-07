<?php
/**
 * Domain syntax, network conflict, sunrise.php, DNS, and HTTPS precheck service.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-domain-checker-probes.php';

/**
 * Lightweight, mockable domain precheck and anti-SSRF validator.
 */
class WP_Domain_Mapping_Checker {

	use WP_Domain_Mapping_Checker_Probes_Trait;

	/** Reserved or internal TLD labels forbidden from custom domain binding. */
	const RESERVED_TLDS = array(
		'localhost',
		'local',
		'internal',
		'invalid',
		'test',
		'example',
		'lan',
		'corp',
		'home',
		'arpa',
		'onion',
	);

	/**
	 * Normalizes a raw domain string into lowercase ASCII/Punycode host form.
	 *
	 * @param string $raw_domain Raw domain or URL input.
	 * @return string
	 */
	public static function normalize_domain( $raw_domain ) {
		$domain = trim( (string) $raw_domain );
		$domain = preg_replace( '#^https?://#i', '', $domain );
		$domain = rtrim( (string) $domain, '/' );
		$domain = strtolower( $domain );

		if ( '' !== $domain && function_exists( 'idn_to_ascii' ) && preg_match( '/[^\x20-\x7e]/', $domain ) ) {
			$ascii = defined( 'INTL_IDNA_VARIANT_UTS46' )
				? idn_to_ascii( $domain, 0, INTL_IDNA_VARIANT_UTS46 )
				: idn_to_ascii( $domain );
			if ( false !== $ascii && '' !== $ascii ) {
				$domain = strtolower( $ascii );
			}
		}

		return $domain;
	}

	/**
	 * Validates that a host is a public, RFC-compliant bindable domain (not IP/internal).
	 *
	 * @param string $raw_domain Raw candidate domain.
	 * @return array{valid:bool,domain:string,error_code:string|null,errors:string[],is_ip:bool,is_internal:bool}
	 */
	public static function validate_bindable_host( $raw_domain ) {
		$raw = trim( (string) $raw_domain );
		if ( '' === $raw ) {
			return self::invalid_host_result( '', 'empty_domain', __( '域名不能为空。', 'wp-domain-mapping' ) );
		}

		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $raw ) && ! preg_match( '#^https?://#i', $raw ) ) {
			return self::invalid_host_result( $raw, 'invalid_scheme', __( '仅支持 HTTP/HTTPS 协议头或纯域名。', 'wp-domain-mapping' ) );
		}

		$stripped = rtrim( (string) preg_replace( '#^https?://#i', '', $raw ), '/' );
		if ( '' === $stripped ) {
			return self::invalid_host_result( '', 'empty_domain', __( '域名不能为空。', 'wp-domain-mapping' ) );
		}

		if ( preg_match( '#[/\?\#@\\\\\s]#', $stripped ) ) {
			return self::invalid_host_result( $stripped, 'path_or_userinfo_forbidden', __( '绑定域名不能包含路径、查询参数或用户信息。', 'wp-domain-mapping' ) );
		}

		$unbracketed = trim( $stripped, '[]' );
		if ( false !== filter_var( $unbracketed, FILTER_VALIDATE_IP ) ) {
			return self::invalid_host_result( $unbracketed, 'ip_address_forbidden', __( '禁止直接绑定 IPv4 或 IPv6 地址。', 'wp-domain-mapping' ), true, false );
		}

		if ( false !== strpos( $stripped, ':' ) || false !== strpos( $stripped, '[' ) || false !== strpos( $stripped, ']' ) ) {
			return self::invalid_host_result( $stripped, 'port_or_ipv6_forbidden', __( '绑定域名不能包含端口号或 IPv6 字面量。', 'wp-domain-mapping' ), true, false );
		}

		$domain = self::normalize_domain( $stripped );
		if ( preg_match( '/^[0-9.]+$/', $domain ) ) {
			return self::invalid_host_result( $domain, 'ip_address_forbidden', __( '禁止绑定纯数字或 IP 格式主机名。', 'wp-domain-mapping' ), true, false );
		}

		if ( strlen( $domain ) > 253 ) {
			return self::invalid_host_result( $domain, 'domain_too_long', __( '域名总长度不能超过 253 个字符。', 'wp-domain-mapping' ) );
		}

		if ( '.' === substr( $domain, 0, 1 ) || '.' === substr( $domain, -1 ) || false !== strpos( $domain, '..' ) ) {
			return self::invalid_host_result( $domain, 'invalid_domain_syntax', __( '域名不能以点号开头或结尾，也不能包含连续点号。', 'wp-domain-mapping' ) );
		}

		$parts = explode( '.', $domain );
		if ( count( $parts ) < 2 ) {
			$is_local = ( 'localhost' === $domain || 'intranet' === $domain );
			return self::invalid_host_result(
				$domain,
				$is_local ? 'internal_host_forbidden' : 'invalid_domain_syntax',
				$is_local ? __( '禁止绑定本地或内网单标签主机名。', 'wp-domain-mapping' ) : __( '域名必须包含有效的多级标签与顶级域。', 'wp-domain-mapping' ),
				false,
				$is_local
			);
		}

		foreach ( $parts as $part ) {
			if ( '' === $part || strlen( $part ) > 63 ) {
				return self::invalid_host_result( $domain, 'invalid_domain_syntax', __( '域名单级标签长度必须在 1 到 63 个字符之间。', 'wp-domain-mapping' ) );
			}
			if ( '-' === substr( $part, 0, 1 ) || '-' === substr( $part, -1 ) || ! preg_match( '/^[a-z0-9-]+$/', $part ) ) {
				return self::invalid_host_result( $domain, 'invalid_domain_syntax', __( '域名标签仅允许字母、数字与连字符，且不能以连字符起止。', 'wp-domain-mapping' ) );
			}
		}

		$tld = (string) end( $parts );
		if ( in_array( $tld, self::RESERVED_TLDS, true ) || '.home.arpa' === substr( $domain, -10 ) ) {
			return self::invalid_host_result( $domain, 'internal_host_forbidden', __( '禁止绑定保留或内网专用域名后缀。', 'wp-domain-mapping' ), false, true );
		}

		$valid_tld = ( strlen( $tld ) >= 2 && preg_match( '/^[a-z]{2,63}$/', $tld ) )
			|| ( 0 === strpos( $tld, 'xn--' ) && strlen( $tld ) >= 6 && preg_match( '/^xn--[a-z0-9-]{2,59}$/', $tld ) );
		if ( ! $valid_tld ) {
			return self::invalid_host_result( $domain, 'invalid_tld', __( '顶级域名（TLD）格式无效。', 'wp-domain-mapping' ) );
		}

		return array(
			'valid'       => true,
			'domain'      => $domain,
			'error_code'  => null,
			'errors'      => array(),
			'is_ip'       => false,
			'is_internal' => false,
		);
	}

	/**
	 * Checks whether a domain conflicts with existing mapped domains or native blog domains.
	 *
	 * @param string $domain          Normalized domain name.
	 * @param int    $exclude_blog_id Optional target blog ID allowed to already own the domain.
	 * @return array<string, mixed>
	 */
	public static function check_conflict( $domain, $exclude_blog_id = 0 ) {
		global $wpdb;

		$domain          = self::normalize_domain( $domain );
		$exclude_blog_id = max( 0, (int) $exclude_blog_id );

		if ( is_object( $wpdb ) ) {
			$tables = dm_get_table_names();
			$mapped = ( ! function_exists( 'dm_table_exists' ) || dm_table_exists( 'domains' ) )
				? $wpdb->get_row(
					$wpdb->prepare(
						"SELECT blog_id, domain, active FROM {$tables['domains']} WHERE domain = %s LIMIT 1",
						$domain
					)
				)
				: null;

			if ( is_object( $mapped ) && isset( $mapped->blog_id ) ) {
				$owner = (int) $mapped->blog_id;
				$same  = ( $exclude_blog_id > 0 && $owner === $exclude_blog_id );
				return array(
					'has_conflict'  => ! $same,
					'same_blog'     => $same,
					'source'        => 'mapped_domain',
					'owner_blog_id' => $owner,
					'is_primary'    => ! empty( $mapped->active ),
				);
			}

			if ( ! empty( $wpdb->blogs ) ) {
				$native = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT blog_id, domain, path FROM {$wpdb->blogs} WHERE domain = %s LIMIT 1",
						$domain
					)
				);

				if ( is_object( $native ) && isset( $native->blog_id ) ) {
					$owner = (int) $native->blog_id;
					$same  = ( $exclude_blog_id > 0 && $owner === $exclude_blog_id && '/' === (string) ( $native->path ?? '/' ) );
					return array(
						'has_conflict'  => ! $same,
						'same_blog'     => $same,
						'source'        => 'native_blog_domain',
						'owner_blog_id' => $owner,
						'is_primary'    => false,
					);
				}
			}
		}

		$admin_hosts = function_exists( 'get_site_option' ) ? get_site_option( 'dm_site_admin_hosts', array() ) : array();
		if ( is_array( $admin_hosts ) ) {
			foreach ( $admin_hosts as $bid => $ahost ) {
				if ( strtolower( (string) $ahost ) === $domain && (int) $bid !== $exclude_blog_id ) {
					return array(
						'has_conflict'  => true,
						'same_blog'     => false,
						'source'        => 'site_admin_host',
						'owner_blog_id' => (int) $bid,
						'is_primary'    => false,
					);
				}
			}
		}

		return array(
			'has_conflict'  => false,
			'same_blog'     => false,
			'source'        => 'none',
			'owner_blog_id' => null,
			'is_primary'    => false,
		);
	}

	/**
	 * Returns sunrise.php drop-in configuration and runtime load status.
	 *
	 * @return array{constant_defined:bool,loaded:bool,dropin_exists:bool,ready:bool}
	 */
	public static function check_sunrise_status() {
		if ( is_callable( self::$sunrise_checker ) ) {
			$custom = call_user_func( self::$sunrise_checker );
			if ( is_array( $custom ) ) {
				$const  = ! empty( $custom['constant_defined'] );
				$loaded = ! empty( $custom['loaded'] );
				$dropin = ! empty( $custom['dropin_exists'] );
				return array(
					'constant_defined' => $const,
					'loaded'           => $loaded,
					'dropin_exists'    => $dropin,
					'ready'            => isset( $custom['ready'] ) ? (bool) $custom['ready'] : ( $const && $loaded ),
				);
			}
		}

		$constant_defined = defined( 'SUNRISE' ) && (
			true === constant( 'SUNRISE' ) ||
			in_array( strtolower( (string) constant( 'SUNRISE' ) ), array( 'on', '1', 'true', 'yes' ), true )
		);
		$loaded           = ( defined( 'SUNRISE_LOADED' ) && SUNRISE_LOADED ) || ( defined( 'DOMAIN_MAPPING' ) && DOMAIN_MAPPING );
		$dropin_exists    = defined( 'WP_CONTENT_DIR' ) && file_exists( rtrim( WP_CONTENT_DIR, '/\\' ) . '/sunrise.php' );

		return array(
			'constant_defined' => $constant_defined,
			'loaded'           => $loaded,
			'dropin_exists'    => $dropin_exists,
			'ready'            => $loaded && ( $constant_defined || $dropin_exists ),
		);
	}

	/**
	 * Runs a full domain precheck combining syntax, conflict, sunrise, and optional DNS/HTTPS probes.
	 *
	 * @param string $raw_domain Candidate domain.
	 * @param array  $options    Options: blog_id (int), check_dns (bool), check_https (bool).
	 * @return array<string, mixed>
	 */
	public static function check( $raw_domain, array $options = array() ) {
		$blog_id     = isset( $options['blog_id'] ) ? max( 0, (int) $options['blog_id'] ) : 0;
		$check_dns   = ! empty( $options['check_dns'] );
		$check_https = ! empty( $options['check_https'] );

		$validation = self::validate_bindable_host( $raw_domain );
		$sunrise    = self::check_sunrise_status();
		$conflict   = $validation['valid']
			? self::check_conflict( $validation['domain'], $blog_id )
			: array(
				'has_conflict'  => false,
				'same_blog'     => false,
				'source'        => 'none',
				'owner_blog_id' => null,
				'is_primary'    => false,
			);

		$dns   = array( 'checked' => false );
		$https = array( 'checked' => false );

		if ( $validation['valid'] && $check_dns ) {
			$dns = self::probe_dns( $validation['domain'] );
		}
		if ( $validation['valid'] && $check_https ) {
			$https = self::probe_https( $validation['domain'], $check_dns ? $dns : null );
		}

		$warnings = array();
		if ( ! $sunrise['ready'] ) {
			$warnings[] = 'sunrise_not_ready';
		}
		if ( $check_dns && empty( $dns['resolved'] ) ) {
			$warnings[] = 'dns_unresolved';
		}
		if ( $check_dns && false === ( $dns['matches_target'] ?? null ) ) {
			$warnings[] = 'dns_target_mismatch';
		}
		if ( $check_https && empty( $https['ssl_valid'] ) ) {
			$warnings[] = 'https_unreachable_or_invalid_tls';
		}

		$dns_blocking  = $check_dns && ! empty( $dns['has_private_ip'] );
		$ready_to_bind = $validation['valid'] && ! $conflict['has_conflict'] && ! $dns_blocking;

		return array(
			'domain'        => $validation['domain'],
			'raw_input'     => (string) $raw_domain,
			'syntax_valid'  => $validation['valid'],
			'error_code'    => $validation['error_code'],
			'errors'        => $validation['errors'],
			'is_ip'         => $validation['is_ip'],
			'is_internal'   => $validation['is_internal'],
			'conflict'      => $conflict,
			'sunrise'       => $sunrise,
			'dns'           => $dns,
			'https'         => $https,
			'warnings'      => $warnings,
			'ready_to_bind' => $ready_to_bind,
		);
	}

	/**
	 * Builds a standardized invalid host result array.
	 *
	 * @param string $domain      Candidate string.
	 * @param string $code        Machine error code.
	 * @param string $message     Human error message.
	 * @param bool   $is_ip       Whether rejected as IP literal.
	 * @param bool   $is_internal Whether rejected as internal/reserved host.
	 * @return array{valid:bool,domain:string,error_code:string,errors:string[],is_ip:bool,is_internal:bool}
	 */
	private static function invalid_host_result( $domain, $code, $message, $is_ip = false, $is_internal = false ) {
		return array(
			'valid'       => false,
			'domain'      => (string) $domain,
			'error_code'  => (string) $code,
			'errors'      => array( (string) $message ),
			'is_ip'       => (bool) $is_ip,
			'is_internal' => (bool) $is_internal,
		);
	}
}
