<?php
/**
 * Legacy subsite dashboard widget rendering for WP_Domain_Mapping_Admin.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dashboard widget rendering methods extracted from WP_Domain_Mapping_Admin.
 */
trait WP_Domain_Mapping_Admin_Dashboard_Widget_Trait {

    /**
     * 添加仪表盘小工具
     */
    public function add_dashboard_widget() {
        if ( class_exists( '\\WPMU_Dashboard\\Widgets\\WidgetRegistry' ) ) {
            return;
        }
        // 只在子站显示，不在主站显示
        if ( is_main_site() ) {
            return;
        }

        // 检查用户权限和设置
        if ( ! current_user_can( 'manage_options' ) || ! get_site_option( 'dm_user_settings' ) ) {
            return;
        }

        wp_add_dashboard_widget(
            'dm_domain_status_widget',
            __( 'Domain Mapping Status', 'wp-domain-mapping' ),
            array( $this, 'render_dashboard_widget' ),
            array( $this, 'render_dashboard_widget_config' )
        );
    }

    /**
     * 渲染仪表盘小工具
     */
     public function render_dashboard_widget() {
         global $wpdb;
         $blog_id = get_current_blog_id();
         $domains = dm_get_domains_by_blog_id( $blog_id );
         $show_health_status = get_user_meta( get_current_user_id(), 'dm_widget_show_health', true );
         $show_health_status = ( $show_health_status === '' ) ? '1' : $show_health_status;
         ?>
         <style>
         .dm-dashboard-widget{padding:0}
         .dm-dashboard-widget>div{margin-bottom:15px;padding-bottom:15px;border-bottom:1px solid #eee}
         .dm-dashboard-widget>div:last-child{margin-bottom:0;padding-bottom:0;border-bottom:none}
         .dm-dashboard-widget h4{margin:0 0 8px 0;font-size:13px;font-weight:600;color:#1d2327;display:flex;align-items:center;justify-content:space-between}
         .dm-domain-primary{font-size:14px;display:flex;align-items:center;gap:8px}
         .dm-domain-primary a{text-decoration:none;color:#2271b1}
         .dm-domain-primary a:hover{color:#135e96;text-decoration:underline}
         .dm-no-primary{color:#666;font-style:italic;display:flex;align-items:center;gap:8px}
         .dm-stats-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;text-align:center}
         .dm-stat{background:#f0f0f1;padding:10px;border-radius:4px}
         .dm-stat-value{display:block;font-size:24px;font-weight:600;color:#2271b1;line-height:1}
         .dm-stat-label{display:block;font-size:11px;color:#666;margin-top:5px}
         .dm-domains-list ul{margin:0;padding:0;list-style:none}
         .dm-domains-list li{padding:5px 0;display:flex;align-items:center;gap:5px}
         .dm-domains-list a{text-decoration:none;color:#50575e}
         .dm-domains-list a:hover{color:#2271b1}
         .dm-badge-primary{background:#2271b1;color:#fff;font-size:11px;padding:2px 6px;border-radius:3px;margin-left:auto}
         .dm-health-status{position:relative}
         .dm-refresh-health{padding:2px 4px!important;min-height:24px!important;line-height:1!important}
         .dm-refresh-health .dashicons{font-size:16px;width:16px;height:16px}
         .dm-health-good{color:#46b450;display:flex;align-items:center;gap:5px;margin:0}
         .dm-health-issues{background:#fcf0f1;border:1px solid #f0c4c6;border-radius:4px;padding:10px}
         .dm-issue-item{margin-bottom:5px}
         .dm-issue-item:last-child{margin-bottom:0}
         .dm-issue-list{color:#d63638;font-size:12px}
         .dm-last-check{margin:8px 0 0;font-size:12px;color:#666;font-style:italic}
         .dm-dns-info code{background:#f0f0f1;padding:3px 6px;border-radius:3px;font-family:Consolas,Monaco,monospace;font-size:12px}
         .dm-activity-list{margin:0;padding:0;list-style:none}
         .dm-activity-list li{padding:6px 0;border-bottom:1px solid #f0f0f1;font-size:12px}
         .dm-activity-list li:last-child{border-bottom:none;padding-bottom:0}
         .dm-activity-action{display:inline-block;padding:2px 6px;border-radius:3px;font-size:11px;font-weight:600;margin-right:5px}
         .dm-action-add{background-color:#dff0d8;color:#3c763d}
         .dm-action-edit{background-color:#d9edf7;color:#31708f}
         .dm-action-delete{background-color:#f2dede;color:#a94442}
         .dm-activity-domain{font-weight:500;color:#1d2327}
         .dm-activity-meta{display:block;color:#666;margin-top:2px}
         .dm-quick-actions{display:flex;gap:10px}
         .dm-quick-actions .button{flex:1;display:flex;align-items:center;justify-content:center;gap:5px}
         .dm-quick-actions .dashicons{font-size:16px;width:16px;height:16px;line-height:1}
         .dm-loading{opacity:.6;pointer-events:none}
         .dm-loading::after{content:'';position:absolute;top:50%;left:50%;width:20px;height:20px;margin:-10px 0 0 -10px;border:2px solid #f0f0f1;border-top-color:#2271b1;border-radius:50%;animation:dm-spin 1s linear infinite}
         @keyframes dm-spin{to{transform:rotate(360deg)}
         }
         @media screen and (max-width:782px){.dm-stats-grid{grid-template-columns:repeat(3,1fr);gap:5px}
         .dm-stat{padding:8px 5px}
         .dm-stat-value{font-size:20px}
         .dm-quick-actions{flex-direction:column}
         .dm-quick-actions .button{width:100%}
         }
         #dm_domain_status_widget .postbox-header{cursor:move}
         #dm_domain_status_widget.closed .inside{display:none}
         </style>

         <div class="dm-dashboard-widget">
             <!-- 1. 主域名状态 -->
             <div class="dm-primary-domain">
                 <h4><?php _e( 'Primary Domain', 'wp-domain-mapping' ); ?></h4>
                 <?php
                 $primary = wp_list_filter( $domains, array( 'active' => 1 ) );
                 if ( ! empty( $primary ) ) {
                     $primary_domain = reset( $primary );
                     $ssl_status = $this->check_domain_ssl( $primary_domain->domain );
                     ?>
                     <p class="dm-domain-primary">
                         <span class="dashicons dashicons-admin-site-alt3"></span>
                         <strong>
                             <a href="<?php echo esc_url( ( $ssl_status ? 'https://' : 'http://' ) . $primary_domain->domain ); ?>" target="_blank">
                                 <?php echo esc_html( $primary_domain->domain ); ?>
                             </a>
                         </strong>
                         <?php if ( $ssl_status ): ?>
                             <span class="dashicons dashicons-lock" style="color: #46b450;" title="<?php esc_attr_e( 'SSL Active', 'wp-domain-mapping' ); ?>"></span>
                         <?php else: ?>
                             <span class="dashicons dashicons-unlock" style="color: #d63638;" title="<?php esc_attr_e( 'No SSL', 'wp-domain-mapping' ); ?>"></span>
                         <?php endif; ?>
                     </p>
                     <?php
                 } else {
                     $orig_url = WP_Domain_Mapping_Core::get_instance()->get_original_url( 'siteurl' );
                     $orig_domain = parse_url( $orig_url, PHP_URL_HOST );
                     ?>
                     <p class="dm-no-primary">
                         <span class="dashicons dashicons-admin-site"></span>
                         <?php _e( 'Using original domain:', 'wp-domain-mapping' ); ?>
                         <strong><?php echo esc_html( $orig_domain ); ?></strong>
                     </p>
                     <?php
                 }
                 ?>
             </div>

             <!-- 2. 映射域名统计 -->
             <div class="dm-domains-stats">
                 <h4><?php _e( 'Domain Statistics', 'wp-domain-mapping' ); ?></h4>
                 <div class="dm-stats-grid">
                     <div class="dm-stat">
                         <span class="dm-stat-value"><?php echo count( $domains ); ?></span>
                         <span class="dm-stat-label"><?php _e( 'Total Domains', 'wp-domain-mapping' ); ?></span>
                     </div>
                     <div class="dm-stat">
                         <span class="dm-stat-value"><?php echo count( wp_list_filter( $domains, array( 'active' => 1 ) ) ); ?></span>
                         <span class="dm-stat-label"><?php _e( 'Primary', 'wp-domain-mapping' ); ?></span>
                     </div>
                     <div class="dm-stat">
                         <span class="dm-stat-value"><?php echo count( wp_list_filter( $domains, array( 'active' => 0 ) ) ); ?></span>
                         <span class="dm-stat-label"><?php _e( 'Secondary', 'wp-domain-mapping' ); ?></span>
                     </div>
                 </div>
             </div>

             <!-- 3. 映射域名列表 -->
             <?php if ( ! empty( $domains ) && count( $domains ) > 1 ): ?>
             <div class="dm-domains-list">
                 <h4><?php _e( 'All Mapped Domains', 'wp-domain-mapping' ); ?></h4>
                 <ul>
                     <?php foreach ( $domains as $domain ): ?>
                         <li>
                             <span class="dashicons dashicons-admin-links"></span>
                             <a href="<?php echo esc_url( 'http://' . $domain->domain ); ?>" target="_blank">
                                 <?php echo esc_html( $domain->domain ); ?>
                             </a>
                             <?php if ( $domain->active ): ?>
                                 <span class="dm-badge-primary"><?php _e( 'Primary', 'wp-domain-mapping' ); ?></span>
                             <?php endif; ?>
                         </li>
                     <?php endforeach; ?>
                 </ul>
             </div>
             <?php endif; ?>

             <!-- 4. 健康状态（可选） -->
             <?php if ( $show_health_status == '1' ): ?>
             <div class="dm-health-status" id="dm-widget-health-status">
                 <h4>
                     <?php _e( 'Health Status', 'wp-domain-mapping' ); ?>
                     <button type="button" class="button-link dm-refresh-health" data-blog-id="<?php echo $blog_id; ?>">
                         <span class="dashicons dashicons-update"></span>
                         <span class="screen-reader-text"><?php _e( 'Refresh', 'wp-domain-mapping' ); ?></span>
                     </button>
                 </h4>
                 <div class="dm-health-content">
                     <?php $this->render_widget_health_status( $domains ); ?>
                 </div>
             </div>
             <?php endif; ?>

             <!-- 5. DNS 配置提示 -->
             <?php
             $ipaddress = get_site_option( 'dm_ipaddress' );
             $cname = get_site_option( 'dm_cname' );
             if ( ( $ipaddress || $cname ) && empty( $domains ) ):
             ?>
             <div class="dm-dns-info">
                 <h4><?php _e( 'DNS Configuration', 'wp-domain-mapping' ); ?></h4>
                 <p class="description">
                     <?php if ( $cname ): ?>
                         <?php printf( __( 'Point your domain CNAME to: %s', 'wp-domain-mapping' ), '<code>' . esc_html( $cname ) . '</code>' ); ?>
                     <?php elseif ( $ipaddress ): ?>
                         <?php printf( __( 'Point your domain A record to: %s', 'wp-domain-mapping' ), '<code>' . esc_html( $ipaddress ) . '</code>' ); ?>
                     <?php endif; ?>
                 </p>
             </div>
             <?php endif; ?>

             <!-- 6. 最近活动 -->
             <?php
             $recent_logs = $wpdb->get_results( $wpdb->prepare(
                 "SELECT * FROM {$this->tables['logs']} WHERE blog_id = %d ORDER BY timestamp DESC LIMIT 3",
                 $blog_id
             ));
             if ( ! empty( $recent_logs ) ):
             ?>
             <div class="dm-recent-activity">
                 <h4><?php _e( 'Recent Activity', 'wp-domain-mapping' ); ?></h4>
                 <ul class="dm-activity-list">
                     <?php foreach ( $recent_logs as $log ):
                         $user = get_userdata( $log->user_id );
                         $username = $user ? $user->display_name : __( 'Unknown', 'wp-domain-mapping' );
                     ?>
                         <li>
                             <span class="dm-activity-action dm-action-<?php echo esc_attr( $log->action ); ?>">
                                 <?php echo esc_html( dm_format_action_name( $log->action ) ); ?>
                             </span>
                             <span class="dm-activity-domain"><?php echo esc_html( $log->domain ); ?></span>
                             <span class="dm-activity-meta">
                                 <?php
                                 printf(
                                     __( 'by %s %s ago', 'wp-domain-mapping' ),
                                     esc_html( $username ),
                                     human_time_diff( strtotime( $log->timestamp ), current_time( 'timestamp' ) )
                                 );
                                 ?>
                             </span>
                         </li>
                     <?php endforeach; ?>
                 </ul>
             </div>
             <?php endif; ?>

             <!-- 7. 快速操作 -->
             <div class="dm-quick-actions">
                 <a href="<?php echo admin_url( 'tools.php?page=domainmapping' ); ?>" class="button button-primary">
                     <?php _e( 'Manage Domains', 'wp-domain-mapping' ); ?>
                 </a>
                 <?php if ( ! empty( $domains ) ): ?>
                 <button type="button" class="button dm-check-all-health" data-blog-id="<?php echo $blog_id; ?>">
                     <?php _e( 'Check Health', 'wp-domain-mapping' ); ?>
                 </button>
                 <?php endif; ?>
             </div>
         </div>

         <script type="text/javascript">
         (function($) {
             'use strict';

             // 等待小工具完全渲染
             $(document).ready(function() {
                 console.log('DM Widget: Document ready');

                 // 初始化变量
                 var ajaxUrl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
                 var nonce = '<?php echo esc_js( wp_create_nonce( 'domain_mapping' ) ); ?>';

                 // 检查元素是否存在
                 console.log('Refresh button count:', $('.dm-refresh-health').length);
                 console.log('Check all button count:', $('.dm-check-all-health').length);

                 // 刷新健康状态
                 $('#dm_domain_status_widget').on('click', '.dm-refresh-health', function(e) {
                     e.preventDefault();
                     e.stopPropagation();

                     console.log('Refresh health clicked');

                     var $button = $(this);
                     var $healthContent = $('.dm-health-content');
                     var blogId = $button.data('blog-id');

                     // 禁用按钮
                     $button.prop('disabled', true).blur();
                     $button.find('.dashicons').addClass('dashicons-update-spin');
                     $healthContent.addClass('dm-loading');

                     $.ajax({
                         url: ajaxUrl,
                         type: 'POST',
                         dataType: 'json',
                         data: {
                             action: 'dm_quick_health_check',
                             blog_id: blogId,
                             nonce: nonce
                         },
                         success: function(response) {
                             console.log('Health check response:', response);

                             if (response.success) {
                                 $healthContent.html(response.data.html);

                                 // 显示成功消息
                                 var $widget = $('#dm_domain_status_widget');
                                 var $notice = $('<div class="notice notice-success is-dismissible"><p>' +
                                               response.data.message + '</p></div>');

                                 $widget.find('.inside').prepend($notice);

                                 setTimeout(function() {
                                     $notice.fadeOut(function() {
                                         $(this).remove();
                                     });
                                 }, 3000);
                             } else {
                                 $('#dm_domain_status_widget .inside').prepend('<div class="notice notice-error"><p>' + $('<div/>').text(response.data || '操作失败').html() + '</p></div>');
                             }
                         },
                         error: function(xhr, status, error) {
                             console.error('AJAX error:', status, error);
                             $('#dm_domain_status_widget .inside').prepend('<div class="notice notice-error"><p>健康检查请求失败</p></div>');
                         },
                         complete: function() {
                             $button.prop('disabled', false);
                             $button.find('.dashicons').removeClass('dashicons-update-spin');
                             $healthContent.removeClass('dm-loading');
                         }
                     });
                 });

                 // 检查所有域名健康状态
                 $('#dm_domain_status_widget').on('click', '.dm-check-all-health', function(e) {
                     e.preventDefault();
                     e.stopPropagation();

                     console.log('Check all health clicked');

                     var $button = $(this);
                     var blogId = $button.data('blog-id');
                     var originalHtml = $button.html();

                     // 禁用按钮
                     $button.prop('disabled', true).blur();
                     $button.html('<span class="dashicons dashicons-update dashicons-update-spin"></span> Processing...');

                     $.ajax({
                         url: ajaxUrl,
                         type: 'POST',
                         dataType: 'json',
                         data: {
                             action: 'dm_quick_health_check',
                             blog_id: blogId,
                             nonce: nonce
                         },
                         success: function(response) {
                             console.log('Check all response:', response);

                             if (response.success) {
                                 // 更新健康状态区域
                                 var $healthSection = $('#dm-widget-health-status');
                                 if ($healthSection.length) {
                                     $healthSection.find('.dm-health-content').html(response.data.html);

                                     if (!$healthSection.is(':visible')) {
                                         $healthSection.slideDown();
                                     }
                                 }

                                 // 显示成功消息
                                 var $widget = $('#dm_domain_status_widget');
                                 var $notice = $('<div class="notice notice-success is-dismissible"><p>' +
                                               response.data.message + '</p></div>');

                                 $widget.find('.inside').prepend($notice);

                                 setTimeout(function() {
                                     $notice.fadeOut(function() {
                                         $(this).remove();
                                     });
                                 }, 3000);
                             } else {
                                 $('#dm_domain_status_widget .inside').prepend('<div class="notice notice-error"><p>' + $('<div/>').text(response.data || wpDomainMapping.messages.error).html() + '</p></div>');
                             }
                         },
                         error: function(xhr, status, error) {
                             console.error('AJAX error:', status, error);
                             $('#dm_domain_status_widget .inside').prepend('<div class="notice notice-error"><p>' + $('<div/>').text(wpDomainMapping.messages.error).html() + '</p></div>');
                         },
                         complete: function() {
                             $button.prop('disabled', false);
                             $button.html(originalHtml);
                         }
                     });
                 });
             });
         })(jQuery);
         </script>
         <?php
    }

    /**
     * 渲染小工具配置
     */
    public function render_dashboard_widget_config() {
        // 处理表单提交 - WordPress 会在保存前调用这个方法
        if ( 'POST' == $_SERVER['REQUEST_METHOD'] && isset( $_POST['widget_id'] ) && $_POST['widget_id'] == 'dm_domain_status_widget' ) {
            // 重要：checkbox 未勾选时不会在 $_POST 中出现
            $show_health = isset( $_POST['dm_widget_show_health'] ) ? '1' : '0';
            update_user_meta( get_current_user_id(), 'dm_widget_show_health', $show_health );
        }

        // 获取当前设置
        $show_health = get_user_meta( get_current_user_id(), 'dm_widget_show_health', true );
        $show_health = ( $show_health === '' ) ? '1' : $show_health; // 默认显示
        ?>
        <p>
            <label for="dm_widget_show_health">
                <input type="checkbox" id="dm_widget_show_health" name="dm_widget_show_health" value="1" <?php checked( $show_health, '1' ); ?> />
                <?php _e( 'Show health status', 'wp-domain-mapping' ); ?>
            </label>
        </p>
        <script type="text/javascript">
        jQuery(document).ready(function($) {
            // 提供实时预览
            $('#dm_widget_show_health').on('change', function() {
                var $healthSection = $('#dm-widget-health-status');
                if ($(this).is(':checked')) {
                    $healthSection.slideDown();
                } else {
                    $healthSection.slideUp();
                }
            });
        });
        </script>
        <?php
    }
}
