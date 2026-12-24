<?php
/**
 * Settings, environment self-check, ecosystem linkage & help tabs (`settings`, `help`) for WP Domain Mapping 4.0 Shell.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Console_Tabs_Ops_Trait {

	/** Tab 5: Server settings (`general`) & environment self-check + ecosystem (`env`). */
	private function render_settings_tab( bool $hide_wl, string $default_section = '' ): void {
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only subnav selector.
		$raw_sec = isset( $_GET['section'] ) ? sanitize_key( (string) wp_unslash( $_GET['section'] ) ) : $default_section;
		$section = in_array( $raw_sec, array( 'general', 'env' ), true ) ? $raw_sec : 'general';

		Wenpai_Admin_UI::subnav( array(
			'current' => $section,
			'items'   => array(
				array( 'id' => 'general', 'label' => __( '基础设置', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'settings', 'section' => 'general' ) ) ),
				array( 'id' => 'env', 'label' => __( '环境自检', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'settings', 'section' => 'env' ) ) ),
			),
		) );

		if ( 'env' === $section ) {
			$this->render_settings_env_section( $hide_wl );
		} else {
			$this->render_settings_general_section( $hide_wl );
		}
	}

	/** Sub-view 5a: Server DNS targets, mapping behavior toggles & S2 WenPai Leaf unlock gate. */
	private function render_settings_general_section( bool $hide_wl ): void {
		$this->render_sunrise_banner_if_needed();

		$ip_addr         = (string) get_site_option( 'dm_ipaddress', '' );
		$detected_ip     = '' === $ip_addr && function_exists( 'dm_detect_server_ip' ) ? dm_detect_server_ip() : '';
		$cname           = (string) get_site_option( 'dm_cname', '' );
		$redirect_301    = (int) get_site_option( 'dm_301_redirect', 0 );
		$redirect_admin  = (int) get_site_option( 'dm_redirect_admin', 1 );
		$user_settings   = (int) get_site_option( 'dm_user_settings', 1 );
		$no_primary      = (int) get_site_option( 'dm_no_primary_domain', 0 );
		$remote_login    = (int) get_site_option( 'dm_remote_login', 0 );
		$toolbar_site_id = (int) get_site_option( 'dm_show_toolbar_site_id', 0 );
		$post_url        = $this->page_url( array( 'tab' => 'settings', 'section' => 'general' ) );
		$nonce           = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';

		echo '<div class="wenpai-stack wenpai-measure-wide">';

		Wenpai_Admin_UI::card_open( array( 'title' => __( '服务器配置与域名映射选项', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="save_settings">';
		echo '<div class="dm-switch-list">';
		$ip_ph   = '' !== $detected_ip ? $detected_ip : '203.0.113.10';
		$ip_desc = '' !== $detected_ip ? sprintf( __( '自动探测到当前服务器 IP：%s', 'wp-domain-mapping' ), $detected_ip ) : '';
		echo $this->input_row_html( 'dm-set-ip', 'ipaddress', __( '服务器 IP 地址', 'wp-domain-mapping' ), $ip_addr, $ip_ph, __( '多个 IP 以逗号分隔，用于生成 A 记录解析指南。', 'wp-domain-mapping' ), $ip_desc ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->input_row_html( 'dm-set-cname', 'cname', __( '服务器 CNAME 域名', 'wp-domain-mapping' ), $cname, 'cname.wenpai.org', __( '优先级高于 IP，推荐填写统一接入域名用于 CNAME 解析指南。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-set-redir-admin', 'always_redirect_admin', __( '重定向管理后台至原始网络域名', 'wp-domain-mapping' ), 1 === $redirect_admin, __( '保持后台登录走原始网络域名，避免多域 Cookie 冲突。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$remote_attrs = array(
			'data-wenpai-depends-on'    => 'always_redirect_admin',
			'data-wenpai-depends-value' => '1',
		);
		if ( 1 !== $redirect_admin ) {
			$remote_attrs['hidden'] = true;
		}
		echo $this->switch_row_html(
			'dm-set-remote-login',
			'dm_remote_login',
			__( '启用跨域名远程登录同步', 'wp-domain-mapping' ),
			1 === $remote_login,
			__( '默认关闭，仅在确需跨站免登时开启；需先启用「重定向管理后台至原始网络域名」。', 'wp-domain-mapping' ),
			$remote_attrs
		); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-set-301', 'permanent_redirect', __( '使用 HTTP 301 永久重定向至主域名', 'wp-domain-mapping' ), 1 === $redirect_301, __( '更利于搜索引擎收录，开启后请注意浏览器本地缓存。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-set-user-settings', 'dm_user_settings', __( '允许子站管理员自助绑定域名', 'wp-domain-mapping' ), 1 === $user_settings, __( '开启后子站管理员可在「工具 → 域名映射」管理本站点独立域名。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-set-no-primary', 'dm_no_primary_domain', __( '禁止自动跳转至主域', 'wp-domain-mapping' ), 1 === $no_primary, __( '允许同一子站绑定多个域名并行访问，不强制跳回主域。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-set-toolbar-id', 'dm_show_toolbar_site_id', __( '在后台顶部工具栏显示站点 ID', 'wp-domain-mapping' ), 1 === $toolbar_site_id, __( '默认关闭，仅在后台管理界面对管理员可见。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
		Wenpai_Admin_UI::card_foot( array(
			'start'   => true,
			'meta'    => __( '所有配置即时同步至当前多站点网络', 'wp-domain-mapping' ),
			'actions' => array(
				array( 'type' => 'submit', 'variant' => 'primary', 'label' => __( '保存配置', 'wp-domain-mapping' ) ),
			),
		) );
		echo '</form>';
		Wenpai_Admin_UI::card_close();

		$this->render_wpcy_whitelabel_card( $hide_wl );

		echo '</div>';
	}

	/** Renders White-Label & Diagnostics linkage card with live wp-china-yes local detection & one-click activate. */
	private function render_wpcy_whitelabel_card( bool $hide_wl ): void {
		$catalog        = method_exists( 'Wenpai_Admin_UI', 'affiliated_plugins_catalog' ) ? Wenpai_Admin_UI::affiliated_plugins_catalog() : array();
		$wpcy           = isset( $catalog['wp-china-yes'] ) && is_array( $catalog['wp-china-yes'] ) ? $catalog['wp-china-yes'] : array();
		$wpcy_file      = ! empty( $wpcy['installed_file'] ) ? (string) $wpcy['installed_file'] : 'wp-china-yes/wp-china-yes.php';
		$wpcy_active    = ! empty( $wpcy['active'] ) || defined( 'WPCY_VERSION' ) || defined( 'CHINA_YES_VERSION' ) || function_exists( 'wp_china_yes_init' );
		$wpcy_installed = $wpcy_active || ! empty( $wpcy['installed'] ) || ( defined( 'WP_PLUGIN_DIR' ) && file_exists( WP_PLUGIN_DIR . '/' . $wpcy_file ) );
		$wpcy_icon      = ! empty( $wpcy['icon'] ) ? (string) $wpcy['icon'] : 'wpcy';

		if ( $hide_wl && ! $wpcy_active && ! $wpcy_installed ) {
			return;
		}

		Wenpai_Admin_UI::card_open( array( 'title' => __( '白标与站点诊断联动', 'wp-domain-mapping' ), 'tile' => false ) );
		if ( $wpcy_active ) {
			$right_html = Wenpai_Admin_UI::pill_html( array( 'text' => __( '已启用', 'wp-domain-mapping' ), 'state' => 'ok' ) );
			$set_url    = ! empty( $wpcy['settings_url'] ) ? (string) $wpcy['settings_url'] : '';
			if ( '' !== $set_url ) {
				$right_html .= Wenpai_Admin_UI::button_html( array( 'label' => __( '打开设置', 'wp-domain-mapping' ), 'variant' => 'secondary', 'size' => 'sm', 'href' => $set_url ) );
			}
			Wenpai_Admin_UI::row( array(
				'icon'       => $wpcy_icon,
				'title'      => __( '文派叶子', 'wp-domain-mapping' ),
				'desc'       => __( '已接管全网插件白标品牌展示，并同步汇总域名映射诊断条目。', 'wp-domain-mapping' ),
				'right_html' => $right_html,
			) );
		} elseif ( $wpcy_installed ) {
			$is_net      = function_exists( 'is_network_admin' ) && is_network_admin();
			$plugins_url = ( $is_net && function_exists( 'network_admin_url' ) )
				? network_admin_url( 'plugins.php' )
				: ( function_exists( 'admin_url' ) ? admin_url( 'plugins.php' ) : '' );
			$act_url     = ( '' !== $plugins_url && function_exists( 'wp_nonce_url' ) && function_exists( 'add_query_arg' ) )
				? wp_nonce_url( add_query_arg( array( 'action' => 'activate', 'plugin' => $wpcy_file ), $plugins_url ), 'activate-plugin_' . $wpcy_file )
				: $plugins_url;
			$right_html  = Wenpai_Admin_UI::pill_html( array( 'text' => __( '已安装', 'wp-domain-mapping' ), 'state' => 'warn' ) );
			if ( '' !== $act_url ) {
				$right_html .= Wenpai_Admin_UI::button_html( array( 'label' => __( '立即启用', 'wp-domain-mapping' ), 'variant' => 'secondary', 'size' => 'sm', 'href' => $act_url ) );
			}
			Wenpai_Admin_UI::row( array(
				'icon'       => $wpcy_icon,
				'title'      => __( '文派叶子', 'wp-domain-mapping' ),
				'desc'       => __( '启用后自动接管全网插件白标品牌展示与站点健康诊断汇总。', 'wp-domain-mapping' ),
				'right_html' => $right_html,
			) );
		} elseif ( method_exists( 'Wenpai_Admin_UI', 'unlock_gate' ) ) {
			Wenpai_Admin_UI::unlock_gate( array(
				'requires_plugin' => 'wp-china-yes',
				'feature_title'   => __( '全网白标品牌定制与统一站点诊断汇总', 'wp-domain-mapping' ),
				'feature_desc'    => __( '启用文派叶子后，自动接管全网插件白标品牌展示与站点健康诊断汇总。', 'wp-domain-mapping' ),
				'whitelabel'      => $hide_wl,
			) );
		}
		Wenpai_Admin_UI::card_close();
	}

	/** Sub-view 5b: Installation environment self-check, table init & ecosystem plugins. */
	private function render_settings_env_section( bool $hide_wl ): void {
		$post_url      = $this->page_url( array( 'tab' => 'settings', 'section' => 'env' ) );
		$nonce         = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';
		$sunrise       = WP_Domain_Mapping_Checker::check_sunrise_status();
		$cookie_status = function_exists( 'dm_check_cookie_domain_status' ) ? dm_check_cookie_domain_status() : array( 'is_optimal' => false, 'message' => __( '未能检测 COOKIE_DOMAIN 状态', 'wp-domain-mapping' ) );
		$is_ms         = function_exists( 'is_multisite' ) && is_multisite();
		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$init_btn_html = '<form method="post" action="' . esc_url( $post_url ) . '">' . $nonce
			. '<input type="hidden" name="wpdm_console_action" value="init_tables">'
			. '<button type="submit" class="btn btn-secondary">' . esc_html__( '修复数据表', 'wp-domain-mapping' ) . '</button></form>';

		$sunrise_const_val = defined( 'SUNRISE' )
			? sprintf( __( '已定义（当前值：%s）', 'wp-domain-mapping' ), (string) constant( 'SUNRISE' ) )
			: __( "未定义，请在 wp-config.php 加入 define( 'SUNRISE', 'on' );", 'wp-domain-mapping' );

		$sunrise_dropin_val = ! empty( $sunrise['dropin_exists'] )
			? __( '已就绪（wp-content/sunrise.php 已存在）', 'wp-domain-mapping' )
			: __( '未找到，请将插件目录中的 sunrise.php 复制到 wp-content/sunrise.php', 'wp-domain-mapping' );

		$sunrise_loaded_val = ! empty( $sunrise['loaded'] )
			? __( '已成功加载（SUNRISE_LOADED）', 'wp-domain-mapping' )
			: ( ! empty( $sunrise['constant_defined'] )
				? __( '未加载，请确认 SUNRISE 定义在 require_once wp-settings.php 之前', 'wp-domain-mapping' )
				: __( '未加载，尚未启用 SUNRISE 常量', 'wp-domain-mapping' ) );

		echo '<div class="wenpai-stack wenpai-measure-wide">';
		Wenpai_Admin_UI::card_open( array(
			'title'             => __( '安装环境自检', 'wp-domain-mapping' ),
			'tile'              => false,
			'head_control_html' => $init_btn_html,
		) );
		Wenpai_Admin_UI::status_list( array(
			'compact' => true,
			'items'   => array(
				array(
					'label' => __( 'WordPress 多站点', 'wp-domain-mapping' ),
					'value' => $is_ms ? __( '已启用', 'wp-domain-mapping' ) : __( '未启用（本插件仅用于多站点网络）', 'wp-domain-mapping' ),
					'tone'  => $is_ms ? 'ok' : 'bad',
				),
				array(
					'label' => __( 'sunrise.php 文件', 'wp-domain-mapping' ),
					'value' => $sunrise_dropin_val,
					'tone'  => ! empty( $sunrise['dropin_exists'] ) ? 'ok' : 'warn',
				),
				array(
					'label' => __( 'wp-config.php SUNRISE 常量', 'wp-domain-mapping' ),
					'value' => $sunrise_const_val,
					'tone'  => ! empty( $sunrise['constant_defined'] ) ? 'ok' : 'warn',
				),
				array(
					'label' => __( 'sunrise.php 加载状态', 'wp-domain-mapping' ),
					'value' => $sunrise_loaded_val,
					'tone'  => ! empty( $sunrise['loaded'] ) ? 'ok' : 'warn',
				),
				array(
					'label' => 'COOKIE_DOMAIN',
					'value' => (string) ( $cookie_status['message'] ?? '' ),
					'tone'  => ! empty( $cookie_status['is_optimal'] ) ? 'ok' : 'warn',
				),
				array(
					'label' => __( '定时巡检机制', 'wp-domain-mapping' ),
					'value' => $cron_disabled ? __( '由系统外部定时任务接管', 'wp-domain-mapping' ) : __( '使用站点内置定时任务', 'wp-domain-mapping' ),
					'tone'  => 'ok',
				),
				array(
					'label' => __( '域名映射表（domain_mapping）', 'wp-domain-mapping' ),
					'value' => dm_table_exists( 'domains' ) ? __( '已创建', 'wp-domain-mapping' ) : __( '未创建', 'wp-domain-mapping' ),
					'tone'  => dm_table_exists( 'domains' ) ? 'ok' : 'bad',
				),
				array(
					'label' => __( '登录令牌表（domain_mapping_logins）', 'wp-domain-mapping' ),
					'value' => dm_table_exists( 'logins' ) ? __( '已创建', 'wp-domain-mapping' ) : __( '未创建', 'wp-domain-mapping' ),
					'tone'  => dm_table_exists( 'logins' ) ? 'ok' : 'warn',
				),
				array(
					'label' => __( '操作日志表（domain_mapping_logs）', 'wp-domain-mapping' ),
					'value' => dm_table_exists( 'logs' ) ? __( '已创建', 'wp-domain-mapping' ) : __( '未创建', 'wp-domain-mapping' ),
					'tone'  => dm_table_exists( 'logs' ) ? 'ok' : 'warn',
				),
			),
		) );
		Wenpai_Admin_UI::card_close();

		if ( method_exists( 'Wenpai_Admin_UI', 'affiliated_plugins' ) ) {
			Wenpai_Admin_UI::affiliated_plugins( array(
				'current_slug'    => 'wp-domain-mapping',
				'title'           => __( '域名生态协同插件', 'wp-domain-mapping' ),
				'only'            => array( 'wpicp', 'wp-china-yes', 'wpbee' ),
				'synergies'       => array(
					'wpicp'        => __( '独立域名与双域路由分站备案公示隔离，按子站域名独立展示 ICP 与公安网安备信息。', 'wp-domain-mapping' ),
					'wp-china-yes' => __( '全网白标品牌接管、统一站点诊断汇总与国内网络加速服务。', 'wp-domain-mapping' ),
					'wpbee'        => __( '对接 5 项域名远程运维能力，支持跨站域名绑定、健康巡检与批量改写自动化。', 'wp-domain-mapping' ),
				),
				'show_learn_more' => true,
				'whitelabel'      => $hide_wl,
			) );
		}

		if ( method_exists( 'Wenpai_Admin_UI', 'partner_plugins_html' ) ) {
			$partner_html = Wenpai_Admin_UI::partner_plugins_html( array(
				'current_slug'    => 'wp-domain-mapping',
				'title'           => __( '告警发信生态伙伴', 'wp-domain-mapping' ),
				'sub'             => __( '按需接入事务邮件服务，保障证书临期与域名异常告警稳定送达。', 'wp-domain-mapping' ),
				'only'            => array( 'feimail-smtp' ),
				'synergies'       => array(
					'feimail-smtp' => __( '为 SSL 证书到期预警与域名可达性异常告警提供高送达率 SMTP 发信通道。', 'wp-domain-mapping' ),
				),
				'show_learn_more' => true,
				'whitelabel'      => $hide_wl,
			) );
			if ( '' !== $partner_html ) {
				echo $partner_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Returned by Wenpai_Admin_UI::partner_plugins_html().
			}
		}

		echo '</div>';
	}

	/** Tab 6: Help & diagnostics (`Wenpai_Admin_UI::help_page()`). */
	private function render_help_tab( bool $hide_wl ): void {
		$this->page_head( __( '帮助与诊断', 'wp-domain-mapping' ) );
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		$sunrise    = WP_Domain_Mapping_Checker::check_sunrise_status();
		$ver        = defined( 'WP_DOMAIN_MAPPING_VERSION' ) ? (string) WP_DOMAIN_MAPPING_VERSION : '3.0.0';
		$diag_items = array(
			array( 'label' => __( '插件版本', 'wp-domain-mapping' ), 'value' => $ver ),
			array( 'label' => 'sunrise.php', 'value' => ! empty( $sunrise['ready'] ) ? __( '已就绪', 'wp-domain-mapping' ) : __( '待配置', 'wp-domain-mapping' ) ),
			array( 'label' => __( '域名映射表', 'wp-domain-mapping' ), 'value' => dm_table_exists( 'domains' ) ? __( '正常', 'wp-domain-mapping' ) : __( '未创建', 'wp-domain-mapping' ) ),
			array( 'label' => __( '自动健康巡检', 'wp-domain-mapping' ), 'value' => get_site_option( 'dm_health_check_enabled', true ) ? __( '已开启', 'wp-domain-mapping' ) : __( '已关闭', 'wp-domain-mapping' ) ),
			array( 'label' => __( '远程登录同步', 'wp-domain-mapping' ), 'value' => ( 1 === (int) get_site_option( 'dm_remote_login', 0 ) ) ? __( '已启用', 'wp-domain-mapping' ) : __( '已关闭（推荐）', 'wp-domain-mapping' ) ),
		);
		$copy_lines = array( 'WP Domain Mapping ' . $ver );
		foreach ( $diag_items as $di ) {
			$copy_lines[] = $di['label'] . ': ' . $di['value'];
		}

		echo '<div class="wenpai-measure-wide">';
		Wenpai_Admin_UI::help_page( array(
			'slug'        => 'wp-domain-mapping',
			'whitelabel'  => $hide_wl,
			'quick_links' => array(
				array( 'title' => __( '域名绑定使用文档 ↗', 'wp-domain-mapping' ), 'desc' => __( '查阅 sunrise.php 部署、DNS 解析、双域路由与批量改写指引', 'wp-domain-mapping' ), 'href' => 'https://wpcy.com/document', 'target' => '_blank', 'official' => true ),
				array( 'title' => __( '社区交流与支持 ↗', 'wp-domain-mapping' ), 'desc' => __( '遇到解析、证书或兼容问题时获取协助', 'wp-domain-mapping' ), 'href' => 'https://meta.cyberforums.com/c/wenpai-org/2', 'target' => '_blank', 'official' => true ),
			),
			'groups'      => array(
				array(
					'title' => __( '常见问题', 'wp-domain-mapping' ),
					'items' => array(
						array( 'title' => __( '为什么未配置 sunrise.php 仍能打开设置页？', 'wp-domain-mapping' ), 'body' => __( "未启用 sunrise.php 时仍可打开后台查看环境自检并预先配置参数；将插件目录中的 sunrise.php 复制到 wp-content/ 并在 wp-config.php 加入 define( 'SUNRISE', 'on' ); 后，域名映射即刻生效。", 'wp-domain-mapping' ) ),
						array( 'title' => __( '什么是前后台双域路由？', 'wp-domain-mapping' ), 'body' => __( '可将公开访问域名与后台管理域名分离，阻止公开域名直接暴露 wp-login.php，统一走受信任 HTTPS 管理域，并可与文派备案配合实现分站独立备案公示隔离。', 'wp-domain-mapping' ) ),
						array( 'title' => __( '如何使用 CSV 批量导入与健康巡检？', 'wp-domain-mapping' ), 'body' => __( '在「改写与导入导出 → CSV 导入导出」可导出全网映射或上传标准三列（blog_id, domain, active）CSV；在「DNS 与健康 → 域名健康检查」可一键批量检测并配置定时巡检与邮件告警。', 'wp-domain-mapping' ) ),
					),
				),
			),
			'diagnostics' => array(
				'title'     => __( '运行诊断摘要', 'wp-domain-mapping' ),
				'items'     => $diag_items,
				'copy_text' => implode( "\n", $copy_lines ),
			),
		) );
		echo '</div>';
	}
}
