<?php
/**
 * Sprint 1 P0/P1/P2 remediation regression tests for WP Domain Mapping.
 *
 * Covers:
 * 1. [P0-07] Subdirectory multisite removes wp_die(), emits Chinese non-blocking network_admin_notices
 *    with formatted PATH_CURRENT_SITE path, and guards incompatible subsite actions.
 * 2. [P0-02] White-label logo_url / neutral monogram hygiene on BOTH Network Console & admin/user-page.php
 *    (never outputs WenPai SVG when white-label active), plus neutral shop.example.com placeholder.
 * 3. [P1-04] Commercial brand name unified to 薇晓朵站群域名.
 * 4. [P2-01] Overview tab icon unified to overview; help quick_links omit manual ↗.
 * 5. [P1-07] Subsite user-page DNS/HTTPS status column, 检测解析 button, confirmation gate on 设为主域,
 *    and anti-IDOR subsite health check helper.
 * 6. Vendored wenpai-admin-ui v0.19.1 manifest verification.
 *
 * @package WP_Domain_Mapping
 */

declare( strict_types=1 );

require_once __DIR__ . '/bootstrap-wp-mock.php';

$passed = 0;
$failed = 0;

$assert = static function ( bool $cond, string $label ) use ( &$passed, &$failed ): void {
	if ( $cond ) {
		++$passed;
		echo "  [PASS] {$label}\n";
	} else {
		++$failed;
		fwrite( STDERR, "  [FAIL] {$label}\n" );
	}
};

$GLOBALS['wpdm_s1_mgmt_pages'] = array();
if ( ! function_exists( 'add_management_page' ) ) {
	function add_management_page( $page_title, $menu_title, $cap, $slug, $cb = '' ) {
		$GLOBALS['wpdm_s1_mgmt_pages'][] = $slug;
		return 'tools_page_' . $slug;
	}
}
if ( ! function_exists( 'add_submenu_page' ) ) {
	function add_submenu_page( $parent, $page_title, $menu_title, $cap, $slug, $cb = '' ) {
		return ( $parent ? sanitize_key( (string) $parent ) : 'admin' ) . '_page_' . $slug;
	}
}
if ( ! function_exists( 'network_admin_url' ) ) {
	function network_admin_url( $path = '' ) {
		return 'https://network.oldbrand.net/wp-admin/network/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://shop.oldbrand.net/wp-admin/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'wp_nonce_url' ) ) {
	function wp_nonce_url( $actionurl, $action = -1, $name = '_wpnonce' ) {
		return add_query_arg( array( $name => 'test_nonce_' . sanitize_key( (string) $action ) ), $actionurl );
	}
}
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
		unset( $referer );
		$html = '<input type="hidden" name="' . esc_attr( $name ) . '" value="test_nonce_' . esc_attr( (string) $action ) . '">';
		if ( $display ) {
			echo $html;
		}
		return $html;
	}
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return true;
	}
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $args, $url = '' ) {
		if ( is_string( $args ) ) {
			$args = array( $args => $url );
			$url  = (string) func_get_arg( 2 );
		}
		$sep = false === strpos( (string) $url, '?' ) ? '?' : '&';
		return (string) $url . $sep . http_build_query( (array) $args );
	}
}
if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
	function wp_kses_allowed_html( $context = '' ) {
		unset( $context );
		return array();
	}
}
if ( ! function_exists( 'sanitize_html_class' ) ) {
	function sanitize_html_class( $class, $fallback = '' ) {
		$clean = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $class );
		return '' !== $clean ? $clean : (string) $fallback;
	}
}
if ( ! function_exists( 'checked' ) ) {
	function checked( $checked, $current = true, $display = true ) {
		$res = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
		if ( $display ) {
			echo $res;
		}
		return $res;
	}
}
if ( ! function_exists( 'selected' ) ) {
	function selected( $selected, $current = true, $display = true ) {
		$res = ( (string) $selected === (string) $current ) ? ' selected="selected"' : '';
		if ( $display ) {
			echo $res;
		}
		return $res;
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook ) {
		unset( $hook );
		return 1;
	}
}

require_once dirname( __DIR__ ) . '/wp-domain-mapping.php';

if ( ! class_exists( 'Wenpai_Admin_UI', false ) && file_exists( dirname( __DIR__ ) . '/lib/wenpai-admin-ui/php/class-wenpai-admin-ui.php' ) ) {
	require_once dirname( __DIR__ ) . '/lib/wenpai-admin-ui/php/class-wenpai-admin-icons.php';
	require_once dirname( __DIR__ ) . '/lib/wenpai-admin-ui/php/class-wenpai-admin-ui.php';
	require_once dirname( __DIR__ ) . '/lib/wenpai-admin-ui/php/class-wenpai-admin-settings.php';
	require_once dirname( __DIR__ ) . '/lib/wenpai-admin-ui/php/class-wenpai-admin-shell.php';
}

echo "1. [P0-07] Subdirectory multisite non-blocking warning (zero wp_die, formatted path)\n";
$admin_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-admin.php' );
$assert( false === strpos( $admin_src, 'wp_die(' ), 'class-admin.php removes wp_die() completely' );

$admin                  = WP_Domain_Mapping_Admin::get_instance();
$GLOBALS['current_site'] = (object) array( 'blog_id' => 1, 'path' => '/cms/' );
$GLOBALS['wpdb']->blogid = 2;
update_site_option( 'dm_user_settings', 1 );
$GLOBALS['wpdm_test_state']['filters']['network_admin_notices'] = array();
$GLOBALS['wpdm_test_state']['filters']['admin_notices']         = array();
$GLOBALS['wpdm_s1_mgmt_pages']                                  = array();

$add_res = $admin->add_admin_pages();
$assert( false === $add_res, 'add_admin_pages() returns false cleanly in subdirectory multisite without wp_die()' );
$assert( 0 === count( $GLOBALS['wpdm_s1_mgmt_pages'] ), 'add_admin_pages() skips registering incompatible subsite management page' );
$assert( ! empty( $GLOBALS['wpdm_test_state']['filters']['network_admin_notices'] ), 'add_admin_pages() hooks network_admin_notices for subdirectory warning' );

ob_start();
do_action( 'network_admin_notices' );
$warn_html = (string) ob_get_clean();
$assert( false !== strpos( $warn_html, 'notice-warning' ) && false !== strpos( $warn_html, '/cms/' ), 'render_root_path_warning() outputs non-blocking Chinese warning with current path /cms/' );
$assert( false === strpos( $warn_html, '%s' ), 'render_root_path_warning() contains zero unformatted raw %s placeholder' );

// Guarded user action does not crash or mutate DB in subdirectory install.
$_POST = array( 'action' => 'add', 'domain' => 'blocked-subdir.example.org' );
$admin->handle_user_domain_actions();
$_POST = array();
$assert( null === dm_get_domain_by_name( 'blocked-subdir.example.org' ), 'handle_user_domain_actions() safely skips mutation in subdirectory install' );

// Restore root install path.
$GLOBALS['current_site'] = (object) array( 'blog_id' => 1, 'path' => '/' );

echo "2. [P0-02] White-label logo hygiene (Network Console & Subsite user-page) + neutral placeholder\n";
$console = WP_Domain_Mapping_Admin_Shell_Console::get_instance();
$GLOBALS['wpdm_test_state']['filters']['wenpai_plugin_display']     = array();
$GLOBALS['wpdm_test_state']['filters']['wpmultisite_brand_context'] = array();
delete_site_option( 'wpmu_dashboard_settings' );

// Default non-WL shows official WenPai brand mark SVG.
ob_start();
$console->render_page( 'overview' );
$net_default_html = (string) ob_get_clean();
$assert( false !== strpos( $net_default_html, 'viewBox="46 46 244 246"' ), 'Network console renders official WPMultisite SVG when white-label is off' );

// White-label with dashboard whitelabel[logo_url] renders <img> and NEVER WenPai SVG (Network & Subsite).
update_site_option( 'wpmu_dashboard_settings', array( 'whitelabel' => array( 'logo_url' => 'https://cdn.client.example/domain-logo.png' ) ) );
add_filter( 'wenpai_plugin_display', static fn(): array => array( 'brand' => '星云域名', 'whitelabel' => true, 'hide_links' => true ), 20, 2 );

ob_start();
$console->render_page( 'overview' );
$net_wl_logo = (string) ob_get_clean();
$assert( false !== strpos( $net_wl_logo, 'dm-wl-logo' ) && false !== strpos( $net_wl_logo, 'https://cdn.client.example/domain-logo.png' ), 'Network console renders white-label logo_url img' );
$assert( false === strpos( $net_wl_logo, 'viewBox="46 46 244 246"' ), 'Network console never leaks WenPai SVG when white-label logo_url is active' );

$sub_domains = dm_get_domains_by_blog_id( 2 );
ob_start();
dm_render_user_page( 'https://', $sub_domains );
$user_wl_logo = (string) ob_get_clean();
$assert( false !== strpos( $user_wl_logo, 'dm-wl-logo' ) && false !== strpos( $user_wl_logo, 'https://cdn.client.example/domain-logo.png' ), 'Subsite user-page renders white-label logo_url img' );
$assert( false === strpos( $user_wl_logo, 'viewBox="46 46 244 246"' ), 'Subsite user-page never leaks WenPai SVG when white-label logo_url is active' );
$assert( false !== strpos( $user_wl_logo, 'placeholder="shop.example.com"' ) && false === strpos( $user_wl_logo, 'shop.wenpai.org' ), 'Subsite user-page uses neutral shop.example.com placeholder (zero shop.wenpai.org)' );

// White-label without logo_url renders neutral initial monogram and NEVER WenPai SVG.
delete_site_option( 'wpmu_dashboard_settings' );
ob_start();
$console->render_page( 'overview' );
$net_wl_mono = (string) ob_get_clean();
$assert( false !== strpos( $net_wl_mono, '<span class="dm-wl-monogram" aria-hidden="true">星</span>' ), 'Network console renders neutral initial monogram when white-label logo_url is empty' );
$assert( false === strpos( $net_wl_mono, 'viewBox="46 46 244 246"' ), 'Network console never leaks WenPai SVG in monogram white-label mode' );

ob_start();
dm_render_user_page( 'https://', $sub_domains );
$user_wl_mono = (string) ob_get_clean();
$assert( false !== strpos( $user_wl_mono, '<span class="dm-wl-monogram" aria-hidden="true">星</span>' ), 'Subsite user-page renders neutral initial monogram when white-label logo_url is empty' );
$assert( false === strpos( $user_wl_mono, 'viewBox="46 46 244 246"' ), 'Subsite user-page never leaks WenPai SVG in monogram white-label mode' );

// Rejects javascript: logo_url.
update_site_option( 'wpmu_dashboard_settings', array( 'whitelabel' => array( 'logo_url' => 'javascript:alert(1)' ) ) );
$bad_logo_mark = WP_Domain_Mapping_Admin_Shell_Console::resolve_brand_mark_html( $console->resolve_display() );
$assert( false === stripos( $bad_logo_mark, 'javascript:' ) && false !== strpos( $bad_logo_mark, 'dm-wl-monogram' ), 'Unsafe javascript: logo_url rejected and falls back to neutral monogram' );

delete_site_option( 'wpmu_dashboard_settings' );
$GLOBALS['wpdm_test_state']['filters']['wenpai_plugin_display'] = array();

echo "3. [P1-04 & P2-01] Commercial brand unification, overview icon, and clean help quick_links\n";
add_filter( 'wpmultisite_brand_context', static fn(): array => array( 'commercial' => true ), 10, 1 );
$comm_disp = $console->resolve_display();
$assert( '薇晓朵站群域名' === $comm_disp['name'] && true === $comm_disp['commercial'], 'Commercial brand unified to 薇晓朵站群域名 (matching BrandTerminology.php:75)' );
$GLOBALS['wpdm_test_state']['filters']['wpmultisite_brand_context'] = array();

$console_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-admin-shell-console.php' );
$assert( false !== strpos( $console_src, "\$ico( 'overview' )" ) && false === strpos( $console_src, "\$ico( 'home' )" ), 'Overview tab icon unified from home to overview' );

$ops_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/trait-admin-console-tabs-ops.php' );
$assert( false === strpos( $ops_src, '域名绑定使用文档 ↗' ) && false === strpos( $ops_src, '社区交流与支持 ↗' ), 'Help quick_links remove manual ↗ characters' );

echo "4. [P1-07] Subsite user-page DNS/HTTPS status, 检测解析 button, 设为主域 confirmation gate & anti-IDOR probe\n";
dm_save_health_result(
	'store.custom-shop.io',
	array(
		'domain'        => 'store.custom-shop.io',
		'last_check'    => '2026-12-27 12:00:00',
		'dns_status'    => 'success',
		'ssl_valid'     => true,
		'accessible'    => true,
		'response_code' => 200,
	)
);
// Leave alias.oldbrand.net unchecked to verify danger confirmation warning before DNS propagates.
ob_start();
dm_render_user_page( 'https://', $sub_domains );
$user_page_html = (string) ob_get_clean();
$assert( false !== strpos( $user_page_html, 'DNS / HTTPS 状态' ), 'Subsite table renders DNS / HTTPS 状态 column' );
$assert( false !== strpos( $user_page_html, 'DNS 正常 · HTTPS 有效' ), 'Subsite table displays cached healthy DNS & HTTPS status for primary domain' );
$assert( false !== strpos( $user_page_html, '未检测' ), 'Subsite table displays unchecked status for unverified alias domain' );
$assert( false !== strpos( $user_page_html, 'dm-user-check-dns-btn' ) && false !== strpos( $user_page_html, '检测解析' ), 'Subsite table renders working 检测解析 action button' );
$assert(
	false !== strpos( $user_page_html, 'data-wenpai-confirm=' )
	&& false !== strpos( $user_page_html, '请先确认 alias.oldbrand.net 的 DNS 解析已生效' )
	&& false !== strpos( $user_page_html, '确认设为主域名' ),
	'Subsite 设为主域 link enforces Wenpai_Admin_UI::confirm_attrs DNS propagation warning gate'
);

// Anti-IDOR & valid check on run_user_domain_health_check().
$idor_err = $admin->run_user_domain_health_check( 'alias.oldbrand.net', 3 );
$assert( is_wp_error( $idor_err ) && 'dm_domain_not_owned' === $idor_err->get_error_code(), 'Subsite health check rejects cross-site IDOR domain probe with dm_domain_not_owned' );

$ssrf_err = $admin->run_user_domain_health_check( '127.0.0.1', 2 );
$assert( is_wp_error( $ssrf_err ) && 'dm_invalid_domain' === $ssrf_err->get_error_code(), 'Subsite health check rejects private IP literal via anti-SSRF host checker' );

// Valid owned domain probe with offline DNS/HTTPS stubs.
update_site_option( 'dm_ipaddress', '203.0.113.55' );
WP_Domain_Mapping_Checker::set_resolvers(
	static fn( string $domain ): array => array( 'a_records' => array( '203.0.113.55' ), 'cname_records' => array() ),
	static fn( string $domain ): array => array( 'reachable' => true, 'ssl_valid' => true, 'status_code' => 200 )
);
$owned_res = $admin->run_user_domain_health_check( 'alias.oldbrand.net', 2 );
WP_Domain_Mapping_Checker::set_resolvers( null, null );
$assert( is_array( $owned_res ) && true === ( $owned_res['dns_ok'] ?? false ) && true === ( $owned_res['ssl_ok'] ?? false ) && 'ok' === ( $owned_res['tone'] ?? '' ), 'Subsite health check probes owned domain cleanly and returns structured DNS/HTTPS status' );
$saved_alias_health = dm_get_health_result( 'alias.oldbrand.net' );
$assert( is_array( $saved_alias_health ) && 'success' === ( $saved_alias_health['dns_status'] ?? '' ), 'Subsite health check persists cached health result' );

echo "5. Vendored wenpai-admin-ui v0.19.1 check\n";
$kit_ver = trim( (string) @file_get_contents( dirname( __DIR__ ) . '/lib/wenpai-admin-ui/VERSION' ) );
$assert( '0.19.1' === $kit_ver, 'wenpai-admin-ui vendored at v0.19.1' );
$assert( file_exists( dirname( __DIR__ ) . '/lib/wenpai-admin-ui/VENDOR_MANIFEST.sha256' ), 'VENDOR_MANIFEST.sha256 present' );

if ( $failed > 0 ) {
	fwrite( STDERR, "\nFAILED: {$failed} / " . ( $passed + $failed ) . " assertions\n" );
	exit( 1 );
}

echo "\nPASS unit-sprint1-remediation ({$passed}/{$passed} assertions)\n";
