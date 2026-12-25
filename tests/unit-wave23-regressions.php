<?php
/**
 * Wave 2 + Wave 3 regression tests for WP Domain Mapping.
 *
 * Covers:
 * 1. SQLite DDL compatibility (no on update CURRENT_TIMESTAMP, no START TRANSACTION, varchar(191), dm_table_exists()).
 * 2. wp_delete_site hook cleanup (domains + dm_site_admin_hosts + cache) & uninstall.php completeness.
 * 3. Zero unbounded get_sites(['number'=>0]), SQL LIMIT/OFFSET pagination & WHERE blog_id IN (...) batching.
 * 4. Toolbar Site ID opt-in default OFF (HOST-SURFACES-STD-2026-24).
 * 5. Wave 3 single consolidated menu, 4.0 Wenpai_Admin_Shell console (6 tabs, non-blocking sunrise notice,
 *    white-label wenpai_plugin_display, wenpai_site_diagnostics, zero Emoji/alert/confirm/raw CSS colors).
 *
 * @package WP_Domain_Mapping
 */

declare( strict_types=1 );

require_once __DIR__ . '/bootstrap-wp-mock.php';

$passed = 0;
$failed = 0;

$assert = static function ( bool $cond, string $label ) use ( &$passed, &$failed ): void {
	if ( $cond ) {
		$passed++;
		echo "  [PASS] {$label}\n";
	} else {
		$failed++;
		fwrite( STDERR, "  [FAIL] {$label}\n" );
	}
};

// Track add_submenu_page calls for menu consolidation test.
$GLOBALS['wpdm_wave23_submenus'] = array();
if ( ! function_exists( 'add_submenu_page' ) ) {
	function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '' ) {
		$GLOBALS['wpdm_wave23_submenus'][] = array(
			'parent' => $parent_slug,
			'title'  => $menu_title,
			'slug'   => $menu_slug,
		);
		return ( $parent_slug ? sanitize_key( (string) $parent_slug ) : 'admin' ) . '_page_' . $menu_slug;
	}
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return true;
	}
}
if ( ! function_exists( 'network_admin_url' ) ) {
	function network_admin_url( $path = '' ) {
		return 'https://network.oldbrand.net/wp-admin/network/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook ) {
		$GLOBALS['wpdm_wave23_cleared_crons'][] = $hook;
		return 1;
	}
}

require_once dirname( __DIR__ ) . '/wp-domain-mapping.php';

echo "1. SQLite DDL compatibility, index hygiene & dm_table_exists() enforcement\n";
$core_src    = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-core.php' );
$actions_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/trait-admin-actions.php' );
$pages_src   = (string) file_get_contents( dirname( __DIR__ ) . '/admin/pages.php' );
$dompage_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/trait-admin-console-tabs-core.php' );

$assert( false === stripos( $core_src, 'on update CURRENT_TIMESTAMP' ), 'DDL removes SQLite-incompatible on update CURRENT_TIMESTAMP' );
$assert( false === stripos( $actions_src, 'START TRANSACTION' ), 'trait-admin-actions.php removes bare START TRANSACTION' );
$assert( false !== strpos( $core_src, '`domain` varchar(191) NOT NULL' ), 'DDL uses varchar(191) for indexed domain columns' );
$assert( false === strpos( $core_src, 'active_domain' ), 'DDL removes redundant active_domain composite index' );
$assert( false === strpos( $pages_src, 'SHOW TABLES LIKE' ) && false === strpos( $dompage_src, 'SHOW TABLES LIKE' ), 'All admin files use dm_table_exists() instead of raw SHOW TABLES LIKE' );

echo "2. wp_delete_site cleanup & uninstall.php\n";
$assert( false !== strpos( $core_src, "add_action( 'wp_delete_site'" ), 'Core hooks wp_delete_site instead of deprecated delete_blog' );
$assert( false === strpos( $core_src, "add_action( 'delete_blog'" ), 'Core no longer registers deprecated delete_blog hook' );

update_site_option( 'dm_site_admin_hosts', array( 2 => 'admin2.example.com', 3 => 'admin3.example.com' ) );
wp_cache_set( 'dm_domains_3', array( (object) array( 'domain' => 'blog3.example.com' ) ), 'domain_mapping' );
WP_Domain_Mapping_Core::get_instance()->on_delete_site( (object) array( 'blog_id' => 3 ) );
$hosts_after = get_site_option( 'dm_site_admin_hosts', array() );
$assert( ! isset( $hosts_after[3] ) && isset( $hosts_after[2] ), 'on_delete_site() removes blog #3 from dm_site_admin_hosts while preserving blog #2' );
$assert( false === wp_cache_get( 'dm_domains_3', 'domain_mapping' ), 'on_delete_site() invalidates cached domains for deleted blog #3' );

$assert( file_exists( dirname( __DIR__ ) . '/uninstall.php' ), 'uninstall.php exists' );
$uninstall_src = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
$assert( false !== strpos( $uninstall_src, 'dm_show_toolbar_site_id' ) && false !== strpos( $uninstall_src, 'dm_site_admin_hosts' ), 'uninstall.php cleans v3 & Wave 2 site options' );
$assert( false !== strpos( $uninstall_src, 'DROP TABLE IF EXISTS' ), 'uninstall.php supports dropping plugin tables' );

echo "3. Zero unbounded get_sites(['number'=>0]) & SQL batching\n";
$ab_src  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/trait-abilities-handlers.php' );
$rew_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/trait-url-rewriter-snapshots.php' );
$adm_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-admin.php' );
$tls_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-tools.php' );

$assert( false === strpos( $ab_src, "'number' => 0" ), 'trait-abilities-handlers.php removes unbounded get_sites([number=>0])' );
$assert( false === strpos( $rew_src, "'number' => 0" ), 'trait-url-rewriter-snapshots.php removes unbounded get_sites([number=>0])' );
$assert( false !== strpos( $adm_src, 'WHERE blog_id IN (' ), 'class-admin.php sites.php column uses batched WHERE blog_id IN (...)' );
$assert( false !== strpos( $tls_src, 'WHERE blog_id IN (' ), 'class-tools.php sites.php SSL/Reachable column uses batched WHERE blog_id IN (...)' );

$list_res = WP_Domain_Mapping_Abilities::execute_list_domains( array( 'page' => 1, 'per_page' => 2 ) );
$assert( is_array( $list_res ) && count( $list_res['sites'] ?? array() ) <= 2, 'execute_list_domains() respects SQL LIMIT/OFFSET page size' );

echo "4. Toolbar Site ID opt-in default OFF\n";
class WPDM_Mock_Admin_Bar {
	/** @var array<int, array<string, mixed>> */
	public array $nodes = array();
	public function add_menu( array $args ): void {
		$this->nodes[] = $args;
	}
}
$GLOBALS['wpdm_test_state']['is_admin'] = true;
delete_site_option( 'dm_show_toolbar_site_id' );
$bar_off = new WPDM_Mock_Admin_Bar();
WP_Domain_Mapping_Tools::get_instance()->add_site_id_to_toolbar( $bar_off );
$assert( 0 === count( $bar_off->nodes ), 'Toolbar Site ID is strictly hidden by default (dm_show_toolbar_site_id unset)' );

update_site_option( 'dm_show_toolbar_site_id', 1 );
$GLOBALS['wpdm_test_state']['is_admin'] = false;
$bar_front = new WPDM_Mock_Admin_Bar();
WP_Domain_Mapping_Tools::get_instance()->add_site_id_to_toolbar( $bar_front );
$assert( 0 === count( $bar_front->nodes ), 'Toolbar Site ID stays hidden on frontend even when opted in' );

$GLOBALS['wpdm_test_state']['is_admin'] = true;
$bar_on = new WPDM_Mock_Admin_Bar();
WP_Domain_Mapping_Tools::get_instance()->add_site_id_to_toolbar( $bar_on );
$assert( 1 === count( $bar_on->nodes ) && 'wp-site-ID' === ( $bar_on->nodes[0]['id'] ?? '' ), 'Toolbar Site ID appears in admin when explicitly opted in via dm_show_toolbar_site_id=1' );
delete_site_option( 'dm_show_toolbar_site_id' );
$GLOBALS['wpdm_test_state']['is_admin'] = false;

echo "5. Wave 3 menu consolidation & 4.0 Wenpai_Admin_Shell console\n";
$GLOBALS['wpdm_wave23_submenus'] = array();
WP_Domain_Mapping_Admin::get_instance()->add_network_admin_pages();
$visible_menus = array_values( array_filter( $GLOBALS['wpdm_wave23_submenus'], static fn( array $m ): bool => null !== $m['parent'] && '' !== (string) $m['parent'] ) );
$hidden_menus  = array_values( array_filter( $GLOBALS['wpdm_wave23_submenus'], static fn( array $m ): bool => null === $m['parent'] ) );
$assert( 1 === count( $visible_menus ) && 'domain-mapping' === ( $visible_menus[0]['slug'] ?? '' ), 'Exactly 1 visible submenu (domain-mapping) registered under Hub/Settings' );
$assert( 2 === count( $hidden_menus ), '2 legacy slugs (domains, domain-mapping-v3-tools) kept as hidden redirect routes' );

$console = WP_Domain_Mapping_Admin_Shell_Console::get_instance();
$disp    = $console->resolve_display();
$assert( '文派多站点域名绑定' === $disp['name'] && false === $disp['hide_vendor_links'], 'Default display brand is 文派多站点域名绑定' );

add_filter( 'wenpai_plugin_display', static fn( $d ): array => array( 'brand' => '企业域名中枢', 'name' => '', 'hide_vendor_links' => true ), 99, 2 );
$disp_wl = $console->resolve_display();
$assert( '企业域名中枢' === $disp_wl['name'] && true === $disp_wl['hide_vendor_links'], 'White-label filter honors brand key and hide_vendor_links' );

$diag = apply_filters( 'wenpai_site_diagnostics', array() );
$assert( isset( $diag['wp-domain-mapping'] ), 'wenpai_site_diagnostics filter registers wp-domain-mapping entry' );

// Non-blocking render across all 6 tabs (zero wp_die, zero form-table, zero widefat, zero Emoji).
foreach ( array( 'overview', 'domains', 'dual-host', 'rewriter', 'health', 'settings', 'help' ) as $tab_name ) {
	ob_start();
	$console->render_page( $tab_name );
	$html = (string) ob_get_clean();
	$assert( false !== strpos( $html, 'wenpai-app' ), "Tab '{$tab_name}' renders inside .wenpai-app shell without wp_die()" );
	$assert( false === strpos( $html, 'form-table' ) && false === strpos( $html, 'widefat' ), "Tab '{$tab_name}' contains zero legacy .form-table/.widefat markup" );
	$assert( false === strpos( $html, '🍃' ), "Tab '{$tab_name}' contains zero leaf Emoji icons" );
}

$js_src  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/admin.js' );
$css_src = (string) file_get_contents( dirname( __DIR__ ) . '/assets/css/admin.css' );
$assert( false === strpos( $js_src, 'alert(' ) && false === strpos( $js_src, 'confirm(' ), 'assets/js/admin.js contains zero native alert()/confirm() calls' );
$assert( false === strpos( $css_src, '#' ) && false === strpos( $css_src, 'font-weight' ), 'assets/css/admin.css contains zero raw hex colors and zero disallowed font-weight overrides' );

// Execute uninstall.php under WP_UNINSTALL_PLUGIN to confirm clean option/cron wipe.
update_site_option( 'dm_ipaddress', '203.0.113.10' );
update_site_option( 'dm_show_toolbar_site_id', 1 );
define( 'WP_UNINSTALL_PLUGIN', true );
require dirname( __DIR__ ) . '/uninstall.php';
$assert( false === get_site_option( 'dm_ipaddress', false ), 'uninstall.php removes dm_ipaddress site option' );
$assert( false === get_site_option( 'dm_show_toolbar_site_id', false ), 'uninstall.php removes dm_show_toolbar_site_id site option' );

echo "\n";
if ( $failed > 0 ) {
	echo "FAIL unit-wave23-regressions ({$passed} passed, {$failed} failed)\n";
	exit( 1 );
}
echo "PASS unit-wave23-regressions ({$passed}/{$passed} assertions)\n";
