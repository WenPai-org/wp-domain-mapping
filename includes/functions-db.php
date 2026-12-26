<?php
/**
 * Database table helpers and CRUD operations for WP Domain Mapping plugin.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get domain mapping table names.
 *
 * @return array<string, string> Array of table names keyed by logical table slug.
 */
function dm_get_table_names() {
	global $wpdb;

	return array(
		'domains' => $wpdb->base_prefix . WP_DOMAIN_MAPPING_TABLE_DOMAINS,
		'logins'  => $wpdb->base_prefix . WP_DOMAIN_MAPPING_TABLE_LOGINS,
		'logs'    => $wpdb->base_prefix . WP_DOMAIN_MAPPING_TABLE_LOGS,
	);
}

/**
 * Internal in-request table-existence cache accessor.
 *
 * @param string      $action     Operation: 'get', 'set', or 'reset'.
 * @param string|null $table_name Full SQL table name.
 * @param bool|null   $value      Cached boolean state for 'set'.
 * @return bool|null
 */
function dm_table_exists_static_cache( $action, $table_name = null, $value = null ) {
	static $cache = array();

	if ( 'reset' === $action ) {
		$cache = array();
		return null;
	}

	if ( 'set' === $action && is_string( $table_name ) && '' !== $table_name ) {
		$cache[ $table_name ] = (bool) $value;
		return $cache[ $table_name ];
	}

	if ( 'get' === $action && is_string( $table_name ) && array_key_exists( $table_name, $cache ) ) {
		return $cache[ $table_name ];
	}

	return null;
}

/**
 * Reset cached table-existence flags (in-request and object cache).
 *
 * @return void
 */
function dm_reset_table_exists_cache() {
	dm_table_exists_static_cache( 'reset' );

	if ( function_exists( 'wp_cache_delete' ) ) {
		foreach ( dm_get_table_names() as $table_name ) {
			wp_cache_delete( 'dm_table_exists_' . md5( $table_name ), 'domain_mapping' );
		}
	}
}

/**
 * Lightweight cached check whether a plugin database table exists.
 *
 * Positive results are cached in-request and in object cache; negative results
 * are cached in-request only so table creation on a subsequent request takes
 * effect immediately without emitting SQL errors before initialization.
 *
 * @param string $table_key    Logical table key: 'domains', 'logins', or 'logs'.
 * @param bool   $bypass_cache Skip caches and probe database directly.
 * @return bool
 */
function dm_table_exists( $table_key = 'domains', $bypass_cache = false ) {
	global $wpdb;

	$tables     = dm_get_table_names();
	$table_name = isset( $tables[ $table_key ] ) ? (string) $tables[ $table_key ] : '';
	if ( '' === $table_name || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
		return false;
	}

	if ( ! $bypass_cache ) {
		$in_request = dm_table_exists_static_cache( 'get', $table_name );
		if ( null !== $in_request ) {
			return $in_request;
		}

		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( 'dm_table_exists_' . md5( $table_name ), 'domain_mapping' );
			if ( 1 === $cached ) {
				dm_table_exists_static_cache( 'set', $table_name, true );
				return true;
			}
		}
	}

	$like  = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table_name ) : $table_name;
	$query = method_exists( $wpdb, 'prepare' )
		? $wpdb->prepare( 'SHOW TABLES LIKE %s', $like )
		: "SHOW TABLES LIKE '{$table_name}'";

	$found  = $wpdb->get_var( $query );
	$exists = ( $found === $table_name );

	dm_table_exists_static_cache( 'set', $table_name, $exists );
	if ( $exists && function_exists( 'wp_cache_set' ) ) {
		$ttl = defined( 'MINUTE_IN_SECONDS' ) ? 5 * MINUTE_IN_SECONDS : 300;
		wp_cache_set( 'dm_table_exists_' . md5( $table_name ), 1, 'domain_mapping', $ttl );
	}

	return $exists;
}

/**
 * Log domain mapping action.
 *
 * @param string   $action  Action type.
 * @param string   $domain  Domain name.
 * @param int      $blog_id Blog ID.
 * @param int|null $user_id User ID (optional).
 * @return void
 */
function dm_log_action( $action, $domain, $blog_id, $user_id = null ) {
	global $wpdb;

	if ( ! dm_table_exists( 'logs' ) ) {
		return;
	}

	if ( null === $user_id ) {
		$user_id = get_current_user_id();
	}

	$tables = dm_get_table_names();

	$wpdb->insert(
		$tables['logs'],
		array(
			'user_id' => $user_id,
			'action'  => $action,
			'domain'  => $domain,
			'blog_id' => $blog_id,
		),
		array( '%d', '%s', '%s', '%d' )
	);
}

/**
 * Get domain by name.
 *
 * @param string $domain Domain name.
 * @return object|null Domain object or null.
 */
function dm_get_domain_by_name( $domain ) {
	global $wpdb;

	if ( ! dm_table_exists( 'domains' ) ) {
		return null;
	}

	$tables = dm_get_table_names();

	return $wpdb->get_row(
		$wpdb->prepare(
			"SELECT * FROM {$tables['domains']} WHERE domain = %s",
			$domain
		)
	);
}

/**
 * Check if domain exists for another blog.
 *
 * @param string $domain          Domain name.
 * @param int    $exclude_blog_id Blog ID to exclude from check (optional).
 * @return object|null Domain object if exists for another blog, null otherwise.
 */
function dm_domain_exists_for_another_blog( $domain, $exclude_blog_id = 0 ) {
	global $wpdb;

	if ( ! dm_table_exists( 'domains' ) ) {
		return null;
	}

	$tables = dm_get_table_names();

	$query  = "SELECT * FROM {$tables['domains']} WHERE domain = %s";
	$params = array( $domain );

	if ( $exclude_blog_id > 0 ) {
		$query   .= ' AND blog_id != %d';
		$params[] = $exclude_blog_id;
	}

	return $wpdb->get_row( $wpdb->prepare( $query, $params ) );
}

/**
 * Get domains by blog ID.
 *
 * @param int $blog_id Blog ID.
 * @return array Array of domain objects.
 */
function dm_get_domains_by_blog_id( $blog_id ) {
	global $wpdb;

	if ( ! dm_table_exists( 'domains' ) ) {
		return array();
	}

	$tables = dm_get_table_names();

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT * FROM {$tables['domains']} WHERE blog_id = %d ORDER BY active DESC, domain ASC",
			$blog_id
		)
	);

	return is_array( $rows ) ? $rows : array();
}

/**
 * Add a new domain mapping.
 *
 * @param int    $blog_id Blog ID.
 * @param string $domain  Domain name.
 * @param int    $active  Whether domain is primary (1) or not (0).
 * @return bool|int False on failure, insert ID on success.
 */
function dm_add_domain( $blog_id, $domain, $active = 0 ) {
	global $wpdb;

	if ( ! dm_table_exists( 'domains' ) ) {
		if ( class_exists( 'WP_Domain_Mapping_Core' ) ) {
			WP_Domain_Mapping_Core::get_instance()->create_tables();
		}
		if ( ! dm_table_exists( 'domains' ) ) {
			return false;
		}
	}

	$tables  = dm_get_table_names();
	$blog_id = absint( $blog_id );
	$active  = ! empty( $active ) ? 1 : 0;
	$domain  = dm_clean_domain( $domain );

	if ( $blog_id <= 0 || ! dm_validate_domain( $domain ) ) {
		return false;
	}

	if ( dm_get_domain_by_name( $domain ) ) {
		return false;
	}

	if ( $active ) {
		$wpdb->update(
			$tables['domains'],
			array( 'active' => 0 ),
			array( 'blog_id' => $blog_id ),
			array( '%d' ),
			array( '%d' )
		);
	}

	$result = $wpdb->insert(
		$tables['domains'],
		array(
			'blog_id' => $blog_id,
			'domain'  => $domain,
			'active'  => $active,
		),
		array( '%d', '%s', '%d' )
	);

	if ( $result ) {
		dm_log_action( 'add', $domain, $blog_id );
		dm_clear_domain_cache( $blog_id, array( $domain ) );
		return $wpdb->insert_id;
	}

	return false;
}

/**
 * Update domain mapping.
 *
 * @param string      $domain     Domain name (current).
 * @param int         $blog_id    Blog ID.
 * @param int         $active     Whether domain is primary (1) or not (0).
 * @param string|null $new_domain New domain name (optional).
 * @return bool True on success, false on failure.
 */
function dm_update_domain( $domain, $blog_id, $active, $new_domain = null ) {
	global $wpdb;

	if ( ! dm_table_exists( 'domains' ) ) {
		return false;
	}

	$tables  = dm_get_table_names();
	$blog_id = absint( $blog_id );
	$active  = ! empty( $active ) ? 1 : 0;
	$domain  = dm_clean_domain( $domain );
	if ( $blog_id <= 0 || '' === $domain ) {
		return false;
	}

	$old_info    = dm_get_domain_by_name( $domain );
	$old_blog_id = ( is_object( $old_info ) && ! empty( $old_info->blog_id ) ) ? (int) $old_info->blog_id : 0;

	if ( $new_domain && dm_clean_domain( $new_domain ) !== $domain ) {
		$new_domain = dm_clean_domain( $new_domain );

		if ( ! dm_validate_domain( $new_domain ) ) {
			return false;
		}

		if ( dm_get_domain_by_name( $new_domain ) ) {
			return false;
		}
	} else {
		$new_domain = null;
	}

	if ( $active ) {
		$wpdb->update(
			$tables['domains'],
			array( 'active' => 0 ),
			array( 'blog_id' => $blog_id ),
			array( '%d' ),
			array( '%d' )
		);
	}

	$data        = array(
		'active'  => $active,
		'blog_id' => $blog_id,
	);
	$data_format = array( '%d', '%d' );

	if ( $new_domain ) {
		$data['domain'] = $new_domain;
		$data_format[]  = '%s';
	}

	$result = $wpdb->update(
		$tables['domains'],
		$data,
		array( 'domain' => $domain ),
		$data_format,
		array( '%s' )
	);

	if ( false !== $result ) {
		$target_domain = $new_domain ? $new_domain : $domain;
		$stale_domains = $new_domain ? array( $domain, $new_domain ) : array( $domain );
		dm_log_action( 'edit', $target_domain, $blog_id );
		dm_clear_domain_cache( $blog_id, $stale_domains );
		if ( $old_blog_id > 0 && $old_blog_id !== $blog_id ) {
			dm_clear_domain_cache( $old_blog_id, $stale_domains );
		}
		return true;
	}

	return false;
}

/**
 * Delete domain mapping.
 *
 * @param string $domain Domain name.
 * @return bool True on success, false on failure.
 */
function dm_delete_domain( $domain ) {
	global $wpdb;

	if ( ! dm_table_exists( 'domains' ) ) {
		return false;
	}

	$tables      = dm_get_table_names();
	$domain_info = dm_get_domain_by_name( $domain );

	if ( ! $domain_info ) {
		return false;
	}

	$result = $wpdb->delete(
		$tables['domains'],
		array( 'domain' => $domain ),
		array( '%s' )
	);

	if ( $result ) {
		dm_log_action( 'delete', $domain, (int) $domain_info->blog_id );
		dm_clear_domain_cache( (int) $domain_info->blog_id, array( $domain ) );
		return true;
	}

	return false;
}
