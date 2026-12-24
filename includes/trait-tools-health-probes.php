<?php
/**
 * Safe domain health probes, notifications, and cron diagnostics for WP_Domain_Mapping_Tools.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Health check probes and diagnostics extracted from WP_Domain_Mapping_Tools.
 */
trait WP_Domain_Mapping_Tools_Health_Probes_Trait {

    /**
     * Domain health check with timeout control
     */
    private function check_domain_health_with_timeout( $domain, $timeout = 10 ) {
        // Set maximum execution time
        $original_time_limit = ini_get('max_execution_time');
        if ( function_exists('set_time_limit') ) {
            set_time_limit( $timeout + 5 );
        }

        try {
            $result = $this->check_domain_health( $domain );
            return $result;
        } finally {
            // Restore original time limit
            if ( function_exists('set_time_limit') && $original_time_limit ) {
                set_time_limit( $original_time_limit );
            }
        }
    }

    /**
     * Check domain health using WP_Domain_Mapping_Checker anti-SSRF pipeline.
     *
     * Enforces bindable host validation, public IP verification, and
     * wp_safe_remote_head() with zero redirects.
     *
     * @param string $domain Domain to check.
     * @return array<string, mixed> Health check result.
     */
    public function check_domain_health( $domain ) {
        $result = array(
            'domain'        => (string) $domain,
            'last_check'    => current_time( 'mysql' ),
            'dns_status'    => 'error',
            'dns_message'   => __( 'DNS check not performed', 'wp-domain-mapping' ),
            'resolved_ip'   => '',
            'ssl_valid'     => false,
            'ssl_expiry'    => '',
            'accessible'    => false,
            'response_code' => 0,
            'error'         => '',
        );

        $validation = WP_Domain_Mapping_Checker::validate_bindable_host( $domain );
        if ( ! $validation['valid'] ) {
            $result['dns_message'] = implode( ' ', $validation['errors'] );
            $result['error']       = (string) ( $validation['error_code'] ?? 'invalid_domain' );
            return $result;
        }

        $normalized       = $validation['domain'];
        $result['domain'] = $normalized;

        $dns = WP_Domain_Mapping_Checker::probe_dns( $normalized );
        if ( ! empty( $dns['a_records'] ) ) {
            $result['resolved_ip'] = (string) $dns['a_records'][0];
        }

        if ( ! empty( $dns['has_private_ip'] ) ) {
            $result['dns_status']  = 'error';
            $result['dns_message'] = __( 'Domain resolves to a private or reserved IP address and was blocked.', 'wp-domain-mapping' );
            $result['error']       = 'private_ip_blocked';
            return $result;
        }

        if ( ! empty( $dns['resolved'] ) ) {
            if ( true === ( $dns['matches_target'] ?? null ) ) {
                $result['dns_status']  = 'success';
                $result['dns_message'] = ! empty( $dns['expected_cname'] )
                    ? __( 'Domain CNAME record is correctly configured.', 'wp-domain-mapping' )
                    : __( 'Domain A record is correctly pointing to server IP.', 'wp-domain-mapping' );
            } elseif ( false === ( $dns['matches_target'] ?? null ) ) {
                $result['dns_message'] = __( 'Domain is not pointing to the correct server.', 'wp-domain-mapping' );
            } else {
                $result['dns_message'] = __( 'Cannot verify DNS configuration.', 'wp-domain-mapping' );
            }
        } else {
            $result['dns_message'] = __( 'Domain does not resolve to an IP address.', 'wp-domain-mapping' );
        }

        $response = $this->test_domain_connection( $normalized, $dns );
        if ( is_array( $response ) ) {
            $result['accessible']    = ! empty( $response['accessible'] );
            $result['response_code'] = (int) ( $response['response_code'] ?? 0 );
            $result['ssl_valid']     = ! empty( $response['ssl_valid'] );
            $result['ssl_expiry']    = (string) ( $response['ssl_expiry'] ?? '' );
            if ( ! empty( $response['error'] ) ) {
                $result['error'] = (string) $response['error'];
            }
        }

        return $result;
    }

    /**
     * Test domain HTTPS reachability safely via WP_Domain_Mapping_Checker.
     *
     * @param string     $domain     Validated domain name.
     * @param array|null $dns_result Optional prior DNS probe result.
     * @return array<string, mixed> Connection test result.
     */
    private function test_domain_connection( $domain, $dns_result = null ) {
        $probe = WP_Domain_Mapping_Checker::probe_https( $domain, $dns_result );
        $code  = isset( $probe['status_code'] ) ? (int) $probe['status_code'] : 0;

        return array(
            'accessible'    => ! empty( $probe['reachable'] ) && $code >= 200 && $code < 400,
            'response_code' => $code,
            'ssl_valid'     => ! empty( $probe['ssl_valid'] ),
            'ssl_expiry'    => '',
            'error'         => isset( $probe['error'] ) && null !== $probe['error'] ? (string) $probe['error'] : '',
        );
    }

    /**
     * Check if result has health issues
     *
     * @param array $result Health check result
     * @return bool Whether there are issues
     */
    private function has_health_issues( $result ) {
        // Check DNS issues
        if ( $result['dns_status'] !== 'success' ) {
            return true;
        }

        // Check SSL issues
        if ( ! $result['ssl_valid'] ) {
            return true;
        }

        // Check SSL expiry
        if ( ! empty( $result['ssl_expiry'] ) ) {
            $expiry_date = strtotime( $result['ssl_expiry'] );
            $threshold = get_site_option( 'dm_ssl_expiry_threshold', 14 );
            $threshold_date = strtotime( '+' . $threshold . ' days' );

            if ( $expiry_date <= $threshold_date ) {
                return true;
            }
        }

        // Check accessibility issues
        if ( ! $result['accessible'] ) {
            return true;
        }

        return false;
    }

    /**
     * Send health notification
     *
     * @param array $issues Issues found
     */
    private function send_health_notification( $issues ) {
        $notification_email = get_site_option( 'dm_notification_email', get_option( 'admin_email' ) );

        if ( empty( $notification_email ) ) {
            return;
        }

        $site_name = get_bloginfo( 'name' );
        $subject = sprintf( __( '[%s] Domain Mapping Health Alert', 'wp-domain-mapping' ), $site_name );

        // Build email content
        $message = sprintf( __( 'Domain health issues were detected on %s.', 'wp-domain-mapping' ), $site_name ) . "\n\n";
        $message .= __( 'The following domains have issues:', 'wp-domain-mapping' ) . "\n\n";

        foreach ( $issues as $domain => $result ) {
            $message .= sprintf( __( 'Domain: %s', 'wp-domain-mapping' ), $domain ) . "\n";

            // Add DNS status
            if ( $result['dns_status'] !== 'success' ) {
                $message .= "  - " . sprintf( __( 'DNS Issue: %s', 'wp-domain-mapping' ), $result['dns_message'] ) . "\n";
            }

            // Add SSL status
            if ( ! $result['ssl_valid'] ) {
                $message .= "  - " . __( 'SSL Certificate is invalid or missing.', 'wp-domain-mapping' ) . "\n";
            } elseif ( ! empty( $result['ssl_expiry'] ) ) {
                $expiry_date = strtotime( $result['ssl_expiry'] );
                $threshold = get_site_option( 'dm_ssl_expiry_threshold', 14 );
                $threshold_date = strtotime( '+' . $threshold . ' days' );

                if ( $expiry_date <= $threshold_date ) {
                    $message .= "  - " . sprintf(
                        __( 'SSL Certificate expires on %s (within %d days).', 'wp-domain-mapping' ),
                        date( 'Y-m-d', $expiry_date ),
                        $threshold
                    ) . "\n";
                }
            }

            // Add accessibility status
            if ( ! $result['accessible'] ) {
                $message .= "  - " . __( 'Site is not accessible.', 'wp-domain-mapping' ) . "\n";
                if ( $result['response_code'] > 0 ) {
                    $message .= "    " . sprintf( __( 'HTTP Response Code: %d', 'wp-domain-mapping' ), $result['response_code'] ) . "\n";
                }
            }

            $message .= "\n";
        }

        // Add resolution link
        $message .= sprintf(
            __( 'To view and manage these issues, please visit: %s', 'wp-domain-mapping' ),
            network_admin_url( 'settings.php?page=domain-mapping&tab=health' )
        ) . "\n";

        // Send email
        wp_mail( $notification_email, $subject, $message );
    }

    /**
     * Clean up stuck health checks
     */
    public function cleanup_stuck_health_check() {
        $progress = get_site_option( 'dm_health_check_progress', false );

        if ( $progress !== false ) {
            $started_time = strtotime( $progress['started'] );
            $current_time = current_time( 'timestamp' );

            // If health check running for more than 30 minutes, consider it stuck
            if ( ( $current_time - $started_time ) > 1800 ) {
                delete_site_option( 'dm_health_check_queue' );
                delete_site_option( 'dm_health_check_progress' );

                error_log( 'WP Domain Mapping: Cleaned up stuck health check that started at ' . $progress['started'] );
                return true;
            }
        }

        return false;
    }

    /**
     * Get cron status
     */
    public function get_cron_status() {
        $scheduled_info = get_site_option( 'dm_health_check_scheduled', false );
        $next_scheduled = wp_next_scheduled( 'dm_domain_health_check' );
        $last_check = get_site_option( 'dm_last_health_check', false );

        return array(
            'scheduled_info' => $scheduled_info,
            'next_scheduled' => $next_scheduled,
            'next_scheduled_formatted' => $next_scheduled ? date( 'Y-m-d H:i:s', $next_scheduled ) : 'Not scheduled',
            'last_check' => $last_check,
            'last_check_formatted' => $last_check ? date( 'Y-m-d H:i:s', $last_check ) : 'Never',
            'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
            'cron_running' => ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON
        );
    }

    /**
     * Show cron debug info (only show on network admin pages)
     */
    public function show_cron_debug_info() {
        if ( ! is_network_admin() || ! current_user_can( 'manage_network' ) ) {
            return;
        }

        $current_screen = get_current_screen();
        if ( ! $current_screen || $current_screen->id !== 'settings_page_domain-mapping-network' ) {
            return;
        }

        $status = $this->get_cron_status();

        if ( $status['wp_cron_disabled'] ) {
            echo '<div class="notice notice-warning"><p>';
            echo '<strong>WP Domain Mapping:</strong> WordPress Cron is disabled (DISABLE_WP_CRON = true). ';
            echo 'Automatic health checks will not work. Please set up a system cron job.';
            echo '</p></div>';
        }

        // Show next execution time (only in debug mode)
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            echo '<div class="notice notice-info"><p>';
            echo '<strong>Health Check Status:</strong><br>';
            echo 'Next scheduled: ' . esc_html( $status['next_scheduled_formatted'] ) . '<br>';
            echo 'Last check: ' . esc_html( $status['last_check_formatted'] ) . '<br>';
            echo '<a href="' . add_query_arg( 'dm_test_cron', '1' ) . '">Test Cron Execution</a>';
            echo '</p></div>';
        }
    }

    /**
     * Test cron execution (only for debugging)
     */
    public function test_cron_execution() {
        if ( ! isset( $_GET['dm_test_cron'] ) || ! current_user_can( 'manage_network' ) ) {
            return;
        }

        // Manually trigger health check
        $this->scheduled_health_check();

        wp_redirect( remove_query_arg( 'dm_test_cron' ) );
        exit;
    }
}
