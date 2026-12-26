<?php
/**
 * Cross-Domain SSO card and POST save handler for WP Domain Mapping 4.0 Shell (`dual-host` tab).
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Console_SSO_Card_Trait {

	/** Renders the native 4.0「跨站单点登录」card inside the dual-host tab. */
	protected function render_cross_domain_sso_card( string $post_url, string $nonce ): void {
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) || ! class_exists( 'WPDM_V3_Cross_Domain_SSO', false ) ) {
			return;
		}

		$sso         = WPDM_V3_Cross_Domain_SSO::get_settings();
		$sso_enabled = ! empty( $sso['enabled'] );
		$show_btn    = ! empty( $sso['show_login_button'] );
		$allowed_csv = implode( ', ', (array) $sso['allowed_blog_ids'] );

		Wenpai_Admin_UI::card_open( array(
			'title' => __( '跨站单点登录', 'wp-domain-mapping' ),
			'tile'  => false,
		) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="save_sso_settings">';
		echo '<div class="dm-switch-list">';

		echo $this->switch_row_html(
			'dm-sso-enabled',
			'sso_enabled',
			__( '启用跨站单点登录', 'wp-domain-mapping' ),
			$sso_enabled,
			__( '开启后，主站与独立域名子站通过一次性签名令牌安全交换登录态，无需在多域名重复输入密码。', 'wp-domain-mapping' )
		); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<div class="dm-when-group" data-wenpai-when="#dm-sso-enabled" data-wenpai-depends-on="sso_enabled" data-wenpai-depends-value="1"' . ( $sso_enabled ? '' : ' hidden inert' ) . '>';

		$ttl_input = '<input type="number" id="dm-sso-ttl" name="sso_token_ttl" class="dm-row-input" min="60" max="300" value="' . esc_attr( (string) (int) $sso['token_ttl'] ) . '">';
		echo $this->control_row_html(
			'dm-sso-ttl',
			__( '令牌有效期', 'wp-domain-mapping' ),
			$ttl_input,
			__( '单次跨站令牌的有效秒数，范围 60 至 300 秒，过期或消费一次后自动失效。', 'wp-domain-mapping' )
		); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo $this->switch_row_html(
			'dm-sso-sync-logout',
			'sso_sync_logout',
			__( '跨站同步退出', 'wp-domain-mapping' ),
			! empty( $sso['sync_logout'] ),
			__( '退出任一站点时同步吊销该账号全部会话令牌，使所有独立域名同步退出登录。', 'wp-domain-mapping' )
		); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo $this->switch_row_html(
			'dm-sso-login-btn',
			'sso_show_login_button',
			__( '子站登录页显示快捷入口', 'wp-domain-mapping' ),
			$show_btn,
			__( '在独立域名子站登录表单底部展示主站账号登录按钮，点击后自动经主站验证并返回。', 'wp-domain-mapping' )
		); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<div class="dm-when-group" data-wenpai-when="#dm-sso-login-btn" data-wenpai-depends-on="sso_show_login_button" data-wenpai-depends-value="1"' . ( $show_btn ? '' : ' hidden inert' ) . '>';
		echo $this->input_row_html(
			'dm-sso-btn-label',
			'sso_button_label',
			__( '登录按钮文案', 'wp-domain-mapping' ),
			(string) $sso['button_label'],
			__( '主站账号登录', 'wp-domain-mapping' )
		); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';

		echo $this->input_row_html(
			'dm-sso-allowed-blogs',
			'sso_allowed_blog_ids',
			__( '允许同步的站点编号', 'wp-domain-mapping' ),
			$allowed_csv,
			__( '留空表示全部启用站点，如 2, 3', 'wp-domain-mapping' ),
			__( '填写允许参与跨站单点登录的子站编号，多个编号用英文逗号分隔；留空默认开放给全网正常站点。', 'wp-domain-mapping' )
		); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo $this->input_row_html(
			'dm-sso-cookie-domain',
			'sso_shared_cookie_domain',
			__( '共享根域名', 'wp-domain-mapping' ),
			(string) $sso['shared_cookie_domain'],
			'wenpai.org',
			__( '可选。全部子站同属一个主域后缀时填写根域名以共享登录态；独立外部域名请留空。', 'wp-domain-mapping' )
		); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$rate_input = '<input type="number" id="dm-sso-rate-limit" name="sso_rate_limit_per_min" class="dm-row-input" min="10" max="120" value="' . esc_attr( (string) (int) $sso['rate_limit_per_min'] ) . '">';
		echo $this->control_row_html(
			'dm-sso-rate-limit',
			__( '每分钟请求上限', 'wp-domain-mapping' ),
			$rate_input,
			__( '单个客户端地址每分钟允许发起单点登录签发或交换的最大次数，范围 10 至 120 次。', 'wp-domain-mapping' )
		); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '</div></div>';
		Wenpai_Admin_UI::card_foot( array(
			'start'   => true,
			'meta'    => __( '所有令牌仅限单次消费，并严格校验目标站点受信任域名', 'wp-domain-mapping' ),
			'actions' => array(
				array( 'type' => 'submit', 'variant' => 'secondary', 'label' => __( '保存登录配置', 'wp-domain-mapping' ) ),
			),
		) );
		echo '</form>';
		Wenpai_Admin_UI::card_close();
	}

	/** Handles authenticated Network Admin POST for saving dm_sso_settings. */
	protected function handle_save_sso_settings_post(): void {
		if ( ! class_exists( 'WPDM_V3_Cross_Domain_SSO', false ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post().
		$res = WPDM_V3_Cross_Domain_SSO::update_settings( array(
			'enabled'              => ! empty( $_POST['sso_enabled'] ),
			'token_ttl'            => isset( $_POST['sso_token_ttl'] ) ? (int) $_POST['sso_token_ttl'] : 120,
			'sync_logout'          => ! empty( $_POST['sso_sync_logout'] ),
			'show_login_button'    => ! empty( $_POST['sso_show_login_button'] ),
			'button_label'         => sanitize_text_field( (string) wp_unslash( $_POST['sso_button_label'] ?? '' ) ),
			'allowed_blog_ids'     => sanitize_text_field( (string) wp_unslash( $_POST['sso_allowed_blog_ids'] ?? '' ) ),
			'shared_cookie_domain' => sanitize_text_field( (string) wp_unslash( $_POST['sso_shared_cookie_domain'] ?? '' ) ),
			'rate_limit_per_min'   => isset( $_POST['sso_rate_limit_per_min'] ) ? (int) $_POST['sso_rate_limit_per_min'] : 30,
		) );
		$this->flash_notice = is_wp_error( $res )
			? array( 'level' => 'bad', 'text' => $this->format_safe_error_notice( $res, __( '保存跨站单点登录配置失败，请检查填写内容后重试。', 'wp-domain-mapping' ) ) )
			: array( 'level' => 'ok', 'text' => __( '跨站单点登录配置已保存。', 'wp-domain-mapping' ) );
	}
}
