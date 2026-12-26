<?php
/**
 * Legacy subsite dashboard widget rendering for WP_Domain_Mapping_Admin.
 *
 * Used only when WP Multisite Dashboard (`WidgetRegistry`) is not active.
 * Respects WordPress native dashboard skin, 400 font-weight, and safe external links.
 *
 * @package WP_Domain_Mapping
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Dashboard_Widget_Trait {

	/** Registers subsite dashboard widget when WPMU Dashboard registry is absent. */
	public function add_dashboard_widget() {
		if ( class_exists( '\\WPMU_Dashboard\\Widgets\\WidgetRegistry' ) ) {
			return;
		}
		if ( is_main_site() ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ! get_site_option( 'dm_user_settings' ) ) {
			return;
		}

		if ( class_exists( 'Wenpai_Admin_Loader', false ) ) {
			Wenpai_Admin_Loader::enqueue( array( 'full' => false ) );
		}
		wp_add_dashboard_widget(
			'dm_domain_status_widget',
			__( '当前站点域名绑定', 'wp-domain-mapping' ),
			array( $this, 'render_dashboard_widget' ),
			array( $this, 'render_dashboard_widget_config' )
		);
	}

	/** Renders the native WordPress subsite dashboard widget. */
	public function render_dashboard_widget() {
		global $wpdb;
		$blog_id            = get_current_blog_id();
		$domains            = dm_get_domains_by_blog_id( $blog_id );
		$show_health_status = get_user_meta( get_current_user_id(), 'dm_widget_show_health', true );
		$show_health_status = ( '' === $show_health_status ) ? '1' : $show_health_status;
		?>
		<style>
		.dm-dashboard-widget{padding:0;font-weight:400}
		.dm-dashboard-widget>div{margin-bottom:14px;padding-bottom:14px;border-bottom:1px solid var(--wenpai-line)}
		.dm-dashboard-widget>div:last-child{margin-bottom:0;padding-bottom:0;border-bottom:none}
		.dm-dashboard-widget h4{margin:0 0 8px;font-size:13px;font-weight:400;color:var(--wenpai-ink);display:flex;align-items:center;justify-content:space-between}
		.dm-domain-primary{font-size:14px;display:flex;align-items:center;gap:6px;margin:0}
		.dm-domain-primary a{text-decoration:none}
		.dm-no-primary{color:var(--wenpai-ink-3);display:flex;align-items:center;gap:6px;margin:0}
		.dm-stats-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;text-align:center}
		.dm-stat{background:var(--wenpai-surface-soft);padding:10px 8px;border-radius:4px}
		.dm-stat-value{display:block;font-size:20px;font-weight:400;font-variant-numeric:tabular-nums;color:var(--wenpai-ink);line-height:1.2}
		.dm-stat-label{display:block;font-size:12px;color:var(--wenpai-ink-3);margin-top:4px}
		.dm-domains-list ul,.dm-activity-list{margin:0;padding:0;list-style:none}
		.dm-domains-list li{padding:4px 0;display:flex;align-items:center;gap:6px}
		.dm-domains-list a{text-decoration:none}
		.dm-badge-primary{background:var(--wenpai-accent-soft);color:var(--wenpai-accent);font-size:11px;padding:2px 6px;border-radius:3px;margin-left:auto}
		.dm-health-status{position:relative}
		.dm-refresh-health{padding:2px 4px;min-height:24px;line-height:1}
		.dm-health-good,.dm-ssl-ok{color:var(--wenpai-ok);display:inline-flex;align-items:center;gap:4px;margin:0}
		.dm-ssl-bad{color:var(--wenpai-bad)}
		.dm-health-issues{background:var(--wenpai-bad-soft);border:1px solid var(--wenpai-line);border-radius:4px;padding:8px 10px}
		.dm-issue-item{margin-bottom:4px;font-size:12px}
		.dm-issue-item:last-child{margin-bottom:0}
		.dm-issue-list{color:var(--wenpai-bad)}
		.dm-last-check{margin:6px 0 0;font-size:12px;color:var(--wenpai-ink-3)}
		.dm-activity-list li{padding:5px 0;border-bottom:1px solid var(--wenpai-line-soft);font-size:12px}
		.dm-activity-list li:last-child{border-bottom:none;padding-bottom:0}
		.dm-activity-action{display:inline-block;padding:1px 6px;border-radius:3px;font-size:11px;font-weight:400;margin-right:4px;background:var(--wenpai-surface-soft);color:var(--wenpai-ink)}
		.dm-activity-domain{font-weight:400;color:var(--wenpai-ink)}
		.dm-activity-meta{display:block;color:var(--wenpai-ink-3);margin-top:2px}
		.dm-quick-actions{display:flex;gap:8px}
		.dm-quick-actions .button{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:4px}
		.dm-loading{opacity:.6;pointer-events:none}
		</style>

		<div class="dm-dashboard-widget wenpai-embed">
			<div class="dm-primary-domain">
				<h4><?php esc_html_e( '主域名', 'wp-domain-mapping' ); ?></h4>
				<?php
				$primary = wp_list_filter( $domains, array( 'active' => 1 ) );
				if ( ! empty( $primary ) ) {
					$primary_domain = reset( $primary );
					$ssl_status     = $this->check_domain_ssl( $primary_domain->domain );
					$primary_href   = ( $ssl_status ? 'https://' : 'http://' ) . $primary_domain->domain;
					?>
					<p class="dm-domain-primary">
						<span class="dashicons dashicons-admin-site-alt3"></span>
						<a href="<?php echo esc_url( $primary_href ); ?>" target="_blank" rel="noopener noreferrer">
							<?php echo esc_html( $primary_domain->domain ); ?> ↗
						</a>
						<?php if ( $ssl_status ) : ?>
							<span class="dashicons dashicons-lock dm-ssl-ok" title="<?php esc_attr_e( 'SSL 有效', 'wp-domain-mapping' ); ?>"></span>
						<?php else : ?>
							<span class="dashicons dashicons-unlock dm-ssl-bad" title="<?php esc_attr_e( '未启用 SSL', 'wp-domain-mapping' ); ?>"></span>
						<?php endif; ?>
					</p>
					<?php
				} else {
					?>
					<p class="dm-no-primary">
						<span class="dashicons dashicons-admin-site"></span>
						<?php esc_html_e( '当前站点使用默认网络地址，尚未绑定独立域名。', 'wp-domain-mapping' ); ?>
					</p>
					<?php
				}
				?>
			</div>

			<div class="dm-domains-stats">
				<h4><?php esc_html_e( '域名统计', 'wp-domain-mapping' ); ?></h4>
				<div class="dm-stats-grid">
					<div class="dm-stat">
						<span class="dm-stat-value"><?php echo esc_html( (string) count( $domains ) ); ?></span>
						<span class="dm-stat-label"><?php esc_html_e( '已绑定', 'wp-domain-mapping' ); ?></span>
					</div>
					<div class="dm-stat">
						<span class="dm-stat-value"><?php echo esc_html( (string) count( wp_list_filter( $domains, array( 'active' => 1 ) ) ) ); ?></span>
						<span class="dm-stat-label"><?php esc_html_e( '主域', 'wp-domain-mapping' ); ?></span>
					</div>
					<div class="dm-stat">
						<span class="dm-stat-value"><?php echo esc_html( (string) count( wp_list_filter( $domains, array( 'active' => 0 ) ) ) ); ?></span>
						<span class="dm-stat-label"><?php esc_html_e( '别名', 'wp-domain-mapping' ); ?></span>
					</div>
				</div>
			</div>

			<?php if ( ! empty( $domains ) && count( $domains ) > 1 ) : ?>
			<div class="dm-domains-list">
				<h4><?php esc_html_e( '全部绑定域名', 'wp-domain-mapping' ); ?></h4>
				<ul>
					<?php foreach ( $domains as $domain ) : ?>
						<li>
							<span class="dashicons dashicons-admin-links"></span>
							<a href="<?php echo esc_url( dm_ensure_protocol( $domain->domain ) ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html( $domain->domain ); ?> ↗
							</a>
							<?php if ( ! empty( $domain->active ) ) : ?>
								<span class="dm-badge-primary"><?php esc_html_e( '主域', 'wp-domain-mapping' ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php endif; ?>

			<?php if ( '1' === (string) $show_health_status ) : ?>
			<div class="dm-health-status" id="dm-widget-health-status">
				<h4>
					<?php esc_html_e( '健康状态', 'wp-domain-mapping' ); ?>
					<button type="button" class="button-link dm-refresh-health" data-blog-id="<?php echo esc_attr( (string) $blog_id ); ?>">
						<span class="dashicons dashicons-update"></span>
						<span class="screen-reader-text"><?php esc_html_e( '刷新', 'wp-domain-mapping' ); ?></span>
					</button>
				</h4>
				<div class="dm-health-content">
					<?php $this->render_widget_health_status( $domains ); ?>
				</div>
			</div>
			<?php endif; ?>

			<?php
			$ipaddress = get_site_option( 'dm_ipaddress' );
			$cname     = get_site_option( 'dm_cname' );
			if ( ( $ipaddress || $cname ) && empty( $domains ) ) :
				?>
			<div class="dm-dns-info">
				<h4><?php esc_html_e( 'DNS 解析指引', 'wp-domain-mapping' ); ?></h4>
				<p class="description">
					<?php if ( $cname ) : ?>
						<?php printf( esc_html__( '请将域名 CNAME 指向：%s', 'wp-domain-mapping' ), '<code>' . esc_html( $cname ) . '</code>' ); ?>
					<?php elseif ( $ipaddress ) : ?>
						<?php printf( esc_html__( '请将域名 A 记录指向：%s', 'wp-domain-mapping' ), '<code>' . esc_html( $ipaddress ) . '</code>' ); ?>
					<?php endif; ?>
				</p>
			</div>
			<?php endif; ?>

			<?php
			$recent_logs = dm_table_exists( 'logs' )
				? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->tables['logs']} WHERE blog_id = %d ORDER BY timestamp DESC LIMIT 3", $blog_id ) )
				: array();
			if ( ! empty( $recent_logs ) ) :
				?>
			<div class="dm-recent-activity">
				<h4><?php esc_html_e( '近期变更', 'wp-domain-mapping' ); ?></h4>
				<ul class="dm-activity-list">
					<?php
					foreach ( $recent_logs as $log ) :
						$user     = get_userdata( $log->user_id );
						$username = $user ? $user->display_name : __( '未知用户', 'wp-domain-mapping' );
						?>
						<li>
							<span class="dm-activity-action"><?php echo esc_html( dm_format_action_name( $log->action ) ); ?></span>
							<span class="dm-activity-domain"><?php echo esc_html( $log->domain ); ?></span>
							<span class="dm-activity-meta">
								<?php
								printf(
									/* translators: 1: user name, 2: human time diff */
									esc_html__( '%1$s · %2$s前', 'wp-domain-mapping' ),
									esc_html( $username ),
									esc_html( human_time_diff( strtotime( $log->timestamp ), current_time( 'timestamp' ) ) )
								);
								?>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php endif; ?>

			<div class="dm-quick-actions">
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=domainmapping' ) ); ?>" class="button button-primary">
					<?php esc_html_e( '管理域名', 'wp-domain-mapping' ); ?>
				</a>
				<?php if ( ! empty( $domains ) ) : ?>
				<button type="button" class="button dm-check-all-health" data-blog-id="<?php echo esc_attr( (string) $blog_id ); ?>">
					<?php esc_html_e( '检查健康', 'wp-domain-mapping' ); ?>
				</button>
				<?php endif; ?>
			</div>
		</div>

		<script type="text/javascript">
		(function($) {
			'use strict';
			$(function() {
				var ajaxUrl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
				var nonce = '<?php echo esc_js( wp_create_nonce( 'domain_mapping' ) ); ?>';
				var txtChecking = '<?php echo esc_js( __( '检测中...', 'wp-domain-mapping' ) ); ?>';
				var txtError = '<?php echo esc_js( __( '健康检查请求失败，请稍后重试。', 'wp-domain-mapping' ) ); ?>';

				function pushWidgetNotice(msg, isOk) {
					var $inside = $('#dm_domain_status_widget .inside');
					$inside.find('.dm-widget-notice').remove();
					var cls = isOk ? 'notice notice-success dm-widget-notice' : 'notice notice-error dm-widget-notice';
					var $n = $('<div class="' + cls + '"></div>').append($('<p></p>').text(msg));
					$inside.prepend($n);
					if (isOk) {
						setTimeout(function() {
							$n.fadeOut(function() { $(this).remove(); });
						}, 3000);
					}
				}

				function runQuickCheck($button, withLabel) {
					var blogId = $button.data('blog-id');
					var $healthContent = $('#dm_domain_status_widget .dm-health-content');
					var origText = $button.text();
					$button.prop('disabled', true);
					if (withLabel) {
						$button.text(txtChecking);
					}
					$healthContent.addClass('dm-loading');

					$.ajax({
						url: ajaxUrl,
						type: 'POST',
						dataType: 'json',
						data: { action: 'dm_quick_health_check', blog_id: blogId, nonce: nonce }
					}).done(function(response) {
						if (response && response.success && response.data) {
							var $healthSection = $('#dm-widget-health-status');
							if ($healthSection.length) {
								$healthSection.find('.dm-health-content').html(response.data.html || '');
								if (!$healthSection.is(':visible')) {
									$healthSection.slideDown();
								}
							}
							pushWidgetNotice(response.data.message || '<?php echo esc_js( __( '健康检查已完成。', 'wp-domain-mapping' ) ); ?>', true);
						} else {
							pushWidgetNotice((response && typeof response.data === 'string') ? response.data : txtError, false);
						}
					}).fail(function() {
						pushWidgetNotice(txtError, false);
					}).always(function() {
						$button.prop('disabled', false);
						if (withLabel) {
							$button.text(origText);
						}
						$healthContent.removeClass('dm-loading');
					});
				}

				$('#dm_domain_status_widget').on('click', '.dm-refresh-health', function(e) {
					e.preventDefault();
					runQuickCheck($(this), false);
				});
				$('#dm_domain_status_widget').on('click', '.dm-check-all-health', function(e) {
					e.preventDefault();
					runQuickCheck($(this), true);
				});
			});
		})(jQuery);
		</script>
		<?php
	}

	/** Renders widget display option toggle. */
	public function render_dashboard_widget_config() {
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['widget_id'] ) && 'dm_domain_status_widget' === $_POST['widget_id'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress dashboard widget control handles nonce.
			$show_health = isset( $_POST['dm_widget_show_health'] ) ? '1' : '0';
			update_user_meta( get_current_user_id(), 'dm_widget_show_health', $show_health );
		}

		$show_health = get_user_meta( get_current_user_id(), 'dm_widget_show_health', true );
		$show_health = ( '' === $show_health ) ? '1' : $show_health;
		?>
		<p>
			<label for="dm_widget_show_health">
				<input type="checkbox" id="dm_widget_show_health" name="dm_widget_show_health" value="1" <?php checked( $show_health, '1' ); ?> />
				<?php esc_html_e( '显示域名健康状态', 'wp-domain-mapping' ); ?>
			</label>
		</p>
		<?php
	}
}
