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
			echo '<div class="notice notice-info"><p>' . esc_html__( '网络管理员尚未设置服务器 IP 或 CNAME 指向，请先在网络「域名映射 → 设置与诊断」完成配置。', 'wp-domain-mapping' ) . '</p></div>';
			return false;
		}

		$protocol = is_ssl() ? 'https://' : 'http://';
		$domains  = dm_get_domains_by_blog_id( $wpdb->blogid );
		dm_render_user_page( $protocol, $domains );
	}
}
