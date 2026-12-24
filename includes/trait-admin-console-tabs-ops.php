<?php
/**
 * Operations console tabs (`health`, `settings`, `help`) for WP Domain Mapping 4.0 Shell.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Console_Tabs_Ops_Trait {

	private function render_health_tab(): void {
		global $wpdb;
		$this->page_head( __( '域名 DNS 与 HTTPS 健康检查', 'wp-domain-mapping' ), __( '查看各独立域名的解析可达性与 SSL 证书状态，并支持一键触发批量检测。', 'wp-domain-mapping' ) );
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}

		$domains   = array();
		$healthy   = 0;
		$unhealthy = 0;
		$unchecked = 0;
		if ( dm_table_exists( 'domains' ) ) {
			$tables  = dm_get_table_names();
			$domains = (array) $wpdb->get_results( "SELECT blog_id, domain, active FROM {$tables['domains']} ORDER BY blog_id ASC, active DESC, domain ASC LIMIT 100" );
		}

		$rows = array();
		foreach ( $domains as $item ) {
			$dom = (string) $item->domain;
			$res = dm_get_health_result( $dom );
			if ( ! is_array( $res ) ) {
				++$unchecked;
				$st_pill = Wenpai_Admin_UI::pill_html( array( 'text' => __( '未检测', 'wp-domain-mapping' ), 'state' => '' ) );
				$ssl_txt = '-';
				$checked = '-';
			} else {
				$ok = dm_is_domain_healthy( $dom );
				$ok ? ++$healthy : ++$unhealthy;
				$st_pill = Wenpai_Admin_UI::pill_html( array( 'text' => $ok ? __( '健康', 'wp-domain-mapping' ) : __( '异常', 'wp-domain-mapping' ), 'state' => $ok ? 'ok' : 'bad' ) );
				$ssl_txt = ! empty( $res['ssl_valid'] ) ? __( '有效', 'wp-domain-mapping' ) : __( '未就绪', 'wp-domain-mapping' );
				$checked = (string) ( $res['last_check'] ?? '-' );
			}
			$rows[] = array(
				'blog_id' => '#' . (int) $item->blog_id,
				'domain'  => $dom,
				'status'  => array( 'html' => $st_pill ),
				'ssl'     => $ssl_txt,
				'checked' => $checked,
			);
		}

		$post_url = $this->page_url( array( 'tab' => 'health' ) );
		$nonce    = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';

		echo '<div class="wenpai-stack">';
		Wenpai_Admin_UI::statbar( array(
			'items' => array(
				array( 'label' => __( '已检测域名', 'wp-domain-mapping' ), 'value' => (string) ( $healthy + $unhealthy ), 'desc' => sprintf( __( '总计 %d 条记录', 'wp-domain-mapping' ), count( $domains ) ) ),
				array( 'label' => __( '运行健康', 'wp-domain-mapping' ), 'value' => (string) $healthy ),
				array( 'label' => __( '待排查异常', 'wp-domain-mapping' ), 'value' => (string) $unhealthy ),
				array( 'label' => __( '尚未检测', 'wp-domain-mapping' ), 'value' => (string) $unchecked ),
			),
		) );

		Wenpai_Admin_UI::card_open( array(
			'title'             => __( '域名健康明细', 'wp-domain-mapping' ),
			'tile'              => false,
			'head_control_html' => '<form method="post" action="' . esc_url( $post_url ) . '">' . $nonce
				. '<input type="hidden" name="wpdm_console_action" value="run_health_check">'
				. '<button type="submit" class="btn btn-primary">' . esc_html__( '立即批量检测', 'wp-domain-mapping' ) . '</button></form>',
		) );
		Wenpai_Admin_UI::table( array(
			'columns' => array( 'blog_id' => array( 'label' => __( '站点', 'wp-domain-mapping' ), 'num' => true ), 'domain' => __( '域名', 'wp-domain-mapping' ), 'status' => __( '可达状态', 'wp-domain-mapping' ), 'ssl' => __( 'HTTPS 证书', 'wp-domain-mapping' ), 'checked' => __( '最近检测时间', 'wp-domain-mapping' ) ),
			'rows'    => $rows,
			'empty'   => array( 'title' => __( '暂无待检测域名', 'wp-domain-mapping' ), 'text' => __( '在「域名列表」添加独立域名映射后，即可在此执行 DNS 与 HTTPS 健康检测。', 'wp-domain-mapping' ) ),
		) );
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}

	private function render_settings_tab( bool $hide_wl ): void {
		$this->page_head( __( '基础设置与环境诊断', 'wp-domain-mapping' ), __( '配置服务器解析指向、重定向行为、子站自管权限与安全选项。', 'wp-domain-mapping' ) );
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		$this->render_sunrise_banner_if_needed();

		$ip_addr         = (string) get_site_option( 'dm_ipaddress', '' );
		$cname           = (string) get_site_option( 'dm_cname', '' );
		$redirect_301    = (int) get_site_option( 'dm_301_redirect', 0 );
		$redirect_admin  = (int) get_site_option( 'dm_redirect_admin', 1 );
		$user_settings   = (int) get_site_option( 'dm_user_settings', 1 );
		$no_primary      = (int) get_site_option( 'dm_no_primary_domain', 0 );
		$remote_login    = (int) get_site_option( 'dm_remote_login', 0 );
		$toolbar_site_id = (int) get_site_option( 'dm_show_toolbar_site_id', 0 );
		$post_url        = $this->page_url( array( 'tab' => 'settings' ) );
		$nonce           = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';

		echo '<div class="wenpai-stack">';
		Wenpai_Admin_UI::card_open( array( 'title' => __( '域名解析与访问策略', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="save_settings">';
		echo '<div class="wenpai-stack">';
		echo '<div class="wenpai-grid-2 dm-form-grid">';
		echo '<label class="dm-field"><span>' . esc_html__( '服务器 IP 地址（多个以逗号分隔）', 'wp-domain-mapping' ) . '</span><input type="text" name="ipaddress" value="' . esc_attr( $ip_addr ) . '" placeholder="203.0.113.10"></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '服务器 CNAME 指向主机', 'wp-domain-mapping' ) . '</span><input type="text" name="cname" value="' . esc_attr( $cname ) . '" placeholder="cname.example.com"></label>';
		echo '</div>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="permanent_redirect" value="1"' . checked( 1 === $redirect_301, true, false ) . '><span>' . esc_html__( '使用 HTTP 301 永久重定向至主域名', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="always_redirect_admin" value="1"' . checked( 1 === $redirect_admin, true, false ) . '><span>' . esc_html__( '访问子站后台时重定向回原始网络域名', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="dm_user_settings" value="1"' . checked( 1 === $user_settings, true, false ) . '><span>' . esc_html__( '允许子站管理员在「工具 → 域名映射」自助绑定域名', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="dm_no_primary_domain" value="1"' . checked( 1 === $no_primary, true, false ) . '><span>' . esc_html__( '禁止自动跳转至主域（允许同站多域名并行访问）', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="dm_remote_login" value="1"' . checked( 1 === $remote_login, true, false ) . '><span>' . esc_html__( '启用跨域名远程登录同步（默认关闭，仅在确需跨站免登时开启）', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="dm_show_toolbar_site_id" value="1"' . checked( 1 === $toolbar_site_id, true, false ) . '><span>' . esc_html__( '在后台顶部工具栏显示当前站点 ID（默认关闭）', 'wp-domain-mapping' ) . '</span></label>';
		echo '<div class="wenpai-row"><button type="submit" class="btn btn-primary">' . esc_html__( '保存设置', 'wp-domain-mapping' ) . '</button></div>';
		echo '</div></form>';
		Wenpai_Admin_UI::card_close();

		// S2 WenPai Leaf unlock gate via Wenpai_Admin_UI::unlock_gate (zero Emoji).
		if ( method_exists( 'Wenpai_Admin_UI', 'unlock_gate' ) ) {
			Wenpai_Admin_UI::unlock_gate( array(
				'requires_plugin' => 'wp-china-yes',
				'feature'         => __( '全网白标品牌定制与统一站点诊断汇总', 'wp-domain-mapping' ),
				'desc'            => __( '启用文派叶子（WPCY.COM）后，自动接管全网插件白标品牌展示与站点健康诊断汇总。', 'wp-domain-mapping' ),
				'whitelabel'      => $hide_wl,
			) );
		}

		$sunrise = WP_Domain_Mapping_Checker::check_sunrise_status();
		Wenpai_Admin_UI::card_open( array( 'title' => __( '环境与数据表诊断', 'wp-domain-mapping' ), 'tile' => false ) );
		Wenpai_Admin_UI::status_list( array(
			'compact' => true,
			'items'   => array(
				array( 'label' => 'sunrise.php', 'value' => ! empty( $sunrise['ready'] ) ? __( '已就绪', 'wp-domain-mapping' ) : __( '待配置', 'wp-domain-mapping' ), 'tone' => ! empty( $sunrise['ready'] ) ? 'ok' : 'warn' ),
				array( 'label' => __( '域名映射表', 'wp-domain-mapping' ), 'value' => dm_table_exists( 'domains' ) ? __( '已创建', 'wp-domain-mapping' ) : __( '缺失', 'wp-domain-mapping' ), 'tone' => dm_table_exists( 'domains' ) ? 'ok' : 'bad' ),
				array( 'label' => __( '登录令牌表', 'wp-domain-mapping' ), 'value' => dm_table_exists( 'logins' ) ? __( '已创建', 'wp-domain-mapping' ) : __( '缺失', 'wp-domain-mapping' ), 'tone' => dm_table_exists( 'logins' ) ? 'ok' : 'warn' ),
				array( 'label' => __( '操作日志表', 'wp-domain-mapping' ), 'value' => dm_table_exists( 'logs' ) ? __( '已创建', 'wp-domain-mapping' ) : __( '缺失', 'wp-domain-mapping' ), 'tone' => dm_table_exists( 'logs' ) ? 'ok' : 'warn' ),
				array( 'label' => 'COOKIE_DOMAIN', 'value' => ( function_exists( 'dm_is_cookie_domain_safe' ) && dm_is_cookie_domain_safe() ) ? __( '兼容多域名登录', 'wp-domain-mapping' ) : __( '建议在 wp-config.php 移除或留空', 'wp-domain-mapping' ), 'tone' => ( function_exists( 'dm_is_cookie_domain_safe' ) && dm_is_cookie_domain_safe() ) ? 'ok' : 'warn' ),
			),
		) );
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}

	private function render_help_tab( bool $hide_wl ): void {
		$this->page_head( __( '帮助与诊断', 'wp-domain-mapping' ) );
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		$sunrise = WP_Domain_Mapping_Checker::check_sunrise_status();
		$ver     = defined( 'WP_DOMAIN_MAPPING_VERSION' ) ? (string) WP_DOMAIN_MAPPING_VERSION : '3.0.0';

		Wenpai_Admin_UI::help_page( array(
			'slug'        => 'wp-domain-mapping',
			'whitelabel'  => $hide_wl,
			'quick_links' => array(
				array( 'title' => __( '域名绑定使用文档', 'wp-domain-mapping' ), 'desc' => __( '查阅 sunrise.php 部署、双域路由与批量改写指引', 'wp-domain-mapping' ), 'href' => 'https://wpcy.com/document', 'official' => true ),
				array( 'title' => __( '社区交流与支持', 'wp-domain-mapping' ), 'desc' => __( '遇到解析、证书或兼容问题时获取协助', 'wp-domain-mapping' ), 'href' => 'https://meta.cyberforums.com/c/wenpai-org/2', 'official' => true ),
			),
			'groups'      => array(
				array(
					'title' => __( '常见问题', 'wp-domain-mapping' ),
					'items' => array(
						array( 'title' => __( '为什么未配置 sunrise.php 仍能打开设置页？', 'wp-domain-mapping' ), 'body' => __( '新版控制台改为非阻断式内联安装提示，方便先检查环境参数与完成配置，复制 sunrise.php 并在 wp-config.php 启用 SUNRISE 后映射即刻生效。', 'wp-domain-mapping' ) ),
						array( 'title' => __( '什么是前后台双域路由？', 'wp-domain-mapping' ), 'body' => __( '可将公开访问域名与后台管理域名分离，阻止公开域名直接暴露 wp-login.php，并统一走受信任 HTTPS 管理域。', 'wp-domain-mapping' ) ),
					),
				),
			),
			'diagnostics' => array(
				'title' => __( '运行诊断摘要', 'wp-domain-mapping' ),
				'items' => array(
					array( 'label' => __( '插件版本', 'wp-domain-mapping' ), 'value' => $ver ),
					array( 'label' => 'sunrise.php', 'value' => ! empty( $sunrise['ready'] ) ? __( '已就绪', 'wp-domain-mapping' ) : __( '待配置', 'wp-domain-mapping' ) ),
					array( 'label' => __( '域名映射表', 'wp-domain-mapping' ), 'value' => dm_table_exists( 'domains' ) ? __( '正常', 'wp-domain-mapping' ) : __( '未创建', 'wp-domain-mapping' ) ),
					array( 'label' => __( '远程登录同步', 'wp-domain-mapping' ), 'value' => ( 1 === (int) get_site_option( 'dm_remote_login', 0 ) ) ? __( '已启用', 'wp-domain-mapping' ) : __( '已关闭（推荐）', 'wp-domain-mapping' ) ),
				),
			),
		) );
	}
}
