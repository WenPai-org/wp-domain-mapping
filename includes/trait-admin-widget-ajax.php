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
     * Executes a single-domain DNS & HTTPS health check scoped strictly to a subsite's own mapped domains.
     *
     * @param string $raw_domain Domain requested by subsite admin.
     * @param int    $blog_id    Current blog ID (enforces anti-IDOR ownership check).
     * @return array<string, mixed>|WP_Error
     */
    public function run_user_domain_health_check( string $raw_domain, int $blog_id ) {
        if ( $this->is_non_root_install() ) {
            return new WP_Error( 'dm_non_root_install', __( '当前多站点未安装在根目录，无法执行域名解析检测。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
        }
        if ( '' === trim( $raw_domain ) ) {
            return new WP_Error( 'dm_missing_domain', __( '未指定待检测的域名。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
        }
        $validation = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_domain );
        if ( empty( $validation['valid'] ) ) {
            $err_msg = ! empty( $validation['errors'] ) && is_array( $validation['errors'] ) ? implode( ' ', $validation['errors'] ) : __( '域名格式无效。', 'wp-domain-mapping' );
            return new WP_Error( 'dm_invalid_domain', $err_msg, array( 'status' => 400 ) );
        }
        $domain = (string) $validation['domain'];
        $info   = dm_get_domain_by_name( $domain );
        if ( ! is_object( $info ) || (int) $info->blog_id !== $blog_id ) {
            return new WP_Error( 'dm_domain_not_owned', __( '只能检测当前站点已绑定的域名。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
        }

        $result = WP_Domain_Mapping_Tools::get_instance()->check_domain_health( $domain );
        dm_save_health_result( $domain, $result );

        $cls       = WP_Domain_Mapping_Admin_Console_Visuals::classify_health_result( $result );
        $dns_ok    = ! empty( $cls['dns_ok'] );
        $ssl_ok    = ! empty( $cls['ssl_ok'] );
        $acc_ok    = ! empty( $cls['acc_ok'] );
        $dns_label = $dns_ok ? __( 'DNS 正常', 'wp-domain-mapping' ) : __( 'DNS 异常', 'wp-domain-mapping' );
        $ssl_label = $ssl_ok ? __( 'HTTPS 有效', 'wp-domain-mapping' ) : __( 'HTTPS 未就绪', 'wp-domain-mapping' );
        $tone      = ( $dns_ok && $ssl_ok && $acc_ok ) ? 'ok' : ( $dns_ok ? 'warn' : 'bad' );

        return array(
            'domain'     => $domain,
            'dns_ok'     => $dns_ok,
            'ssl_ok'     => $ssl_ok,
            'accessible' => $acc_ok,
            'dns_label'  => $dns_label,
            'ssl_label'  => $ssl_label,
            'tone'       => $tone,
            'last_check' => (string) ( $result['last_check'] ?? '' ),
            'message'    => sprintf(
                /* translators: 1: domain, 2: DNS label, 3: HTTPS label */
                __( '%1$s 检测完成：%2$s · %3$s', 'wp-domain-mapping' ),
                $domain,
                $dns_label,
                $ssl_label
            ),
        );
    }

    /**
     * Subsite AJAX handler for on-demand single-domain DNS & HTTPS verification on Tools -> Domain Mapping.
     */
    public function ajax_user_check_domain_health(): void {
        $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['nonce'] ) ) : '';
        if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'dm_user_check_domain_health' ) ) {
            wp_send_json_error( __( '安全校验失败，请刷新页面后重试。', 'wp-domain-mapping' ), 403 );
            return;
        }
        if ( ! $this->can_manage_user_domains() && ! current_user_can( 'manage_network_options' ) ) {
            wp_send_json_error( __( '您没有权限执行当前站点的域名检测。', 'wp-domain-mapping' ), 403 );
            return;
        }

        $raw_domain = isset( $_POST['domain'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['domain'] ) ) : '';
        $res        = $this->run_user_domain_health_check( $raw_domain, (int) get_current_blog_id() );
        if ( is_wp_error( $res ) ) {
            $data   = $res->get_error_data();
            $status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
            wp_send_json_error( $res->get_error_message(), $status );
            return;
        }

        wp_send_json_success( $res );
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
