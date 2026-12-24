<?php
/**
 * Backward-compatible admin page entrypoints delegating to the 4.0 Wenpai Admin Shell Console.
 *
 * @package WP Domain Mapping
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the unified Network Admin console page.
 *
 * @return void
 */
function dm_render_admin_page() {
	WP_Domain_Mapping_Admin_Shell_Console::get_instance()->render_page();
}

/**
 * Renders the unified console directly on the `domains` tab.
 *
 * @return void
 */
function dm_render_domains_page() {
	WP_Domain_Mapping_Admin_Shell_Console::get_instance()->render_page( 'domains' );
}

/**
 * Renders the subsite self-service domain mapping view.
 *
 * @param string $protocol Site protocol prefix.
 * @param array  $domains  Existing mapped domains for current blog.
 * @return void
 */
function dm_render_user_page( $protocol, $domains ) {
	if ( file_exists( WP_DOMAIN_MAPPING_DIR_PATH . 'admin/user-page.php' ) ) {
		require WP_DOMAIN_MAPPING_DIR_PATH . 'admin/user-page.php';
	}
}
