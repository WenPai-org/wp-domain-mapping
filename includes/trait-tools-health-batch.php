<?php
/**
 * Scheduled and batch domain health check handlers for WP_Domain_Mapping_Tools.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Health check scheduling and batch queue methods extracted from WP_Domain_Mapping_Tools.
 */
trait WP_Domain_Mapping_Tools_Health_Batch_Trait {

    /**
     * Schedule health check - improved version
     */
    public function schedule_health_check() {
        // First clear existing schedules
        $this->unschedule_health_check();

        // Check if setting is enabled
        if ( ! get_site_option( 'dm_health_check_enabled', true ) ) {
            return;
        }

        $interval = (string) get_site_option( 'dm_health_check_interval', 'daily' );
        if ( ! in_array( $interval, array( 'hourly', 'twicedaily', 'daily' ), true ) ) {
            $interval = 'daily';
        }
        $next_run  = 'daily' === $interval ? strtotime( 'tomorrow 2:00 AM' ) : ( time() + 3600 );
        $scheduled = wp_schedule_event( $next_run, $interval, 'dm_domain_health_check' );

        // Log scheduling status (WP_DEBUG gated via dm_log_*).
        if ( $scheduled !== false ) {
            dm_log_info( 'Health check scheduled for ' . gmdate( 'Y-m-d H:i:s', $next_run ) );
        } else {
            dm_log_error( 'Failed to schedule health check' );
        }

        // Also set an option to track scheduling status
        update_site_option( 'dm_health_check_scheduled', array(
            'scheduled_at' => current_time( 'timestamp' ),
            'next_run' => $next_run,
            'status' => $scheduled !== false ? 'scheduled' : 'failed'
        ) );
    }

    /**
     * Unschedule health check - improved version
     */
    public function unschedule_health_check() {
        // Clear main health check
        wp_clear_scheduled_hook( 'dm_domain_health_check' );

        // Clear batch processing health check
        wp_clear_scheduled_hook( 'dm_domain_health_check_batch' );

        // Clear cleanup hook
        wp_clear_scheduled_hook( 'dm_cleanup_stuck_health_check' );

        // Clear scheduling status option
        delete_site_option( 'dm_health_check_scheduled' );

        dm_log_info( 'Health check unscheduled' );
    }

    /**
     * Handle manual health check
     */
    public function handle_health_manual_check() {
        if ( isset( $_POST['dm_manual_health_check'] ) && $_POST['dm_manual_health_check'] ) {
            // Verify nonce
            if ( ! isset( $_POST['dm_manual_health_check_nonce'] ) || ! wp_verify_nonce( $_POST['dm_manual_health_check_nonce'], 'dm_manual_health_check' ) ) {
                wp_die( __( 'Security check failed.', 'wp-domain-mapping' ) );
            }

            // Check permissions
            if ( ! current_user_can( 'manage_network_options' ) ) {
                wp_die( __( 'You do not have sufficient permissions to perform this action.', 'wp-domain-mapping' ) );
            }

            // Clear any existing progress data
            delete_site_option( 'dm_health_check_queue' );
            delete_site_option( 'dm_health_check_progress' );

            // Start batch processing
            $started = $this->start_health_check_batch();

            $target_args = $started
                ? array( 'tab' => 'dns-health', 'section' => 'health', 'checking' => 1 )
                : array( 'tab' => 'dns-health', 'section' => 'health', 'error' => 'no_domains' );
            $target_url  = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
                ? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->page_url( $target_args )
                : add_query_arg( array_merge( array( 'page' => 'domain-mapping' ), $target_args ), network_admin_url( 'settings.php' ) );
            wp_safe_redirect( $target_url );
            exit;
        }
    }

    /**
     * Handle health settings save
     */
    public function handle_health_settings_save() {
        if ( isset( $_POST['dm_health_settings'] ) && $_POST['dm_health_settings'] ) {
            // Verify nonce
            if ( ! isset( $_POST['dm_health_settings_nonce'] ) || ! wp_verify_nonce( $_POST['dm_health_settings_nonce'], 'dm_health_settings' ) ) {
                wp_die( __( 'Security check failed.', 'wp-domain-mapping' ) );
            }

            // Check permissions
            if ( ! current_user_can( 'manage_network_options' ) ) {
                wp_die( __( 'You do not have sufficient permissions to perform this action.', 'wp-domain-mapping' ) );
            }

            // Save settings
            $health_check_enabled         = isset( $_POST['health_check_enabled'] ) ? (bool) $_POST['health_check_enabled'] : false;
            $health_check_interval        = isset( $_POST['health_check_interval'] ) ? sanitize_key( (string) wp_unslash( $_POST['health_check_interval'] ) ) : 'daily';
            $health_check_interval        = in_array( $health_check_interval, array( 'hourly', 'twicedaily', 'daily' ), true ) ? $health_check_interval : 'daily';
            $health_notifications_enabled = isset( $_POST['health_notifications_enabled'] ) ? (bool) $_POST['health_notifications_enabled'] : false;
            $notification_email           = isset( $_POST['notification_email'] ) ? sanitize_email( (string) wp_unslash( $_POST['notification_email'] ) ) : '';
            $ssl_expiry_threshold         = max( 1, min( 90, isset( $_POST['ssl_expiry_threshold'] ) ? intval( $_POST['ssl_expiry_threshold'] ) : 14 ) );
            $batch_size                   = max( 3, min( 20, isset( $_POST['health_check_batch_size'] ) ? intval( $_POST['health_check_batch_size'] ) : 5 ) );

            update_site_option( 'dm_health_check_enabled', $health_check_enabled );
            update_site_option( 'dm_health_check_interval', $health_check_interval );
            update_site_option( 'dm_health_notifications_enabled', $health_notifications_enabled );
            update_site_option( 'dm_notification_email', $notification_email );
            update_site_option( 'dm_ssl_expiry_threshold', $ssl_expiry_threshold );
            update_site_option( 'dm_health_check_batch_size', $batch_size );

            if ( $health_check_enabled ) {
                $this->schedule_health_check();
            } else {
                $this->unschedule_health_check();
            }

            $redir_args = array( 'tab' => 'dns-health', 'section' => 'health', 'settings-updated' => 1 );
            $redir_url  = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
                ? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->page_url( $redir_args )
                : add_query_arg( array_merge( array( 'page' => 'domain-mapping' ), $redir_args ), network_admin_url( 'settings.php' ) );
            wp_safe_redirect( $redir_url );
            exit;
        }
    }

    /**
     * AJAX handler for domain health check
     */
    public function ajax_check_domain_health() {
        // Check permissions
        if ( ! current_user_can( 'manage_network_options' ) ) {
            wp_send_json_error( __( 'You do not have sufficient permissions to perform this action.', 'wp-domain-mapping' ) );
        }

        // Verify nonce
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'dm_check_domain_health' ) ) {
            wp_send_json_error( __( 'Security check failed.', 'wp-domain-mapping' ) );
        }

        // Get and validate domain via anti-SSRF host checker
        $raw_domain = isset( $_POST['domain'] ) ? sanitize_text_field( wp_unslash( $_POST['domain'] ) ) : '';
        if ( '' === $raw_domain ) {
            wp_send_json_error( __( 'No domain specified.', 'wp-domain-mapping' ) );
        }

        $validation = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_domain );
        if ( ! $validation['valid'] ) {
            wp_send_json_error( implode( ' ', $validation['errors'] ) );
        }
        $domain = $validation['domain'];

        // Check if this domain belongs to the main site
        $main_site = get_site( get_main_site_id() );
        if ( $main_site && $domain === $main_site->domain ) {
            // Return success for main site without checking
            $result = array(
                'domain' => $domain,
                'last_check' => current_time( 'mysql' ),
                'dns_status' => 'success',
                'dns_message' => __( 'Main site is always accessible', 'wp-domain-mapping' ),
                'resolved_ip' => '',
                'ssl_valid' => strpos( home_url(), 'https://' ) === 0,
                'ssl_expiry' => '',
                'accessible' => true,
                'response_code' => 200
            );

            dm_save_health_result( $domain, $result );
            wp_send_json_success( $result );
            return;
        }

        // Run health check
        $result = $this->check_domain_health( $domain );

        // Save result
        dm_save_health_result( $domain, $result );

        // Return result
        wp_send_json_success( $result );
    }

    /**
     * AJAX handler for batch domain health check
     */
    public function ajax_check_domain_health_batch() {
        // Check permissions
        if ( ! current_user_can( 'manage_network_options' ) ) {
            wp_send_json_error( __( 'You do not have sufficient permissions to perform this action.', 'wp-domain-mapping' ) );
        }

        // Verify nonce
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'dm_check_domain_health_batch' ) ) {
            wp_send_json_error( __( 'Security check failed.', 'wp-domain-mapping' ) );
        }

        // Check if there's a health check in progress
        $progress = get_site_option( 'dm_health_check_progress', false );
        $queue = get_site_option( 'dm_health_check_queue', array() );

        if ( $progress === false && empty( $queue ) ) {
            wp_send_json_success( array(
                'complete' => true,
                'message' => __( 'No health check in progress.', 'wp-domain-mapping' )
            ) );
            return;
        }

        // Process next batch
        $result = $this->process_health_check_batch( true );

        wp_send_json_success( $result );
    }

    /**
     * AJAX handler to stop health check
     */
    public function ajax_stop_health_check() {
        // Check permissions
        if ( ! current_user_can( 'manage_network_options' ) ) {
            wp_send_json_error( __( 'You do not have sufficient permissions to perform this action.', 'wp-domain-mapping' ) );
        }

        // Verify nonce
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'dm_stop_health_check' ) ) {
            wp_send_json_error( __( 'Security check failed.', 'wp-domain-mapping' ) );
        }

        // Clear health check progress data
        delete_site_option( 'dm_health_check_queue' );
        delete_site_option( 'dm_health_check_progress' );

        // Clear related cron tasks
        wp_clear_scheduled_hook( 'dm_domain_health_check_batch' );

        dm_log_info( 'Health check stopped by user' );

        wp_send_json_success( __( 'Health check stopped successfully.', 'wp-domain-mapping' ) );
    }

    /**
     * Scheduled health check - improved version
     */
    public function scheduled_health_check() {
        dm_log_info( 'Starting scheduled health check at ' . current_time( 'mysql' ) );

        // Check if health checks are enabled
        if ( ! get_site_option( 'dm_health_check_enabled', true ) ) {
            dm_log_info( 'Health check is disabled, skipping' );
            return;
        }

        // Update last execution time
        update_site_option( 'dm_last_health_check', current_time( 'timestamp' ) );

        // Start batch processing
        $this->start_health_check_batch();

        dm_log_info( 'Scheduled health check batch started' );
    }

    /**
     * Start batch health check processing
     */
    private function start_health_check_batch() {
        global $wpdb;

        // Clear any existing progress data
        delete_site_option( 'dm_health_check_queue' );
        delete_site_option( 'dm_health_check_progress' );

        // Get all domains to check
        $domains = array();

        // Get mapped domains and owning blog IDs in a single query.
        $mapped_blog_ids = array();
        if ( dm_table_exists( 'domains' ) ) {
            $mapped_rows = (array) $wpdb->get_results( "SELECT blog_id, domain FROM {$this->tables['domains']}" );
            foreach ( $mapped_rows as $mrow ) {
                if ( is_object( $mrow ) && ! empty( $mrow->domain ) ) {
                    $domains[]                                  = (string) $mrow->domain;
                    $mapped_blog_ids[ (int) ( $mrow->blog_id ?? 0 ) ] = true;
                }
            }
        }

        // Add original domains for non-main sites without mapped domains using bounded pagination.
        $main_site_id = get_main_site_id();
        $page_size    = 200;
        $offset       = 0;
        do {
            $slice = get_sites( array(
                'number'                 => $page_size,
                'offset'                 => $offset,
                'site__not_in'           => array( $main_site_id ),
                'update_site_cache'      => false,
                'update_site_meta_cache' => false,
            ) );
            if ( ! is_array( $slice ) || empty( $slice ) ) {
                break;
            }
            foreach ( $slice as $site ) {
                $sid = (int) ( $site->blog_id ?? 0 );
                if ( $sid <= 0 || $sid === $main_site_id || ! empty( $site->deleted ) || isset( $mapped_blog_ids[ $sid ] ) ) {
                    continue;
                }
                if ( ! empty( $site->domain ) ) {
                    $domains[] = (string) $site->domain;
                }
            }
            $offset += $page_size;
        } while ( count( $slice ) === $page_size );

        // Remove duplicates
        $domains = array_values( array_unique( $domains ) );

        if ( empty( $domains ) ) {
            dm_log_info( 'No domains found for health check' );
            return false;
        }

        // Store domains in queue
        update_site_option( 'dm_health_check_queue', $domains );
        update_site_option( 'dm_health_check_progress', array(
            'total' => count( $domains ),
            'processed' => 0,
            'started' => current_time( 'mysql' ),
            'issues' => array()
        ) );

        // Schedule first batch
        wp_schedule_single_event( time() + 1, 'dm_domain_health_check_batch' );

        dm_log_info( 'Health check batch started with ' . count( $domains ) . ' domains' );
        return true;
    }

    /**
     * Process health check batch
     *
     * @param bool $return_data Whether to return data for AJAX
     * @return array|void
     */
    public function process_health_check_batch( $return_data = false ) {
        $queue = get_site_option( 'dm_health_check_queue', array() );
        $progress = get_site_option( 'dm_health_check_progress', array(
            'total' => 0,
            'processed' => 0,
            'started' => current_time( 'mysql' ),
            'issues' => array()
        ) );

        // If queue is empty, complete the process
        if ( empty( $queue ) ) {
            // Send notification if there are issues and notifications are enabled
            if ( ! empty( $progress['issues'] ) && get_site_option( 'dm_health_notifications_enabled', true ) ) {
                $this->send_health_notification( $progress['issues'] );
            }

            // Clean up
            delete_site_option( 'dm_health_check_queue' );
            delete_site_option( 'dm_health_check_progress' );

            // Update last check time
            update_site_option( 'dm_last_health_check', current_time( 'timestamp' ) );

            if ( $return_data ) {
                return array(
                    'complete' => true,
                    'total' => isset($progress['total']) ? $progress['total'] : 0,
                    'processed' => isset($progress['processed']) ? $progress['processed'] : 0,
                    'message' => __( 'Health check completed successfully.', 'wp-domain-mapping' )
                );
            }
            return;
        }

        // Get batch size
        $batch_size = get_site_option( 'dm_health_check_batch_size', 5 ); // Reduced default batch size

        // Process batch
        $batch = array_splice( $queue, 0, $batch_size );
        $processed_in_batch = 0;

        // Get main site domain to skip it
        $main_site = get_site( get_main_site_id() );
        $main_domain = $main_site ? $main_site->domain : '';

        foreach ( $batch as $domain ) {
            // Skip main site domain
            if ( $domain === $main_domain ) {
                $progress['processed']++;
                $processed_in_batch++;
                continue;
            }

            try {
                // Execute health check with timeout control
                $start_time = microtime(true);
                $result = $this->check_domain_health_with_timeout( $domain, 10 ); // 10 second timeout
                $end_time = microtime(true);

                // Record check duration
                $result['check_duration'] = round($end_time - $start_time, 2);

                // Save result
                dm_save_health_result( $domain, $result );

                // Check for issues
                if ( $this->has_health_issues( $result ) ) {
                    $progress['issues'][$domain] = $result;
                }

            } catch ( Exception $e ) {
                // Log error but continue processing
                dm_log_error( 'Health check error for ' . $domain, array( 'exception' => $e->getMessage() ) );

                // Save error result
                $error_result = array(
                    'domain' => $domain,
                    'last_check' => current_time( 'mysql' ),
                    'error' => $e->getMessage(),
                    'dns_status' => 'error',
                    'ssl_valid' => false,
                    'accessible' => false
                );
                dm_save_health_result( $domain, $error_result );
            }

            $progress['processed']++;
            $processed_in_batch++;

        }

        // Update queue and progress
        update_site_option( 'dm_health_check_queue', $queue );
        update_site_option( 'dm_health_check_progress', $progress );

        // If there are still unprocessed domains, schedule next batch
        if ( ! empty( $queue ) && ! $return_data ) {
            wp_schedule_single_event( time() + 3, 'dm_domain_health_check_batch' ); // 3 second interval
        }

        if ( $return_data ) {
            $remaining = count( $queue );
            $percentage = $progress['total'] > 0 ? round( ( $progress['processed'] / $progress['total'] ) * 100 ) : 100;

            return array(
                'complete' => empty( $queue ),
                'total' => $progress['total'],
                'processed' => $progress['processed'],
                'remaining' => $remaining,
                'percentage' => $percentage,
                'processed_in_batch' => $processed_in_batch,
                'message' => sprintf(
                    __( 'Processed %d of %d domains (%d%% complete)', 'wp-domain-mapping' ),
                    $progress['processed'],
                    $progress['total'],
                    $percentage
                )
            );
        }
    }
}
