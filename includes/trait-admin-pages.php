<?php
/**
 * Admin page routing and non-blocking sunrise checks for WP_Domain_Mapping_Admin.
 *
 * @package WP Domain Mapping
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Pages_Trait {

	/**
	 * Non-blocking check whether sunrise.php requires installation or activation.
	 *
	 * @param bool $die Deprecated legacy parameter (ignored; never blocks admin console with wp_die).
	 * @return bool True when sunrise.php is incomplete, false when ready.
	 */
	public function sunrise_warning( $die = false ) {
		unset( $die );
		if ( ! file_exists( WP_CONTENT_DIR . '/sunrise.php' ) ) {
			return true;
		}
		if ( ! defined( 'SUNRISE' ) || ! defined( 'SUNRISE_LOADED' ) ) {
			return true;
		}
		return false;
	}

	/** Display warning message when WordPress Multisite is not enabled. */
	public function domain_mapping_warning() {
		echo '<div class="notice notice-error"><p>' . esc_html__( '文派多站点域名绑定需要在 WordPress 多站点网络环境下运行。', 'wp-domain-mapping' ) . '</p></div>';
	}

	/**
	 * Resolves the current multisite installation path (prefers $current_site->path, falls back to PATH_CURRENT_SITE).
	 *
	 * @return string
	 */
	public function get_current_site_path(): string {
		global $current_site;
		if ( isset( $current_site ) && is_object( $current_site ) && isset( $current_site->path ) && is_string( $current_site->path ) && '' !== trim( $current_site->path ) ) {
			return trim( $current_site->path );
		}
		if ( defined( 'PATH_CURRENT_SITE' ) && is_string( constant( 'PATH_CURRENT_SITE' ) ) && '' !== trim( (string) constant( 'PATH_CURRENT_SITE' ) ) ) {
			return trim( (string) constant( 'PATH_CURRENT_SITE' ) );
		}
		return '/';
	}

	/**
	 * Checks whether WordPress Multisite is installed in a non-root subdirectory path.
	 *
	 * @return bool
	 */
	public function is_non_root_install(): bool {
		return '/' !== $this->get_current_site_path();
	}

	/**
	 * Non-blocking warning shown when WordPress is installed in a subdirectory path instead of "/".
	 *
	 * Replaces legacy wp_die() crash so WP Admin remains accessible while skipping incompatible actions.
	 */
	public function render_root_path_warning(): void {
		$path = $this->get_current_site_path();
		echo '<div class="notice notice-warning"><p>' . esc_html(
			sprintf(
				/* translators: %s: current WordPress installation path (PATH_CURRENT_SITE) */
				__( '域名绑定需要 WordPress 安装在网站根目录（/）下才可生效，当前安装路径为「%s」。已暂停不兼容的子站绑定操作，请将站点迁至根目录后使用。', 'wp-domain-mapping' ),
				$path
			)
		) . '</p></div>';
	}

	/** Renders the unified 4.0 console on the `domains` tab (legacy compatibility). */
	public function render_domains_admin() {
		WP_Domain_Mapping_Admin_Shell_Console::get_instance()->render_page( 'domains' );
	}

	/** Renders the unified 4.0 console on the `dual-host` tab (legacy compatibility). */
	public function render_v3_redirect() {
		WP_Domain_Mapping_Admin_Shell_Console::get_instance()->render_page( 'dual-host' );
	}

	/** Renders the unified 4.0 Network Admin console. */
	public function render_admin_page() {
		WP_Domain_Mapping_Admin_Shell_Console::get_instance()->render_page();
	}

	/** Renders subsite self-service domain mapping page (Tools -> Domain Mapping). */
	public function render_manage_page() {
		global $wpdb;

		if ( isset( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			do_action( 'dm_echo_updated_msg' );
		}

		if ( $this->sunrise_warning( false ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( '网络管理员尚未完成 sunrise.php 配置，域名映射将在启用后生效。', 'wp-domain-mapping' ) . '</p></div>';
		}

		if ( ! get_site_option( 'dm_ipaddress' ) && ! get_site_option( 'dm_cname' ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( '网络管理员尚未设置服务器 IP 或 CNAME 指向，请先在网络「域名 → 设置」完成配置。', 'wp-domain-mapping' ) . '</p></div>';
			return false;
		}

		$protocol = is_ssl() ? 'https://' : 'http://';
		$domains  = dm_get_domains_by_blog_id( $wpdb->blogid );
		dm_render_user_page( $protocol, $domains );
	}
}
