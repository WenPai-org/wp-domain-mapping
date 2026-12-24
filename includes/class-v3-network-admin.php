<?php
/**
 * Backward-compatible v3 Network Admin facade.
 *
 * Legacy `domain-mapping-v3-tools` UI has been consolidated into the unified
 * 4.0 `Wenpai_Admin_Shell` console (`WP_Domain_Mapping_Admin_Shell_Console`)
 * under the `dual-host` and `rewriter` tabs to eliminate fragmented submenus.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_Domain_Mapping_V3_Network_Admin {

	/** Legacy Network Admin submenu slug (redirected to unified console). */
	const PAGE_SLUG = 'domain-mapping-v3-tools';

	/** @var self|null */
	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Menu entry is consolidated inside WP_Domain_Mapping_Admin::add_network_admin_pages().
	}

	/** Delegates legacy render calls directly to the unified 4.0 console `dual-host` tab. */
	public function render_page() {
		WP_Domain_Mapping_Admin_Shell_Console::get_instance()->render_page( 'dual-host' );
	}
}
