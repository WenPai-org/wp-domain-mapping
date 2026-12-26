<?php
/**
 * Common functions for WP Domain Mapping plugin.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/functions-db.php';
require_once __DIR__ . '/functions-diagnostics.php';

/**
 * Ensure URL has a protocol.
 *
 * @param string $domain Domain name.
 * @return string Domain with protocol.
 */
function dm_ensure_protocol( $domain ) {
	if ( preg_match( '#^https?://#', $domain ) ) {
		return $domain;
	}
	return 'http://' . $domain;
}

/**
 * Clean domain name (remove protocol and trailing slash).
 *
 * @param string $domain Domain name.
 * @return string Cleaned domain.
 */
function dm_clean_domain( $domain ) {
	$domain = preg_replace( '#^https?://#', '', $domain );
	$domain = rtrim( $domain, '/' );

	if ( false !== strpos( $domain, '/' ) ) {
		$domain = substr( $domain, 0, strpos( $domain, '/' ) );
	}

	$domain = strtolower( $domain );

	if ( function_exists( 'idn_to_ascii' ) && preg_match( '/[^a-z0-9\-\.]/i', $domain ) ) {
		if ( defined( 'INTL_IDNA_VARIANT_UTS46' ) ) {
			$ascii_domain = idn_to_ascii( $domain, 0, INTL_IDNA_VARIANT_UTS46 );
		} else {
			$ascii_domain = idn_to_ascii( $domain );
		}

		if ( false !== $ascii_domain ) {
			$domain = $ascii_domain;
		}
	}

	return $domain;
}

/**
 * Validate a domain name.
 *
 * @param string $domain The domain.
 * @return bool True if valid.
 */
function dm_validate_domain( $domain ) {
	$domain = preg_replace( '#^https?://#', '', $domain );
	$domain = preg_replace( '#/.*$#', '', $domain );
	$domain = trim( $domain );

	if ( empty( $domain ) ) {
		return false;
	}

	if ( strlen( $domain ) > 253 ) {
		return false;
	}

	if ( ! preg_match( '/^[a-zA-Z0-9.-]+$/', $domain ) ) {
		return false;
	}

	if ( '.' === substr( $domain, 0, 1 ) || '.' === substr( $domain, -1 ) ) {
		return false;
	}

	if ( false !== strpos( $domain, '..' ) ) {
		return false;
	}

	$parts = explode( '.', $domain );

	if ( count( $parts ) < 2 ) {
		return false;
	}

	foreach ( $parts as $part ) {
		if ( empty( $part ) ) {
			return false;
		}

		if ( strlen( $part ) > 63 ) {
			return false;
		}

		if ( '-' === substr( $part, 0, 1 ) || '-' === substr( $part, -1 ) ) {
			return false;
		}

		if ( ! preg_match( '/^[a-zA-Z0-9-]+$/', $part ) ) {
			return false;
		}
	}

	$tld       = (string) end( $parts );
	$valid_tld = ( strlen( $tld ) >= 2 && preg_match( '/^[a-zA-Z]{2,63}$/', $tld ) )
		|| ( 0 === stripos( $tld, 'xn--' ) && strlen( $tld ) >= 6 && preg_match( '/^xn--[a-zA-Z0-9-]{2,59}$/', $tld ) );

	if ( ! $valid_tld ) {
		return false;
	}

	return true;
}

/**
 * Check if two domains are the same (ignoring www prefix).
 *
 * @param string $domain1 First domain.
 * @param string $domain2 Second domain.
 * @return bool True if domains are essentially the same.
 */
function dm_domains_are_equivalent( $domain1, $domain2 ) {
	$clean1 = preg_replace( '/^www\./i', '', $domain1 );
	$clean2 = preg_replace( '/^www\./i', '', $domain2 );

	return 0 === strcasecmp( $clean1, $clean2 );
}

/**
 * Display IDN warning message.
 *
 * @return string Warning message.
 */
function dm_idn_warning() {
	return sprintf(
		/* translators: %s: URL to punycode converter */
		wp_kses(
			__( '中文域名请先转换为 <a href="%s" target="_blank" rel="noopener noreferrer">Punycode ↗</a> 格式。', 'wp-domain-mapping' ),
			array(
				'a' => array(
					'href'   => array(),
					'target' => array(),
					'rel'    => array(),
				),
			)
		),
		'https://www.punycoder.com/'
	);
}

/**
 * Check if user is a site admin.
 *
 * @return bool True if user is a site admin.
 */
function dm_is_site_admin() {
	return current_user_can( 'manage_network_options' ) || ( function_exists( 'is_super_admin' ) && is_super_admin() );
}

/**
 * Save health check result.
 *
 * @param string $domain Domain name.
 * @param array  $result Health check result.
 * @return void
 */
function dm_save_health_result( $domain, $result ) {
	$health_results = get_site_option( 'dm_domain_health_results', array() );
	$domain_key     = md5( $domain );

	$health_results[ $domain_key ] = $result;
	update_site_option( 'dm_domain_health_results', $health_results );
}

/**
 * Get health check result.
 *
 * @param string $domain Domain name.
 * @return array|null Health check result or null.
 */
function dm_get_health_result( $domain ) {
	$health_results = get_site_option( 'dm_domain_health_results', array() );
	$domain_key     = md5( $domain );

	return isset( $health_results[ $domain_key ] ) ? $health_results[ $domain_key ] : null;
}

/**
 * Check if domain has all health checks passing.
 *
 * @param string $domain Domain name.
 * @return bool True if all health checks pass.
 */
function dm_is_domain_healthy( $domain ) {
	$health_result = dm_get_health_result( $domain );

	if ( ! $health_result ) {
		return false;
	}

	$dns_ok        = isset( $health_result['dns_status'] ) && 'success' === $health_result['dns_status'];
	$ssl_ok        = isset( $health_result['ssl_valid'] ) && true === $health_result['ssl_valid'];
	$accessible_ok = isset( $health_result['accessible'] ) && true === $health_result['accessible'];

	return $dns_ok && $ssl_ok && $accessible_ok;
}

/**
 * Format action name for display.
 *
 * @param string $action Action name.
 * @return string Formatted action name.
 */
function dm_format_action_name( $action ) {
	switch ( $action ) {
		case 'add':
			return __( '新增', 'wp-domain-mapping' );
		case 'edit':
			return __( '更新', 'wp-domain-mapping' );
		case 'delete':
			return __( '删除', 'wp-domain-mapping' );
		case 'import':
			return __( '导入', 'wp-domain-mapping' );
		default:
			return ucfirst( (string) $action );
	}
}

/**
 * Detect server IP address for DNS A-record guidance.
 *
 * @return string Validated IP address or empty string.
 */
function dm_detect_server_ip() {
	$server_ip = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( (string) wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
	if ( '' === $server_ip && ! empty( $_SERVER['SERVER_NAME'] ) && function_exists( 'gethostbyname' ) ) {
		$server_name = sanitize_text_field( (string) wp_unslash( $_SERVER['SERVER_NAME'] ) );
		$cache_key   = 'dm_detected_ip_' . md5( $server_name );
		$cached_ip   = function_exists( 'get_site_transient' ) ? get_site_transient( $cache_key ) : false;
		if ( is_string( $cached_ip ) ) {
			$server_ip = $cached_ip;
		} else {
			$resolved  = gethostbyname( $server_name );
			$server_ip = ( $resolved !== $server_name && false !== filter_var( $resolved, FILTER_VALIDATE_IP ) ) ? $resolved : '';
			if ( function_exists( 'set_site_transient' ) ) {
				set_site_transient( $cache_key, $server_ip, 3600 );
			}
		}
	}
	return ( '' !== $server_ip && false !== filter_var( $server_ip, FILTER_VALIDATE_IP ) ) ? $server_ip : '';
}

/**
 * Check COOKIE_DOMAIN configuration status in wp-config.php and runtime.
 *
 * Restored from v2 admin/pages.php with cached wp-config.php scanning.
 *
 * @return array<string, mixed>
 */
function dm_check_cookie_domain_status() {
	$cache_key     = 'dm_cookie_domain_check_' . md5( defined( 'ABSPATH' ) ? ABSPATH : __DIR__ );
	$cached_result = function_exists( 'get_transient' ) ? get_transient( $cache_key ) : false;

	if ( is_array( $cached_result ) ) {
		$cached_result['runtime_defined']   = defined( 'COOKIE_DOMAIN' );
		$cached_result['is_mapped_request'] = defined( 'MAPPED_DOMAIN' ) && MAPPED_DOMAIN;
		return $cached_result;
	}

	$result = array(
		'is_optimal'                 => false,
		'has_warning'                => false,
		'message'                    => '',
		'wp_config_has_definition'   => false,
		'runtime_defined'            => defined( 'COOKIE_DOMAIN' ),
		'is_mapped_request'          => defined( 'MAPPED_DOMAIN' ) && MAPPED_DOMAIN,
	);

	$wp_config_path = ( defined( 'ABSPATH' ) ? ABSPATH : '' ) . 'wp-config.php';
	if ( '' !== $wp_config_path && file_exists( $wp_config_path ) ) {
		$fh = @fopen( $wp_config_path, 'r' );
		if ( $fh ) {
			$line_count = 0;
			while ( ( $line = fgets( $fh ) ) !== false && $line_count < 200 ) {
				$line = trim( $line );
				++$line_count;
				if ( '' === $line || 0 === strpos( $line, '//' ) || 0 === strpos( $line, '#' ) || 0 === strpos( $line, '/*' ) ) {
					continue;
				}
				if ( false !== strpos( $line, 'require_once' ) && false !== strpos( $line, 'wp-settings.php' ) ) {
					break;
				}
				if ( preg_match( '/define\s*\(\s*[\x27"]COOKIE_DOMAIN[\x27"]/', $line ) ) {
					$result['wp_config_has_definition'] = true;
					break;
				}
			}
			fclose( $fh );
		}
	}

	if ( ! $result['wp_config_has_definition'] ) {
		$result['is_optimal'] = true;
		$result['message']    = ( $result['runtime_defined'] && $result['is_mapped_request'] )
			? __( 'wp-config.php 未硬编码，当前由域名映射动态接管', 'wp-domain-mapping' )
			: __( 'wp-config.php 未硬编码（兼容多域名登录）', 'wp-domain-mapping' );
	} else {
		$result['has_warning'] = true;
		$result['message']     = __( 'wp-config.php 已定义 COOKIE_DOMAIN，可能导致独立域名登录 Cookie 异常，建议移除', 'wp-domain-mapping' );
	}

	if ( function_exists( 'set_transient' ) ) {
		$cache_data = $result;
		unset( $cache_data['runtime_defined'], $cache_data['is_mapped_request'] );
		set_transient( $cache_key, $cache_data, defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600 );
	}

	return $result;
}

/**
 * Legacy helper: COOKIE_DOMAIN warning never blocks admin access.
 *
 * @return bool
 */
function dm_cookie_domain_is_blocking() {
	return false;
}

/**
 * Check whether COOKIE_DOMAIN configuration is safe for domain mapping.
 *
 * @return bool
 */
function dm_is_cookie_domain_safe() {
	$status = dm_check_cookie_domain_status();
	return ! empty( $status['is_optimal'] );
}
