<?php
/**
 * DNS Setup & Domain Health tab (`dns-health` with `health` | `dns` subnav) for WP Domain Mapping 4.0 Shell.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Console_Tabs_Dns_Health_Trait {

	/** Tab 2: DNS guide & domain health checks (`health` | `dns`). */
	private function render_dns_health_tab( string $default_section = '' ): void {
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only subnav selector.
		$raw_sec = isset( $_GET['section'] ) ? sanitize_key( (string) wp_unslash( $_GET['section'] ) ) : $default_section;
		$section = in_array( $raw_sec, array( 'health', 'dns' ), true ) ? $raw_sec : 'health';

		Wenpai_Admin_UI::subnav( array(
			'current' => $section,
			'items'   => array(
				array( 'id' => 'health', 'label' => __( '域名健康检查', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'dns-health', 'section' => 'health' ) ) ),
				array( 'id' => 'dns', 'label' => __( 'DNS 解析指南', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'dns-health', 'section' => 'dns' ) ) ),
			),
		) );

		if ( 'dns' === $section ) {
			$this->render_dns_guide_section();
		} else {
			$this->render_health_check_section();
		}
	}

	/** Sub-view 2a: Batch & per-domain health check, live progress, SSL/HTTP table & cron/alert settings. */
	private function render_health_check_section(): void {
		global $wpdb;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
		$paged       = isset( $_GET['health_paged'] ) ? max( 1, absint( $_GET['health_paged'] ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page    = isset( $_GET['health_per_page'] ) ? max( 1, min( 200, absint( $_GET['health_per_page'] ) ) ) : 20;
		$offset      = ( $paged - 1 ) * $per_page;
		$all_domains = array();
		$domains     = array();
		$total       = 0;
		$healthy     = 0;
		$unhealthy   = 0;
		$unchecked   = 0;

		if ( dm_table_exists( 'domains' ) ) {
			$tables      = dm_get_table_names();
			$total       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tables['domains']}" );
			$all_domains = (array) $wpdb->get_results( "SELECT blog_id, domain, active FROM {$tables['domains']} ORDER BY blog_id ASC, active DESC, domain ASC" );
			$domains     = array_slice( $all_domains, $offset, $per_page );
		}

		foreach ( $all_domains as $stat_item ) {
			$s_dom = (string) $stat_item->domain;
			$s_res = dm_get_health_result( $s_dom );
			if ( ! is_array( $s_res ) ) {
				++$unchecked;
			} else {
				dm_is_domain_healthy( $s_dom ) ? ++$healthy : ++$unhealthy;
			}
		}

		$progress = get_site_option( 'dm_health_check_progress', false );
		$rows     = array();
		foreach ( $domains as $item ) {
			$bid   = (int) $item->blog_id;
			$dom   = (string) $item->domain;
			$sname = function_exists( 'get_blog_option' ) ? (string) get_blog_option( $bid, 'blogname', '' ) : '';
			$res   = dm_get_health_result( $dom );

			if ( ! is_array( $res ) ) {
				$dns_html  = '<span class="dm-status-muted">' . esc_html__( '未检测', 'wp-domain-mapping' ) . '</span>';
				$ssl_html  = '<span class="dm-status-muted">' . esc_html__( '未检测', 'wp-domain-mapping' ) . '</span>';
				$http_html = '<span class="dm-status-muted">' . esc_html__( '未检测', 'wp-domain-mapping' ) . '</span>';
				$checked   = '—';
			} else {
				$dns_ok   = isset( $res['dns_status'] ) && 'success' === $res['dns_status'];
				$dns_html = '<span class="' . ( $dns_ok ? 'dm-status-ok' : 'dm-status-bad' ) . '">'
					. esc_html( $dns_ok ? __( '解析正常', 'wp-domain-mapping' ) : __( '解析异常', 'wp-domain-mapping' ) ) . '</span>';

				$ssl_ok   = ! empty( $res['ssl_valid'] );
				$exp_raw  = isset( $res['ssl_expiry'] ) ? (string) $res['ssl_expiry'] : '';
				$exp_ts   = '' !== $exp_raw ? strtotime( $exp_raw ) : false;
				$exp_date = false !== $exp_ts ? ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', $exp_ts ) : date( 'Y-m-d', $exp_ts ) ) : '';
				$ssl_lbl  = $ssl_ok
					? ( '' !== $exp_date ? sprintf( __( '有效（%s）', 'wp-domain-mapping' ), $exp_date ) : __( '有效', 'wp-domain-mapping' ) )
					: __( '证书异常', 'wp-domain-mapping' );
				$ssl_html = '<span class="' . ( $ssl_ok ? 'dm-status-ok' : 'dm-status-bad' ) . '">' . esc_html( $ssl_lbl ) . '</span>';

				$acc_ok    = ! empty( $res['accessible'] );
				$http_code = isset( $res['response_code'] ) ? (int) $res['response_code'] : 0;
				$http_lbl  = $acc_ok
					? ( $http_code > 0 ? sprintf( 'HTTP %d · %s', $http_code, __( '可达', 'wp-domain-mapping' ) ) : __( '可达', 'wp-domain-mapping' ) )
					: ( $http_code > 0 ? sprintf( 'HTTP %d · %s', $http_code, __( '不可达', 'wp-domain-mapping' ) ) : __( '不可达', 'wp-domain-mapping' ) );
				$http_html = '<span class="' . ( $acc_ok ? 'dm-status-ok' : 'dm-status-bad' ) . '">' . esc_html( $http_lbl ) . '</span>';
				$checked   = '' !== (string) ( $res['last_check'] ?? '' ) ? (string) $res['last_check'] : '—';
			}

			$site_meta = '' !== $sname ? '#' . $bid . ' ' . $sname : '#' . $bid;
			$dom_cell  = '<div class="dm-domain-cell"><span>' . esc_html( $dom ) . '</span>';
			if ( ! empty( $item->active ) ) {
				$dom_cell .= ' ' . Wenpai_Admin_UI::pill_html( array( 'text' => __( '主域', 'wp-domain-mapping' ), 'state' => 'ok' ) );
			}
			$dom_cell .= '<span class="dm-site-meta">' . esc_html( $site_meta ) . '</span></div>';

			$rows[] = array(
				'domain'  => array( 'html' => $dom_cell ),
				'dns'     => array( 'html' => $dns_html ),
				'ssl'     => array( 'html' => $ssl_html ),
				'http'    => array( 'html' => $http_html ),
				'checked' => $checked,
				'actions' => array(
					'html' => '<button type="button" class="btn btn-ghost dm-check-health-btn" data-domain="' . esc_attr( $dom ) . '">' . esc_html__( '检测', 'wp-domain-mapping' ) . '</button>',
				),
			);
		}

		$post_url     = $this->page_url( array( 'tab' => 'dns-health', 'section' => 'health' ) );
		$manual_nonce = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( 'dm_manual_health_check', 'dm_manual_health_check_nonce', true, false ) : '';

		echo '<div class="wenpai-stack wenpai-measure-wide">';
		Wenpai_Admin_UI::stat_hub( array(
			'stats' => array(
				array( 'label' => __( '已检测域名', 'wp-domain-mapping' ), 'value' => (string) ( $healthy + $unhealthy ), 'desc' => sprintf( __( '总计 %d 条映射', 'wp-domain-mapping' ), $total ) ),
				array( 'label' => __( '运行健康', 'wp-domain-mapping' ), 'value' => (string) $healthy ),
				array( 'label' => __( '待排查异常', 'wp-domain-mapping' ), 'value' => (string) $unhealthy ),
				array( 'label' => __( '尚未检测', 'wp-domain-mapping' ), 'value' => (string) $unchecked ),
			),
		) );

		if ( is_array( $progress ) ) {
			$total_q = max( 0, (int) ( $progress['total'] ?? 0 ) );
			$done_q  = max( 0, (int) ( $progress['processed'] ?? 0 ) );
			$pct     = $total_q > 0 ? min( 100, (int) round( ( $done_q / $total_q ) * 100 ) ) : 0;
			$stop_cf = Wenpai_Admin_UI::confirm_attrs(
				__( '确认停止当前正在运行的域名批量健康检查队列？', 'wp-domain-mapping' ),
				array( 'title' => __( '确认停止检测', 'wp-domain-mapping' ), 'danger' => true, 'ok_label' => __( '确认停止', 'wp-domain-mapping' ) )
			);
			Wenpai_Admin_UI::card_open( array(
				'title'             => __( '批量检测进度', 'wp-domain-mapping' ),
				'tile'              => false,
				'head_control_html' => '<button type="button" class="btn btn-ghost dm-stop-batch-health"' . $stop_cf . '>' . esc_html__( '停止检测', 'wp-domain-mapping' ) . '</button>',
			) );
			echo '<div class="dm-health-progress-box" data-dm-health-running="1" data-dm-pct="' . esc_attr( (string) $pct ) . '">';
			echo '<p class="dm-health-progress-text">' . esc_html( sprintf( __( '已检测 %1$d / %2$d 个域名（%3$d%%）', 'wp-domain-mapping' ), $done_q, $total_q, $pct ) ) . '</p>';
			echo '<div class="dm-progress-track"><div class="dm-progress-fill" data-dm-progress="' . esc_attr( (string) $pct ) . '"></div></div>';
			echo '<p class="dm-hint">' . esc_html__( '批量检测正在后台分批推进，页面会自动更新进度，可安全离开当前页。', 'wp-domain-mapping' ) . '</p>';
			echo '</div>';
			Wenpai_Admin_UI::card_close();
		}

		$head_ctl = is_array( $progress )
			? '<button type="button" class="btn btn-secondary dm-start-batch-health">' . esc_html__( '继续检测', 'wp-domain-mapping' ) . '</button>'
			: '<form method="post" action="' . esc_url( $post_url ) . '">' . $manual_nonce
				. '<input type="hidden" name="dm_manual_health_check" value="1">'
				. '<button type="submit" class="btn btn-secondary">' . esc_html__( '批量检测', 'wp-domain-mapping' ) . '</button></form>';

		Wenpai_Admin_UI::card_open( array(
			'title'             => __( '域名健康检查明细', 'wp-domain-mapping' ),
			'tile'              => false,
			'head_control_html' => $head_ctl,
		) );
		if ( empty( $rows ) ) {
			Wenpai_Admin_UI::empty_state( array(
				'icon' => 'shield-check',
				'text' => __( '暂无待检测域名', 'wp-domain-mapping' ),
				'meta' => __( '在「域名与日志」绑定独立域名后，即可在此执行 DNS、SSL 与 HTTP 健康检查。', 'wp-domain-mapping' ),
			) );
		} else {
			Wenpai_Admin_UI::table( array(
				'columns' => array(
					'domain'  => __( '域名与站点', 'wp-domain-mapping' ),
					'dns'     => __( 'DNS', 'wp-domain-mapping' ),
					'ssl'     => __( 'SSL 证书', 'wp-domain-mapping' ),
					'http'    => __( 'HTTP 状态', 'wp-domain-mapping' ),
					'checked' => array( 'label' => __( '最近检测', 'wp-domain-mapping' ), 'num' => true ),
					'actions' => __( '操作', 'wp-domain-mapping' ),
				),
				'rows'    => $rows,
			) );
		}

		$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 1;
		if ( $total_pages > 1 ) {
			$h_base = array( 'tab' => 'dns-health', 'section' => 'health', 'health_per_page' => $per_page );
			echo '<div class="wenpai-row dm-pagination">';
			if ( $paged > 1 ) {
				echo '<a class="btn btn-ghost" href="' . esc_url( $this->page_url( array_merge( $h_base, array( 'health_paged' => $paged - 1 ) ) ) ) . '">' . esc_html__( '上一页', 'wp-domain-mapping' ) . '</a>';
			}
			echo '<span class="meta">' . esc_html( sprintf( __( '第 %1$d / %2$d 页（共 %3$d 条）', 'wp-domain-mapping' ), $paged, $total_pages, $total ) ) . '</span>';
			if ( $paged < $total_pages ) {
				echo '<a class="btn btn-ghost" href="' . esc_url( $this->page_url( array_merge( $h_base, array( 'health_paged' => $paged + 1 ) ) ) ) . '">' . esc_html__( '下一页', 'wp-domain-mapping' ) . '</a>';
			}
			echo '</div>';
		}
		Wenpai_Admin_UI::card_close();

		$this->render_health_schedule_settings_card( $post_url );
		echo '</div>';
	}

	/** Renders scheduled health check & email alert settings form wired to trait-tools-health-batch.php. */
	private function render_health_schedule_settings_card( string $post_url ): void {
		$enabled    = (bool) get_site_option( 'dm_health_check_enabled', true );
		$interval   = (string) get_site_option( 'dm_health_check_interval', 'daily' );
		$notify_on  = (bool) get_site_option( 'dm_health_notifications_enabled', true );
		$email      = (string) get_site_option( 'dm_notification_email', function_exists( 'get_option' ) ? (string) get_option( 'admin_email', '' ) : '' );
		$ssl_days   = (int) get_site_option( 'dm_ssl_expiry_threshold', 14 );
		$batch_size = (int) get_site_option( 'dm_health_check_batch_size', 5 );
		$nonce_html = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( 'dm_health_settings', 'dm_health_settings_nonce', true, false ) : '';

		Wenpai_Admin_UI::card_open( array( 'title' => __( '定时巡检与异常告警设置', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $nonce_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="dm_health_settings" value="1">';
		echo '<div class="dm-switch-list">';
		echo $this->switch_row_html( 'dm-hc-enabled', 'health_check_enabled', __( '开启自动定时健康巡检', 'wp-domain-mapping' ), $enabled, __( '按计划在后台分批检测全部映射域名的 DNS、SSL 与 HTTP 可达性。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="dm-when-group" data-wenpai-when="#dm-hc-enabled"' . ( $enabled ? '' : ' hidden inert' ) . '>';
		$interval_sel = '<select id="dm-hc-interval" name="health_check_interval" class="dm-row-input">'
			. '<option value="daily"' . selected( $interval, 'daily', false ) . '>' . esc_html__( '每天一次（推荐）', 'wp-domain-mapping' ) . '</option>'
			. '<option value="twicedaily"' . selected( $interval, 'twicedaily', false ) . '>' . esc_html__( '每 12 小时一次', 'wp-domain-mapping' ) . '</option>'
			. '<option value="hourly"' . selected( $interval, 'hourly', false ) . '>' . esc_html__( '每小时一次', 'wp-domain-mapping' ) . '</option>'
			. '</select>';
		echo $this->control_row_html( 'dm-hc-interval', __( '自动巡检周期', 'wp-domain-mapping' ), $interval_sel ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$batch_in = '<input type="number" id="dm-hc-batch" name="health_check_batch_size" class="dm-row-input" min="3" max="20" value="' . esc_attr( (string) $batch_size ) . '">';
		echo $this->control_row_html( 'dm-hc-batch', __( '每批检测数', 'wp-domain-mapping' ), $batch_in, __( '范围 3 至 20，适当控制单批域名数量可避免检测请求超时。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';

		echo $this->switch_row_html( 'dm-hc-notify', 'health_notifications_enabled', __( '异常时发送邮件告警', 'wp-domain-mapping' ), $notify_on, __( '检测到解析失败、站点不可达或 SSL 证书临期时自动发送告警邮件。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="dm-when-group" data-wenpai-when="#dm-hc-notify"' . ( $notify_on ? '' : ' hidden inert' ) . '>';
		$email_in = '<input type="email" id="dm-hc-email" name="notification_email" class="dm-row-input" value="' . esc_attr( $email ) . '" placeholder="ops@wenpai.org">';
		echo $this->control_row_html( 'dm-hc-email', __( '告警通知邮箱', 'wp-domain-mapping' ), $email_in ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$ssl_in = '<input type="number" id="dm-hc-ssl-days" name="ssl_expiry_threshold" class="dm-row-input" min="1" max="90" value="' . esc_attr( (string) $ssl_days ) . '">';
		echo $this->control_row_html( 'dm-hc-ssl-days', __( 'SSL 临期提醒天数', 'wp-domain-mapping' ), $ssl_in, __( '范围 1 至 90 天，证书剩余有效期低于此天数即触发告警。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div></div>';
		Wenpai_Admin_UI::card_foot( array(
			'start'   => true,
			'meta'    => __( '保存后将自动同步更新定时巡检计划', 'wp-domain-mapping' ),
			'actions' => array(
				array( 'type' => 'submit', 'variant' => 'primary', 'label' => __( '保存设置', 'wp-domain-mapping' ) ),
			),
		) );
		echo '</form>';
		Wenpai_Admin_UI::card_close();
	}

	/** Sub-view 2b: DNS setup guide (CNAME recommended, A record with auto-detected IP & one-click copy). */
	private function render_dns_guide_section(): void {
		$dm_cname    = trim( (string) get_site_option( 'dm_cname', '' ) );
		$dm_ip       = trim( (string) get_site_option( 'dm_ipaddress', '' ) );
		$detected_ip = '' === $dm_ip && function_exists( 'dm_detect_server_ip' ) ? dm_detect_server_ip() : '';
		$active_ips  = '' !== $dm_ip ? array_values( array_filter( array_map( 'trim', explode( ',', $dm_ip ) ) ) ) : ( '' !== $detected_ip ? array( $detected_ip ) : array() );
		$settings_go = $this->page_url( array( 'tab' => 'settings', 'section' => 'general' ) );

		echo '<div class="wenpai-stack wenpai-measure-wide">';
		if ( '' === $dm_cname && '' === $dm_ip ) {
			Wenpai_Admin_UI::notice( array(
				'level' => 'info',
				'text'  => '' !== $detected_ip
					? sprintf( __( '尚未在「设置与自检」保存服务器指向，以下暂按自动探测到的服务器 IP（%s）生成 A 记录示例。', 'wp-domain-mapping' ), $detected_ip )
					: __( '尚未配置服务器 CNAME 或 IP 地址，请先在「设置与自检」填写后再将解析指南发给子站管理员。', 'wp-domain-mapping' ),
			) );
		}

		Wenpai_Admin_UI::card_open( array(
			'title'             => __( 'CNAME 方式（推荐）', 'wp-domain-mapping' ),
			'tile'              => false,
			'head_control_html' => '' !== $dm_cname
				? '<button type="button" class="btn btn-ghost dm-copy-btn" data-copy="' . esc_attr( $dm_cname ) . '">' . esc_html__( '复制目标', 'wp-domain-mapping' ) . '</button>'
				: '<a class="btn btn-ghost" href="' . esc_url( $settings_go ) . '">' . esc_html__( '配置 CNAME', 'wp-domain-mapping' ) . '</a>',
		) );
		if ( '' !== $dm_cname ) {
			echo '<p class="dm-hint">' . esc_html__( '将独立域名的 CNAME 记录指向以下主机名；服务器迁移或更换 IP 时无需逐个修改子站解析。', 'wp-domain-mapping' ) . '</p>';
			$cname_copy = '<div class="dm-copy-cell"><code>' . esc_html( $dm_cname ) . '</code><button type="button" class="btn btn-ghost dm-copy-btn" data-copy="' . esc_attr( $dm_cname ) . '">' . esc_html__( '复制', 'wp-domain-mapping' ) . '</button></div>';
			Wenpai_Admin_UI::table( array(
				'columns' => array( 'type' => __( '记录类型', 'wp-domain-mapping' ), 'host' => __( '主机记录', 'wp-domain-mapping' ), 'value' => __( '记录值（指向目标）', 'wp-domain-mapping' ), 'ttl' => array( 'label' => 'TTL', 'num' => true ) ),
				'rows'    => array(
					array( 'type' => 'CNAME', 'host' => '@（主域）', 'value' => array( 'html' => $cname_copy ), 'ttl' => '3600' ),
					array( 'type' => 'CNAME', 'host' => 'www', 'value' => array( 'html' => $cname_copy ), 'ttl' => '3600' ),
				),
			) );
		} else {
			echo '<p class="dm-hint">' . esc_html__( '未设置服务器 CNAME 主机。建议在「设置与自检」填写统一的接入域名（如 cname.wenpai.org），便于后续接入 CDN 或更换源站 IP。', 'wp-domain-mapping' ) . '</p>';
		}
		Wenpai_Admin_UI::card_close();

		$primary_ip = ! empty( $active_ips ) ? $active_ips[0] : '';
		Wenpai_Admin_UI::card_open( array(
			'title'             => '' !== $dm_ip ? __( 'A 记录方式', 'wp-domain-mapping' ) : __( 'A 记录方式（自动探测服务器 IP）', 'wp-domain-mapping' ),
			'tile'              => false,
			'head_control_html' => '' !== $primary_ip
				? '<button type="button" class="btn btn-ghost dm-copy-btn" data-copy="' . esc_attr( implode( ',', $active_ips ) ) . '">' . esc_html__( '复制 IP', 'wp-domain-mapping' ) . '</button>'
				: '<a class="btn btn-ghost" href="' . esc_url( $settings_go ) . '">' . esc_html__( '配置 IP', 'wp-domain-mapping' ) . '</a>',
		) );
		if ( ! empty( $active_ips ) ) {
			$a_rows = array();
			foreach ( $active_ips as $ip_val ) {
				$ip_copy  = '<div class="dm-copy-cell"><code>' . esc_html( $ip_val ) . '</code><button type="button" class="btn btn-ghost dm-copy-btn" data-copy="' . esc_attr( $ip_val ) . '">' . esc_html__( '复制', 'wp-domain-mapping' ) . '</button></div>';
				$a_rows[] = array( 'type' => 'A', 'host' => '@（主域）', 'value' => array( 'html' => $ip_copy ), 'ttl' => '3600' );
			}
			$www_copy = '<div class="dm-copy-cell"><code>' . esc_html( $primary_ip ) . '</code><button type="button" class="btn btn-ghost dm-copy-btn" data-copy="' . esc_attr( $primary_ip ) . '">' . esc_html__( '复制', 'wp-domain-mapping' ) . '</button></div>';
			$a_rows[] = array( 'type' => 'A', 'host' => 'www', 'value' => array( 'html' => $www_copy ), 'ttl' => '3600' );
			Wenpai_Admin_UI::table( array(
				'columns' => array( 'type' => __( '记录类型', 'wp-domain-mapping' ), 'host' => __( '主机记录', 'wp-domain-mapping' ), 'value' => __( '记录值（服务器 IP）', 'wp-domain-mapping' ), 'ttl' => array( 'label' => 'TTL', 'num' => true ) ),
				'rows'    => $a_rows,
			) );
		} else {
			echo '<p class="dm-hint">' . esc_html__( '未能自动探测到服务器公网 IP，请在「设置与自检」手工填写服务器 IP 地址。', 'wp-domain-mapping' ) . '</p>';
		}
		Wenpai_Admin_UI::card_close();

		Wenpai_Admin_UI::card_open( array( 'title' => __( '常见解析注意事项', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<ul class="dm-tips-list">';
		echo '<li>' . esc_html__( 'DNS 记录修改后通常在 10 分钟至 48 小时内完成全球同步，请耐心等待本地递归 DNS 缓存刷新。', 'wp-domain-mapping' ) . '</li>';
		echo '<li>' . esc_html__( '若需同时支持裸域（@）与 www 子域访问，请分别添加对应记录，或在 DNS 服务商启用根域 CNAME 扁平化（ALIAS / ANAME）。', 'wp-domain-mapping' ) . '</li>';
		echo '<li>' . esc_html__( '接入 Cloudflare 或第三方 CDN 代理时，请确保源站已签发有效 HTTPS 证书并匹配对应的回源 SSL 模式，避免重定向循环。', 'wp-domain-mapping' ) . '</li>';
		echo '<li>' . esc_html__( '多级子域与中文/国际化域名（IDN）需在 Web 服务器（Nginx / Apache / OpenResty）虚拟主机中放行对应域名并部署 SSL 证书。', 'wp-domain-mapping' ) . '</li>';
		echo '<li>' . esc_html__( '解析配置完成后，可切换至「域名健康检查」点击「检测」，核验 DNS 解析、SSL 到期时间与 HTTP 状态码。', 'wp-domain-mapping' ) . '</li>';
		echo '</ul>';
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}
}
