<?php
/**
 * Uninstall cleanup for WP Domain Mapping.
 *
 * Removes plugin site/blog/user options, transients, scheduled cron hooks,
 * and drops plugin database tables unless opted out via `dm_uninstall_drop_tables`.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// 1. Unschedule cron events.
$wpdm_crons = array(
	'dm_domain_health_check',
	'dm_domain_health_check_batch',
	'dm_cleanup_stuck_health_check',
);
foreach ( $wpdm_crons as $wpdm_cron_hook ) {
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( $wpdm_cron_hook );
	}
}

// 2. Delete all network/site options owned by WP Domain Mapping.
$wpdm_site_options = array(
	'dm_ipaddress',
	'dm_cname',
	'dm_301_redirect',
	'dm_redirect_admin',
	'dm_user_settings',
	'dm_no_primary_domain',
	'dm_remote_login',
	'dm_hash',
	'dm_show_toolbar_site_id',
	'dm_dual_host_policy',
	'dm_sso_settings',
	'dm_sso_signing_key',
	'dm_site_admin_hosts',
	'dm_url_rewrite_snapshots',
	'dm_abilities_confirm_secret',
	'dm_domain_health_results',
	'dm_health_check_enabled',
	'dm_health_check_interval',
	'dm_health_check_batch_size',
	'dm_health_check_progress',
	'dm_health_check_queue',
	'dm_health_check_scheduled',
	'dm_health_notifications_enabled',
	'dm_last_health_check',
	'dm_notification_email',
	'dm_ssl_expiry_threshold',
	'dm_idn_warning',
);
foreach ( $wpdm_site_options as $wpdm_opt ) {
	if ( function_exists( 'delete_site_option' ) ) {
		delete_site_option( $wpdm_opt );
	}
	if ( function_exists( 'delete_option' ) ) {
		delete_option( $wpdm_opt );
	}
}

// 3. Delete per-user widget preferences & transients.
if ( function_exists( 'delete_metadata' ) ) {
	delete_metadata( 'user', 0, 'dm_widget_show_health', '', true );
	delete_metadata( 'user', 0, 'dm_idn_warning', '', true );
}
if ( function_exists( 'delete_option' ) ) {
	delete_option( 'dm_admin_host' );
}

global $wpdb;
if ( is_object( $wpdb ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' ) ) {
	$wpdm_prefixes = array( 'dm_confirm_', 'wpdm_confirm_', 'dm_sso_tok_', 'dm_sso_rl_', 'dm_cookie_domain_check_', 'dm_widget_last_health_check_', 'dm_detected_ip_', 'wpdm_site_names_cache_' );
	if ( ! empty( $wpdb->sitemeta ) ) {
		$wpdm_wl_like = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( 'dm_widget_last_health_check_' ) : 'dm_widget_last_health_check_';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdm_wl_like . '%' ) );
	}
	foreach ( $wpdm_prefixes as $wpdm_pref ) {
		$like = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $wpdm_pref ) : $wpdm_pref;
		if ( ! empty( $wpdb->sitemeta ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
					'_site_transient_' . $like . '%',
					'_site_transient_timeout_' . $like . '%'
				)
			);
		}
		if ( ! empty( $wpdb->options ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
					'_site_transient_' . $like . '%',
					'_site_transient_timeout_' . $like . '%',
					'_transient_' . $like . '%',
					'_transient_timeout_' . $like . '%'
				)
			);
		}
	}

	// 4. Drop plugin tables according to uninstall policy (default true, filterable).
	$drop_tables = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'dm_uninstall_drop_tables', true ) : true;
	if ( $drop_tables && ! empty( $wpdb->base_prefix ) ) {
		$tables = array(
			$wpdb->base_prefix . ( defined( 'WP_DOMAIN_MAPPING_TABLE_DOMAINS' ) ? WP_DOMAIN_MAPPING_TABLE_DOMAINS : 'domain_mapping' ),
			$wpdb->base_prefix . ( defined( 'WP_DOMAIN_MAPPING_TABLE_LOGINS' ) ? WP_DOMAIN_MAPPING_TABLE_LOGINS : 'domain_mapping_logins' ),
			$wpdb->base_prefix . ( defined( 'WP_DOMAIN_MAPPING_TABLE_LOGS' ) ? WP_DOMAIN_MAPPING_TABLE_LOGS : 'domain_mapping_logs' ),
		);
		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}
}
