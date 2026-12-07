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

	$tld = end( $parts );

	if ( strlen( $tld ) < 2 || ! preg_match( '/^[a-zA-Z]+$/', $tld ) ) {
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
			__( 'International Domain Names should be in <a href="%s" target="_blank">punycode</a> format.', 'wp-domain-mapping' ),
			array(
				'a' => array(
					'href'   => array(),
					'target' => array(),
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
	return current_user_can( 'manage_network' );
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
			return __( 'Added', 'wp-domain-mapping' );
		case 'edit':
			return __( 'Updated', 'wp-domain-mapping' );
		case 'delete':
			return __( 'Deleted', 'wp-domain-mapping' );
		case 'import':
			return __( 'Imported', 'wp-domain-mapping' );
		default:
			return ucfirst( $action );
	}
}
