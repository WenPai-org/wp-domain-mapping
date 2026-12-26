<?php
/**
 * Caching, logging, validation, and diagnostic helpers for WP Domain Mapping plugin.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get domains by blog ID with object cache.
 *
 * @param int $blog_id Blog ID.
 * @return array
 */
function dm_get_domains_by_blog_id_cached( $blog_id ) {
	$cache_key   = 'dm_domains_' . $blog_id;
	$cache_group = 'domain_mapping';

	$domains = wp_cache_get( $cache_key, $cache_group );

	if ( false === $domains ) {
		$domains = dm_get_domains_by_blog_id( $blog_id );
		wp_cache_set( $cache_key, $domains, $cache_group, HOUR_IN_SECONDS );
	}

	return $domains;
}

/**
 * Clear domain mapping cache for a blog or the entire group.
 *
 * @param int|null $blog_id Optional blog ID.
 * @return void
 */
function dm_clear_domain_cache( $blog_id = null, $domains = array() ) {
	$cache_group  = 'domain_mapping';
	$hosts_to_del = array();

	if ( is_string( $domains ) && '' !== trim( $domains ) ) {
		$hosts_to_del[] = $domains;
	} elseif ( is_array( $domains ) ) {
		foreach ( $domains as $item ) {
			if ( is_string( $item ) && '' !== trim( $item ) ) {
				$hosts_to_del[] = $item;
			}
		}
	}

	if ( $blog_id ) {
		$bid = absint( $blog_id );

		$cached_rows = wp_cache_get( 'dm_domains_' . $bid, $cache_group );
		if ( is_array( $cached_rows ) ) {
			foreach ( $cached_rows as $row ) {
				if ( is_object( $row ) && ! empty( $row->domain ) ) {
					$hosts_to_del[] = (string) $row->domain;
				}
			}
		}

		if ( function_exists( 'dm_get_domains_by_blog_id' ) && function_exists( 'dm_table_exists' ) && dm_table_exists( 'domains' ) ) {
			$db_rows = dm_get_domains_by_blog_id( $bid );
			if ( is_array( $db_rows ) ) {
				foreach ( $db_rows as $row ) {
					if ( is_object( $row ) && ! empty( $row->domain ) ) {
						$hosts_to_del[] = (string) $row->domain;
					}
				}
			}
		}

		if ( function_exists( 'get_site_option' ) ) {
			$admin_hosts = get_site_option( 'dm_site_admin_hosts', array() );
			if ( is_array( $admin_hosts ) && ! empty( $admin_hosts[ $bid ] ) ) {
				$hosts_to_del[] = (string) $admin_hosts[ $bid ];
			}
		}

		wp_cache_delete( 'dm_domains_' . $bid, $cache_group );
		wp_cache_delete( 'dm_domain_exists_' . $bid, $cache_group );

		foreach ( array_unique( $hosts_to_del ) as $host ) {
			$normalized = strtolower( rtrim( trim( (string) $host ), '.' ) );
			if ( '' === $normalized ) {
				continue;
			}
			wp_cache_delete( 'dm_host_' . $normalized, $cache_group );
			wp_cache_delete( 'dm_domain_exists_' . md5( $normalized ), $cache_group );
			wp_cache_delete( 'dm_domain_exists_' . md5( (string) $host ), $cache_group );
		}

		return;
	}

	if ( ! empty( $hosts_to_del ) ) {
		foreach ( array_unique( $hosts_to_del ) as $host ) {
			$normalized = strtolower( rtrim( trim( (string) $host ), '.' ) );
			if ( '' === $normalized ) {
				continue;
			}
			wp_cache_delete( 'dm_host_' . $normalized, $cache_group );
			wp_cache_delete( 'dm_domain_exists_' . md5( $normalized ), $cache_group );
		}
		return;
	}

	if ( function_exists( 'wp_cache_flush_group' ) ) {
		wp_cache_flush_group( $cache_group );
	}
}

/**
 * Cached domain existence check.
 *
 * @param string $domain Domain name.
 * @return object|null
 */
function dm_domain_exists_cached( $domain ) {
	$cache_key   = 'dm_domain_exists_' . md5( $domain );
	$cache_group = 'domain_mapping';

	$exists = wp_cache_get( $cache_key, $cache_group );

	if ( false === $exists ) {
		$exists = dm_get_domain_by_name( $domain );
		wp_cache_set( $cache_key, $exists, $cache_group, 30 * MINUTE_IN_SECONDS );
	}

	return $exists;
}

/**
 * Batch clear cache for multiple blogs.
 *
 * @param array|int $blog_ids Blog IDs.
 * @return void
 */
function dm_clear_multiple_domain_cache( $blog_ids ) {
	if ( ! is_array( $blog_ids ) ) {
		$blog_ids = array( $blog_ids );
	}

	foreach ( $blog_ids as $blog_id ) {
		dm_clear_domain_cache( $blog_id );
	}
}

/**
 * Health check results caching.
 *
 * @param string $domain Domain name.
 * @return array|null
 */
function dm_get_health_result_cached( $domain ) {
	$cache_key   = 'dm_health_' . md5( $domain );
	$cache_group = 'domain_mapping_health';

	$result = wp_cache_get( $cache_key, $cache_group );

	if ( false === $result ) {
		$result = dm_get_health_result( $domain );
		if ( $result ) {
			wp_cache_set( $cache_key, $result, $cache_group, HOUR_IN_SECONDS );
		}
	}

	return $result;
}

/**
 * Clear health check cache.
 *
 * @param string|null $domain Optional domain name.
 * @return void
 */
function dm_clear_health_cache( $domain = null ) {
	$cache_group = 'domain_mapping_health';

	if ( $domain ) {
		wp_cache_delete( 'dm_health_' . md5( $domain ), $cache_group );
	} elseif ( function_exists( 'wp_cache_flush_group' ) ) {
		wp_cache_flush_group( $cache_group );
	}
}

/**
 * Log domain mapping errors.
 *
 * @param string $message Error message.
 * @param array  $context Optional context payload.
 * @return void
 */
function dm_log_error( $message, $context = array() ) {
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
		return;
	}

	$log_message = '[WP Domain Mapping] ' . $message;

	if ( ! empty( $context ) ) {
		$log_message .= ' Context: ' . json_encode( $context );
	}

	error_log( $log_message );
}

/**
 * Log domain mapping info.
 *
 * @param string $message Info message.
 * @param array  $context Optional context payload.
 * @return void
 */
function dm_log_info( $message, $context = array() ) {
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
		return;
	}

	$log_message = '[WP Domain Mapping INFO] ' . $message;

	if ( ! empty( $context ) ) {
		$log_message .= ' Context: ' . json_encode( $context );
	}

	error_log( $log_message );
}

/**
 * Safe database query execution.
 *
 * @param string $query  SQL query template.
 * @param array  $params Query parameters.
 * @return int|bool
 */
function dm_safe_query( $query, $params = array() ) {
	global $wpdb;

	try {
		if ( ! empty( $params ) ) {
			$prepared = $wpdb->prepare( $query, $params );
		} else {
			$prepared = $query;
		}

		$result = $wpdb->query( $prepared );

		if ( false === $result ) {
			dm_log_error(
				'Database query failed',
				array(
					'query'  => $query,
					'params' => $params,
					'error'  => $wpdb->last_error,
				)
			);
		}

		return $result;
	} catch ( Exception $e ) {
		dm_log_error(
			'Database exception',
			array(
				'query'     => $query,
				'params'    => $params,
				'exception' => $e->getMessage(),
			)
		);
		return false;
	}
}

/**
 * Enhanced domain validation with error details.
 *
 * @param string $domain Raw domain string.
 * @return array<string, mixed>
 */
function dm_validate_domain_with_errors( $domain ) {
	$errors          = array();
	$original_domain = $domain;
	$domain          = preg_replace( '#^https?://#', '', $domain );
	$domain          = preg_replace( '#/.*$#', '', $domain );
	$domain          = trim( $domain );

	if ( empty( $domain ) ) {
		$errors[] = __( 'Domain cannot be empty', 'wp-domain-mapping' );
		return array(
			'valid'  => false,
			'errors' => $errors,
			'domain' => $domain,
		);
	}

	if ( strlen( $domain ) > 253 ) {
		$errors[] = __( 'Domain name too long (max 253 characters)', 'wp-domain-mapping' );
	}

	if ( ! preg_match( '/^[a-zA-Z0-9.-]+$/', $domain ) ) {
		$errors[] = __( 'Domain contains invalid characters', 'wp-domain-mapping' );
	}

	if ( '.' === substr( $domain, 0, 1 ) || '.' === substr( $domain, -1 ) ) {
		$errors[] = __( 'Domain cannot start or end with a dot', 'wp-domain-mapping' );
	}

	if ( false !== strpos( $domain, '..' ) ) {
		$errors[] = __( 'Domain cannot contain consecutive dots', 'wp-domain-mapping' );
	}

	$parts = explode( '.', $domain );

	if ( count( $parts ) < 2 ) {
		$errors[] = __( 'Domain must have at least two parts (e.g., domain.com)', 'wp-domain-mapping' );
	}

	foreach ( $parts as $i => $part ) {
		if ( empty( $part ) ) {
			$errors[] = sprintf( __( 'Domain part %d is empty', 'wp-domain-mapping' ), $i + 1 );
			continue;
		}

		if ( strlen( $part ) > 63 ) {
			$errors[] = sprintf( __( 'Domain part "%s" too long (max 63 characters)', 'wp-domain-mapping' ), $part );
		}

		if ( '-' === substr( $part, 0, 1 ) || '-' === substr( $part, -1 ) ) {
			$errors[] = sprintf( __( 'Domain part "%s" cannot start or end with hyphen', 'wp-domain-mapping' ), $part );
		}

		if ( ! preg_match( '/^[a-zA-Z0-9-]+$/', $part ) ) {
			$errors[] = sprintf( __( 'Domain part "%s" contains invalid characters', 'wp-domain-mapping' ), $part );
		}
	}

	if ( count( $parts ) >= 2 ) {
		$tld       = (string) end( $parts );
		$valid_tld = ( strlen( $tld ) >= 2 && preg_match( '/^[a-zA-Z]{2,63}$/', $tld ) )
			|| ( 0 === stripos( $tld, 'xn--' ) && strlen( $tld ) >= 6 && preg_match( '/^xn--[a-zA-Z0-9-]{2,59}$/', $tld ) );
		if ( ! $valid_tld ) {
			$errors[] = __( 'Invalid top-level domain (TLD)', 'wp-domain-mapping' );
		}
	}

	$is_valid = empty( $errors );

	if ( ! $is_valid ) {
		dm_log_info(
			'Domain validation failed',
			array(
				'original' => $original_domain,
				'cleaned'  => $domain,
				'errors'   => $errors,
			)
		);
	}

	return array(
		'valid'    => $is_valid,
		'errors'   => $errors,
		'domain'   => $domain,
		'original' => $original_domain,
	);
}

/**
 * Enhanced health check with error handling.
 *
 * @param string $domain Domain name.
 * @return array<string, mixed>
 */
function dm_check_domain_health_safe( $domain ) {
	try {
		$tools  = WP_Domain_Mapping_Tools::get_instance();
		$result = $tools->check_domain_health( $domain );

		dm_log_info(
			'Health check completed',
			array(
				'domain' => $domain,
				'result' => $result,
			)
		);

		return $result;
	} catch ( Exception $e ) {
		dm_log_error(
			'Health check failed',
			array(
				'domain'    => $domain,
				'exception' => $e->getMessage(),
			)
		);

		return array(
			'domain'     => $domain,
			'last_check' => current_time( 'mysql' ),
			'error'      => $e->getMessage(),
			'dns_status' => 'error',
			'ssl_valid'  => false,
			'accessible' => false,
		);
	}
}
