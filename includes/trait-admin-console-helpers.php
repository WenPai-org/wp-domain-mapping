<?php
/**
 * Shared admin console helpers (plugin links, cached site names, safe error notices).
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Console_Helpers_Trait {

	/** Registers settings & docs links on plugins.php (single & network admin) via Wenpai_Admin_Shell. */
	public function register_plugin_row_links(): void {
		if ( ! defined( 'WP_DOMAIN_MAPPING_DIR_PATH' ) ) {
			return;
		}
		if ( class_exists( 'Wenpai_Admin_Shell' ) && method_exists( 'Wenpai_Admin_Shell', 'register_plugin_links' ) ) {
			Wenpai_Admin_Shell::register_plugin_links(
				WP_DOMAIN_MAPPING_DIR_PATH . 'wp-domain-mapping.php',
				array(
					'slug'           => 'wp-domain-mapping',
					'settings_url'   => $this->page_url( array( 'tab' => 'overview' ) ),
					'settings_label' => __( '设置', 'wp-domain-mapping' ),
					'docs_url'       => 'https://wpcy.com/document',
					'capability'     => 'manage_network_options',
				)
			);
		}
	}

	/** Invalidates cached blog_id => blogname map when sites change. */
	public static function invalidate_site_names_cache(): void {
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( 'wpdm_site_names_cache_v1' );
		}
	}

	/**
	 * Batch-resolves site display names using a 5-minute network transient to avoid N+1 get_blog_option() on GET.
	 *
	 * @param int[] $blog_ids Blog IDs to resolve.
	 * @return array<int, string>
	 */
	protected function get_cached_site_names( array $blog_ids ): array {
		static $mem = array();
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $blog_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$cached = function_exists( 'get_site_transient' ) ? get_site_transient( 'wpdm_site_names_cache_v1' ) : false;
		$map    = is_array( $cached ) ? $cached : array();
		if ( ! empty( $mem ) ) {
			$map = $map + $mem;
		}
		$dirty    = false;
		$hydrated = 0;
		foreach ( $ids as $bid ) {
			if ( array_key_exists( $bid, $map ) ) {
				continue;
			}
			if ( $hydrated >= 20 ) {
				$map[ $bid ] = '';
				continue;
			}
			$name        = function_exists( 'get_blog_option' ) ? trim( (string) get_blog_option( $bid, 'blogname', '' ) ) : '';
			$map[ $bid ] = $name;
			$mem[ $bid ] = $name;
			$dirty       = true;
			++$hydrated;
		}
		if ( $dirty && function_exists( 'set_site_transient' ) ) {
			set_site_transient( 'wpdm_site_names_cache_v1', $map, 300 );
		}
		return $map;
	}

	/**
	 * Maps WP_Error codes to safe user-facing Chinese notices without exposing raw internal error text.
	 *
	 * @param mixed  $err      WP_Error instance.
	 * @param string $fallback Safe fallback notice.
	 * @return string
	 */
	protected function format_safe_error_notice( $err, string $fallback ): string {
		if ( ! is_wp_error( $err ) ) {
			return $fallback;
		}
		$code = method_exists( $err, 'get_error_code' ) ? (string) $err->get_error_code() : '';
		$map  = array(
			'invalid_host'                  => __( '主机名格式无效，请填写合法域名（不含协议与端口）。', 'wp-domain-mapping' ),
			'invalid_admin_host'            => __( '后台主机格式无效，请填写 original、有效域名或 {blog_id} 模板。', 'wp-domain-mapping' ),
			'dm_invalid_network_admin_host' => __( '默认后台主机模板无效，请填写 original、有效域名或 {blog_id} / {subdomain} 模板。', 'wp-domain-mapping' ),
			'dm_invalid_admin_host'         => __( '单站独立后台主机无效，请填写不含协议、端口或 IP 的合法域名。', 'wp-domain-mapping' ),
			'invalid_cookie_domain'         => __( '共享根域名格式无效，请填写不含协议、端口与 IP 的有效域名。', 'wp-domain-mapping' ),
			'dm_sso_invalid_cookie_domain'  => __( '共享根域名格式无效，请填写不含协议、端口与 IP 的有效域名。', 'wp-domain-mapping' ),
			'dm_sso_disabled'               => __( '跨站单点登录尚未启用。', 'wp-domain-mapping' ),
			'dm_sso_rate_limited'           => __( '单点登录请求过于频繁，请稍后重试。', 'wp-domain-mapping' ),
			'invalid_blog_id'               => __( '指定的站点 ID 无效，请确认子站存在后重试。', 'wp-domain-mapping' ),
			'dm_invalid_target_scheme'      => __( '目标协议仅支持保持原协议、HTTPS 或 HTTP。', 'wp-domain-mapping' ),
			'dm_incomplete_suffix'          => __( '替换域名后缀时请同时填写原域名后缀和目标域名后缀。', 'wp-domain-mapping' ),
			'dm_invalid_suffix'             => __( '原域名后缀或目标域名后缀格式无效，请检查后重试。', 'wp-domain-mapping' ),
			'dm_noop_rewrite'               => __( '未指定有效的域名后缀变更或协议变更。', 'wp-domain-mapping' ),
			'wpbee_connect_protected_blog'  => __( '目标站点已开启受保护锁定，无法执行批量 URL 改写。', 'wp-domain-mapping' ),
			'invalid_suffix'                => __( '原域名后缀或目标域名后缀格式无效，请检查后重试。', 'wp-domain-mapping' ),
			'same_suffix'                   => __( '原域名后缀与目标域名后缀相同，无需替换。', 'wp-domain-mapping' ),
			'dm_snapshot_not_found'         => __( '未找到对应的改写快照记录，无法执行回滚。', 'wp-domain-mapping' ),
			'snapshot_not_found'            => __( '未找到对应的改写快照记录，无法执行回滚。', 'wp-domain-mapping' ),
			'rate_limited'                  => __( '操作过于频繁，请稍后重试。', 'wp-domain-mapping' ),
		);
		return $map[ $code ] ?? $fallback;
	}

	/** Handles authenticated POST for adding a mapped domain with main-site, existence, and conflict checks. */
	protected function handle_add_domain_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post().
		$blog_id = absint( $_POST['blog_id'] ?? 0 );
		if ( $blog_id <= 0 && ! empty( $_POST['site_select'] ) ) {
			$blog_id = absint( $_POST['site_select'] );
		}
		$main_id = function_exists( 'get_main_site_id' ) ? (int) get_main_site_id() : 1;
		if ( $blog_id <= 0 ) {
			$this->flash_notice = array( 'level' => 'bad', 'text' => __( '请选择有效站点或输入大于 0 的站点 ID。', 'wp-domain-mapping' ) );
			return;
		}
		if ( $blog_id === $main_id ) {
			$this->flash_notice = array( 'level' => 'bad', 'text' => __( '不能直接为主站点绑定独立映射域名，请选择子站点。', 'wp-domain-mapping' ) );
			return;
		}
		$site_exists = function_exists( 'get_site' ) ? get_site( $blog_id ) : ( function_exists( 'get_blog_details' ) ? get_blog_details( $blog_id ) : null );
		if ( ! is_object( $site_exists ) || ! empty( $site_exists->deleted ) ) {
			$this->flash_notice = array( 'level' => 'bad', 'text' => sprintf( __( '站点 #%d 不存在或已被删除。', 'wp-domain-mapping' ), $blog_id ) );
			return;
		}
		$raw_dom = sanitize_text_field( (string) wp_unslash( $_POST['domain'] ?? '' ) );
		$active  = ! empty( $_POST['active'] ) ? 1 : 0;
		$check   = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_dom );
		if ( empty( $check['valid'] ) ) {
			$err_msg            = ! empty( $check['errors'] ) && is_array( $check['errors'] ) ? implode( ' ', $check['errors'] ) : __( '域名格式无效。', 'wp-domain-mapping' );
			$this->flash_notice = array( 'level' => 'bad', 'text' => $err_msg );
			return;
		}
		$dom      = (string) $check['domain'];
		$conflict = WP_Domain_Mapping_Checker::check_conflict( $dom, $blog_id );
		if ( ! empty( $conflict['has_conflict'] ) ) {
			$this->flash_notice = array( 'level' => 'bad', 'text' => sprintf( __( '域名 %1$s 已被站点 #%2$d 占用。', 'wp-domain-mapping' ), $dom, (int) ( $conflict['owner_blog_id'] ?? 0 ) ) );
			return;
		}
		$ok                 = dm_add_domain( $blog_id, $dom, $active );
		$this->flash_notice = $ok
			? array( 'level' => 'ok', 'text' => sprintf( __( '已为站点 #%1$d 绑定域名 %2$s。', 'wp-domain-mapping' ), $blog_id, $dom ) )
			: array( 'level' => 'bad', 'text' => __( '添加失败，域名可能已存在或数据表未初始化。', 'wp-domain-mapping' ) );
	}

	/** Handles authenticated POST for setting a domain as primary (verifying blog ownership). */
	protected function handle_set_primary_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post().
		$blog_id = absint( $_POST['blog_id'] ?? 0 );
		$dom     = dm_clean_domain( sanitize_text_field( (string) wp_unslash( $_POST['domain'] ?? '' ) ) );
		$info    = '' !== $dom ? dm_get_domain_by_name( $dom ) : null;
		if ( $blog_id <= 0 || ! is_object( $info ) || (int) $info->blog_id !== $blog_id ) {
			$this->flash_notice = array( 'level' => 'bad', 'text' => __( '指定的域名记录不存在或不属于该站点。', 'wp-domain-mapping' ) );
			return;
		}
		$ok                 = dm_update_domain( $dom, $blog_id, 1 );
		$this->flash_notice = $ok
			? array( 'level' => 'ok', 'text' => sprintf( __( '已将 %s 设为主域名。', 'wp-domain-mapping' ), $dom ) )
			: array( 'level' => 'bad', 'text' => __( '设置主域名失败。', 'wp-domain-mapping' ) );
	}

	/** Handles authenticated POST for saving server IP/CNAME and mapping options with strict validation. */
	protected function handle_save_settings_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post().
		$raw_ips = sanitize_text_field( (string) wp_unslash( $_POST['ipaddress'] ?? '' ) );
		foreach ( explode( ',', $raw_ips ) as $ip_item ) {
			$ip = trim( $ip_item );
			if ( '' !== $ip && ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				$this->flash_notice = array( 'level' => 'bad', 'text' => __( '服务器 IP 地址格式无效，请检查后重试。', 'wp-domain-mapping' ) );
				return;
			}
		}
		$raw_cname   = trim( sanitize_text_field( (string) wp_unslash( $_POST['cname'] ?? '' ) ) );
		$clean_cname = '';
		if ( '' !== $raw_cname ) {
			$cname_check = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_cname );
			if ( empty( $cname_check['valid'] ) ) {
				$this->flash_notice = array( 'level' => 'bad', 'text' => __( '服务器 CNAME 域名格式无效，请填写不含协议、端口或 IP 的合法域名。', 'wp-domain-mapping' ) );
				return;
			}
			$clean_cname = (string) $cname_check['domain'];
		}
		update_site_option( 'dm_ipaddress', $raw_ips );
		update_site_option( 'dm_cname', $clean_cname );
		$redirect_admin = ! empty( $_POST['always_redirect_admin'] ) ? 1 : 0;
		update_site_option( 'dm_301_redirect', ! empty( $_POST['permanent_redirect'] ) ? 1 : 0 );
		update_site_option( 'dm_redirect_admin', $redirect_admin );
		update_site_option( 'dm_user_settings', ! empty( $_POST['dm_user_settings'] ) ? 1 : 0 );
		update_site_option( 'dm_no_primary_domain', ! empty( $_POST['dm_no_primary_domain'] ) ? 1 : 0 );
		update_site_option( 'dm_remote_login', ( $redirect_admin && ! empty( $_POST['dm_remote_login'] ) ) ? 1 : 0 );
		update_site_option( 'dm_show_toolbar_site_id', ! empty( $_POST['dm_show_toolbar_site_id'] ) ? 1 : 0 );
		$this->flash_notice = array( 'level' => 'ok', 'text' => __( '服务器配置与域名映射选项已保存。', 'wp-domain-mapping' ) );
	}

	/** Resolves sanitized white-label logo URL from display filter, brand context, or dashboard settings. */
	public static function resolve_whitelabel_logo_url( array $display, array $brand_ctx = array() ): string {
		$candidates = array(
			$display['logo_url'] ?? '',
			$brand_ctx['logo_url'] ?? '',
		);
		$dash = function_exists( 'get_site_option' )
			? get_site_option( 'wpmu_dashboard_settings', array() )
			: ( function_exists( 'get_option' ) ? get_option( 'wpmu_dashboard_settings', array() ) : array() );
		if ( is_array( $dash ) && isset( $dash['whitelabel']['logo_url'] ) ) {
			$candidates[] = $dash['whitelabel']['logo_url'];
		}
		foreach ( $candidates as $raw ) {
			if ( ! is_scalar( $raw ) ) {
				continue;
			}
			$url = trim( (string) $raw );
			if ( '' !== $url && 1 === preg_match( '#^https?://#i', $url ) ) {
				return function_exists( 'esc_url_raw' ) ? (string) esc_url_raw( $url ) : $url;
			}
		}
		return '';
	}

	/**
	 * Resolves top-bar brand mark HTML with strict white-label hygiene.
	 *
	 * Never outputs the WenPai SVG when white-label is active: renders custom `logo_url`
	 * image if configured or a neutral initial monogram derived from the brand name.
	 *
	 * @param array<string, mixed> $display Resolved display identity from resolve_display().
	 * @return string
	 */
	public static function resolve_brand_mark_html( array $display ): string {
		if ( empty( $display['hide_vendor_links'] ) ) {
			return self::brand_mark_svg();
		}
		$logo_url = isset( $display['logo_url'] ) && is_string( $display['logo_url'] ) ? trim( $display['logo_url'] ) : '';
		if ( '' !== $logo_url && 1 === preg_match( '#^https?://#i', $logo_url ) ) {
			return '<img class="dm-wl-logo" data-wenpai-art="1" src="' . esc_url( $logo_url ) . '" alt="" width="24" height="24" decoding="async">';
		}
		$name    = isset( $display['name'] ) && is_string( $display['name'] ) ? trim( $display['name'] ) : '';
		$initial = '' !== $name
			? ( function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 1, 'UTF-8' ) : substr( $name, 0, 1 ) )
			: 'D';
		if ( 1 === strlen( $initial ) ) {
			$initial = strtoupper( $initial );
		}
		return '<span class="dm-wl-monogram" aria-hidden="true">' . esc_html( $initial ) . '</span>';
	}

	/**
	 * Formats cached DNS & HTTPS status HTML for a mapped domain on the subsite self-service page.
	 *
	 * @param array<string, mixed>|null $health Cached result from dm_get_health_result().
	 * @param string                    $host   Mapped domain name.
	 * @return string
	 */
	public static function format_user_domain_health_html( $health, string $host ): string {
		$attr = ' data-dm-user-health-cell="' . esc_attr( $host ) . '"';
		if ( ! is_array( $health ) ) {
			return '<div class="dm-user-health-cell"' . $attr . '><span class="dm-status-muted">' . esc_html__( '未检测', 'wp-domain-mapping' ) . '</span></div>';
		}

		$cls       = WP_Domain_Mapping_Admin_Console_Visuals::classify_health_result( $health );
		$dns_ok    = ! empty( $cls['dns_ok'] );
		$ssl_ok    = ! empty( $cls['ssl_ok'] );
		$acc_ok    = ! empty( $cls['acc_ok'] );
		$dns_label = $dns_ok ? __( 'DNS 正常', 'wp-domain-mapping' ) : __( 'DNS 异常', 'wp-domain-mapping' );
		$ssl_label = $ssl_ok ? __( 'HTTPS 有效', 'wp-domain-mapping' ) : __( 'HTTPS 未就绪', 'wp-domain-mapping' );
		$tone_cls  = ( $dns_ok && $ssl_ok && $acc_ok ) ? 'dm-status-ok' : ( $dns_ok ? 'dm-status-warn' : 'dm-status-bad' );
		$checked   = isset( $health['last_check'] ) && is_string( $health['last_check'] ) ? trim( $health['last_check'] ) : '';

		$html  = '<div class="dm-user-health-cell"' . $attr . '>';
		$html .= '<span class="' . esc_attr( $tone_cls ) . '">' . esc_html( $dns_label . ' · ' . $ssl_label ) . '</span>';
		if ( '' !== $checked ) {
			$html .= '<span class="dm-site-meta">' . esc_html( $checked ) . '</span>';
		}
		return $html . '</div>';
	}

	/** Unified official WPMultisite circular brand mark (shared across Network & Subsite screens). */
	public static function brand_mark_svg(): string {
		$icons_class = '\\WPMU_Dashboard\\Icons\\GutenbergIcons';
		if ( class_exists( $icons_class ) && is_callable( array( $icons_class, 'brand_mark_svg' ) ) ) {
			return (string) call_user_func( array( $icons_class, 'brand_mark_svg' ), 18 );
		}
		return '<svg class="wpmud-brand-mark" data-wenpai-art="1" width="18" height="18" viewBox="46 46 244 246" fill="currentColor" aria-hidden="true" focusable="false"><path d="M55.5 163c4.5-1.3 29.5 0.9 30.9-0.6c1.3-1.3 0.5-3 0.8-4.6c1.4-7.1 4.1-16.8 7.8-23.1c15.5-26.3 40-44 71.5-44c4.7 0 12.9-0.1 17.3 1.5c6.6 2.6 22.9 5.6 27.9 10.8c2.9 2.9 7.5 5.4 10.5 8.5c6.9 7.1 12.4 14.3 17.5 22.5c5 7.9 6.9 20.2 7.6 29.6c0 1.1 0.7 1.9 0.8 2.9c0.3 4.5-0.4 8.5-0.9 12.8c-2.7 27.4-14.7 46.9-37.6 62.3c-8.2 5.6-21.8 9.6-31.6 10.5c-4.3 0.3-23.3-1.2-25.5-0.1c-2.1 1-13 26.1-15.3 30c-0.3 0.6-0.1 1.4 0 2c20.1 0.2 40.7 1.5 60.3-3c9.6-2.2 18.8-6.3 27.3-11.1c22.2-12.7 38-32.9 47.3-56.5c2.5-6.4 4.9-13.1 6.2-19.9l1-12.5c1.3-13.1-0.3-26.2-3.3-39.1l-2.8-11.3l-3-6.5l-4.5-9.5l-9.8-14c-4.9-6.6-11-12.4-17.5-17.5c-5.5-4.4-11.5-8.8-17.8-12.2c-3.8-2.1-7.7-3.2-11.8-4.6c-5.9-2-11.4-3.6-17.6-4.8c-6.3-1.3-12.6-2.6-19.1-2.9c-27-1.4-56 8-76.8 25.5c-12.8 10.8-24.1 24.3-30.9 39.8c-0.9 2-1.4 4-2.1 6.1c-0.6 1.6-1.6 3.1-2.1 4.7l-1.6 6.7c-1.3 4.9-3 9.9-3.5 15.1c-0.2 2.2-0.7 4.5 0.4 6.5Z"/><path d="M123.5 282.8c9.1-17.5 16.7-35.9 26.2-53.1c3.7-6.5 6.4-14 10.1-20.6c0.6-0.9 0.4-1.2 0-2.1c-6.2 0-13.3 0.7-19.3-0.3c0-2.3 1.8-5.3 2.5-7.6c1.8-5.7 11.5-33.2 10.8-36.6c-4 0-29.8-0.9-31.4 0.3c-1.2 0.9-14.3 52.6-16.6 58.9c-0.9 2.3-2.7 6.4-1.5 8.5c3.1 0 20.7-0.8 22.3 0.2c0.5 0.3 0.7 0.5 0.6 1c-0.6 2.8-0.1 5.4-0.4 8.1c-0.1 0.9-0.8 1.3-0.9 2.2c-0.2 5.2-3.9 40-2.4 41Z"/></svg>';
	}
}
