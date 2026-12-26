<?php
/**
 * Dashboard widget AJAX and health status helpers for WP_Domain_Mapping_Admin.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Widget AJAX and health status methods extracted from WP_Domain_Mapping_Admin.
 */
trait WP_Domain_Mapping_Admin_Widget_Ajax_Trait {

    /**
     * 渲染健康状态内容
     */
    private function render_widget_health_status( $domains ) {
        if ( empty( $domains ) ) {
            echo '<p class="dm-no-domains">' . __( 'No domains to check.', 'wp-domain-mapping' ) . '</p>';
            return;
        }

        $all_healthy = true;
        $issues = array();

        foreach ( $domains as $domain ) {
            $health = dm_get_health_result( $domain->domain );
            if ( $health ) {
                $domain_issues = array();

                if ( isset( $health['accessible'] ) && ! $health['accessible'] ) {
                    $domain_issues[] = __( 'Not accessible', 'wp-domain-mapping' );
                    $all_healthy = false;
                }

                if ( isset( $health['ssl_valid'] ) && ! $health['ssl_valid'] ) {
                    $domain_issues[] = __( 'SSL issue', 'wp-domain-mapping' );
                    $all_healthy = false;
                }

                if ( isset( $health['dns_status'] ) && $health['dns_status'] !== 'success' ) {
                    $domain_issues[] = __( 'DNS issue', 'wp-domain-mapping' );
                    $all_healthy = false;
                }

                if ( ! empty( $domain_issues ) ) {
                    $issues[$domain->domain] = $domain_issues;
                }
            }
        }

        if ( $all_healthy ) {
            echo '<p class="dm-health-good"><span class="dashicons dashicons-yes-alt"></span> ' .
                 __( 'All domains are healthy!', 'wp-domain-mapping' ) . '</p>';
        } else {
            echo '<div class="dm-health-issues">';
            foreach ( $issues as $domain => $domain_issues ) {
                echo '<div class="dm-issue-item">';
                echo '<strong>' . esc_html( $domain ) . ':</strong> ';
                echo '<span class="dm-issue-list">' . implode( ', ', $domain_issues ) . '</span>';
                echo '</div>';
            }
            echo '</div>';
        }

        // 显示最后检查时间
        $last_check = get_site_option( 'dm_widget_last_health_check_' . get_current_blog_id() );
        if ( $last_check ) {
            echo '<p class="dm-last-check">' .
                 sprintf(
                     __( 'Last checked: %s ago', 'wp-domain-mapping' ),
                     human_time_diff( $last_check, current_time( 'timestamp' ) )
                 ) . '</p>';
        }
    }

    /**
     * AJAX刷新小工具状态
     */
    public function ajax_refresh_widget_status() {
        check_ajax_referer( 'domain_mapping', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'wp-domain-mapping' ) );
        }

        ob_start();
        $this->render_dashboard_widget();
        $html = ob_get_clean();

        wp_send_json_success( $html );
    }

    /**
     * AJAX快速健康检查
     */
    /**
     * Resolves the target blog_id for quick health checks.
     *
     * Non-super-admins are strictly locked to their current blog_id to prevent
     * cross-site IDOR attacks.
     *
     * @param mixed $requested_blog_id Optional requested blog_id from POST.
     * @return int
     */
    public function resolve_quick_health_blog_id( $requested_blog_id = null ) {
        $current_blog_id = (int) get_current_blog_id();
        if ( current_user_can( 'manage_network_options' ) && null !== $requested_blog_id ) {
            $candidate = absint( $requested_blog_id );
            if ( $candidate > 0 ) {
                return $candidate;
            }
        }
        return $current_blog_id;
    }

    public function ajax_quick_health_check() {
        check_ajax_referer( 'domain_mapping', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'wp-domain-mapping' ) );
        }

        $blog_id = $this->resolve_quick_health_blog_id( isset( $_POST['blog_id'] ) ? $_POST['blog_id'] : null );
        $domains = dm_get_domains_by_blog_id( $blog_id );

        if ( empty( $domains ) ) {
            wp_send_json_error( __( 'No domains found.', 'wp-domain-mapping' ) );
        }

        // 执行健康检查
        $tools = WP_Domain_Mapping_Tools::get_instance();
        foreach ( $domains as $domain ) {
            $result = $tools->check_domain_health( $domain->domain );
            dm_save_health_result( $domain->domain, $result );
        }

        // 更新最后检查时间
        update_site_option( 'dm_widget_last_health_check_' . $blog_id, current_time( 'timestamp' ) );

        // 返回更新后的健康状态HTML
        ob_start();
        $this->render_widget_health_status( $domains );
        $html = ob_get_clean();

        wp_send_json_success( array(
            'html' => $html,
            'message' => __( 'Health check completed.', 'wp-domain-mapping' )
        ));
    }

    /**
     * 检查域名SSL状态
     */
    private function check_domain_ssl( $domain ) {
        $health_result = dm_get_health_result( $domain );
        return $health_result && isset( $health_result['ssl_valid'] ) && $health_result['ssl_valid'];
    }

    /**
     * 获取域名健康问题
     */
    private function get_domain_health_issues( $blog_id ) {
        $domains = dm_get_domains_by_blog_id( $blog_id );
        $issues = array();

        foreach ( $domains as $domain ) {
            $health_result = dm_get_health_result( $domain->domain );
            if ( $health_result ) {
                if ( ! $health_result['accessible'] || ! $health_result['ssl_valid'] || $health_result['dns_status'] !== 'success' ) {
                    $issues[] = $domain->domain;
                }
            }
        }

        return $issues;
    }
}
