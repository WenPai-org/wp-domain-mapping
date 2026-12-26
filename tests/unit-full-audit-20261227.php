<?php
/**
 * Comprehensive regression tests for the 2026-12-27 full engineering, security,
 * performance, and 4.0 UI/UX audit of WP Domain Mapping.
 *
 * @package WP_Domain_Mapping
 */

declare(strict_types=1);

require_once __DIR__ . "/bootstrap-wp-mock.php";

if ( ! function_exists( "wp_set_auth_cookie" ) ) {
	function wp_set_auth_cookie( $user_id, $remember = false, $secure = "" ) {
		$GLOBALS["wpdm_audit_auth_cookies"][] = array(
			"user_id"  => (int) $user_id,
			"remember" => (bool) $remember,
			"secure"   => $secure,
		);
	}
}
if ( ! function_exists( "wp_set_current_user" ) ) {
	function wp_set_current_user( $id ) {
		$GLOBALS["wpdm_test_state"]["current_user_id"] = (int) $id;
	}
}
if ( ! function_exists( "is_user_logged_in" ) ) {
	function is_user_logged_in() {
		return (int) ( $GLOBALS["wpdm_test_state"]["current_user_id"] ?? 0 ) > 0;
	}
}
if ( ! function_exists( "get_blog_details" ) ) {
	function get_blog_details( $blog_id = null ) {
		$bid = null !== $blog_id ? (int) $blog_id : get_current_blog_id();
		return get_site( $bid );
	}
}
if ( ! function_exists( "wp_verify_nonce" ) ) {
	function wp_verify_nonce( $nonce, $action = -1 ) {
		return "valid_nonce" === (string) $nonce;
	}
}
if ( ! function_exists( "rest_ensure_response" ) ) {
	function rest_ensure_response( $data ) {
		return $data;
	}
}
if ( ! function_exists( "network_admin_url" ) ) {
	function network_admin_url( $path = "" ) {
		return "https://network.oldbrand.net/wp-admin/network/" . ltrim( (string) $path, "/" );
	}
}
if ( ! function_exists( "network_home_url" ) ) {
	function network_home_url( $path = "" ) {
		return "https://network.oldbrand.net/" . ltrim( (string) $path, "/" );
	}
}
if ( ! function_exists( "add_query_arg" ) ) {
	function add_query_arg( $args, $url = "" ) {
		if ( is_string( $args ) ) {
			$args = array( $args => $url );
			$url  = (string) func_get_arg( 2 );
		}
		$sep = false === strpos( (string) $url, "?" ) ? "?" : "&";
		return (string) $url . $sep . http_build_query( (array) $args );
	}
}
if ( ! function_exists( "wp_kses_allowed_html" ) ) {
	function wp_kses_allowed_html( $context = "" ) {
		return array();
	}
}
if ( ! function_exists( "sanitize_html_class" ) ) {
	function sanitize_html_class( $class, $fallback = "" ) {
		$clean = preg_replace( "/[^A-Za-z0-9_-]/", "", (string) $class );
		return "" !== $clean ? $clean : (string) $fallback;
	}
}
if ( ! function_exists( "checked" ) ) {
	function checked( $checked, $current = true, $display = true ) {
		$res = ( (string) $checked === (string) $current ) ? " checked=\"checked\"" : "";
		if ( $display ) {
			echo $res;
		}
		return $res;
	}
}
if ( ! function_exists( "selected" ) ) {
	function selected( $selected, $current = true, $display = true ) {
		$res = ( (string) $selected === (string) $current ) ? " selected=\"selected\"" : "";
		if ( $display ) {
			echo $res;
		}
		return $res;
	}
}
if ( ! function_exists( "wp_nonce_field" ) ) {
	function wp_nonce_field( $action = -1, $name = "_wpnonce", $referer = true, $echo = true ) {
		$html = "<input type=\"hidden\" name=\"" . esc_attr( $name ) . "\" value=\"valid_nonce\">";
		if ( $echo ) {
			echo $html;
		}
		return $html;
	}
}

class WPDM_Audit_Mock_WPDB extends WPDM_Mock_WPDB {
	public function get_results( $query, $output = OBJECT ) {
		if ( false !== stripos( (string) $query, "ORDER BY active DESC, id DESC LIMIT 50" ) ) {
			return array_values( $this->domains_rows );
		}
		return parent::get_results( $query );
	}
}

$GLOBALS["wpdb"] = new WPDM_Audit_Mock_WPDB();
$GLOBALS["wpdm_test_state"]["is_admin"] = true;
require_once dirname( __DIR__ ) . "/wp-domain-mapping.php";

if ( ! class_exists( "Wenpai_Admin_UI", false ) ) {
	do_action( "plugins_loaded" );
}
if ( ! class_exists( "Wenpai_Admin_UI", false ) && function_exists( "wenpai_admin_ui_boot" ) ) {
	wenpai_admin_ui_boot();
}

$passed = 0;
$failed = 0;
$assert = static function ( bool $cond, string $label ) use ( &$passed, &$failed ): void {
	if ( $cond ) {
		++$passed;
		echo "  [PASS] {$label}\n";
	} else {
		++$failed;
		echo "  [FAIL] {$label}\n";
	}
};

$wpdb = $GLOBALS["wpdb"];
$wpdb->reset_fixtures();
$GLOBALS["wpdm_test_state"]["is_admin"]        = true;
$GLOBALS["wpdm_test_state"]["current_blog_id"] = 1;
$GLOBALS["wpdm_test_state"]["current_user_id"] = 1;
$GLOBALS["wpdm_test_state"]["caps"]            = array( "manage_network_options" => true, "manage_options" => true );

/* ==========================================================================
 * 1. Punycode / IDN TLD validation & DB CRUD cache eviction
 * ========================================================================== */
echo "1. Punycode TLD validation & DB CRUD cache eviction\n";

$assert( dm_validate_domain( "xn--fsqu00a.xn--fiqs8s" ), "dm_validate_domain() accepts Punycode IDN TLD (.中国)" );
$assert( ! dm_validate_domain( "xn--fsqu00a.xn--a" ), "dm_validate_domain() rejects malformed short Punycode TLD" );
$err_check = dm_validate_domain_with_errors( "xn--fsqu00a.xn--fiqs8s" );
$assert( true === $err_check["valid"], "dm_validate_domain_with_errors() accepts Punycode IDN TLD" );

wp_cache_set( "dm_host_xn--fsqu00a.xn--fiqs8s", "none", "domain_mapping", 60 );
$added_id = dm_add_domain( 2, "xn--fsqu00a.xn--fiqs8s", 0 );
$assert( false !== $added_id, "dm_add_domain() persists Punycode IDN TLD domain" );
$assert( false === wp_cache_get( "dm_host_xn--fsqu00a.xn--fiqs8s", "domain_mapping" ), "dm_add_domain() evicts stale sunrise negative cache for new domain" );

$dup_rename = dm_update_domain( "xn--fsqu00a.xn--fiqs8s", 2, 0, "store.custom-shop.io" );
$assert( false === $dup_rename, "dm_update_domain() rejects renaming to an existing domain on same blog" );

wp_cache_set( "dm_host_xn--fsqu00a.xn--fiqs8s", 2, "domain_mapping", 300 );
$renamed_ok = dm_update_domain( "xn--fsqu00a.xn--fiqs8s", 2, 0, "cn-shop.wenpai.org" );
$assert( true === $renamed_ok && false === wp_cache_get( "dm_host_xn--fsqu00a.xn--fiqs8s", "domain_mapping" ), "dm_update_domain() evicts old domain host cache on rename" );

wp_cache_set( "dm_host_cn-shop.wenpai.org", 2, "domain_mapping", 300 );
$deleted_ok = dm_delete_domain( "cn-shop.wenpai.org" );
$assert( true === $deleted_ok && false === wp_cache_get( "dm_host_cn-shop.wenpai.org", "domain_mapping" ), "dm_delete_domain() evicts deleted domain host cache" );

WP_Domain_Mapping_Dual_Host::set_site_admin_host( 2, "admin2.custom-shop.io" );
wp_cache_set( "dm_host_admin2.custom-shop.io", 2, "domain_mapping", 300 );
WP_Domain_Mapping_Dual_Host::set_site_admin_host( 2, "" );
$assert( false === wp_cache_get( "dm_host_admin2.custom-shop.io", "domain_mapping" ), "set_site_admin_host() evicts old admin_host from dm_host_* cache on clear" );

/* ==========================================================================
 * 2. Core URL & host normalization fixes
 * ========================================================================== */
echo "2. Core URL & host normalization fixes\n";

$core = WP_Domain_Mapping_Core::get_instance();
update_blog_option( 2, "siteurl", "https://shop.oldbrand.net/wp" );
update_blog_option( 2, "home", "https://shop.oldbrand.net" );
$orig_siteurl = $core->get_original_url( "siteurl", 2 );
$orig_home    = $core->get_original_url( "home", 2 );
$assert( $orig_siteurl !== $orig_home && false !== strpos( $orig_siteurl, "/wp" ) && false === strpos( $orig_home, "/wp" ), "get_original_url() caches siteurl and home under separate keys" );
update_blog_option( 2, "siteurl", "https://shop.oldbrand.net" );

if ( ! defined( "PLUGINDIR" ) ) {
	define( "PLUGINDIR", "wp-content/plugins" );
}
$assert( "https://cdn.example.net/assets/app.js" === $core->domain_mapping_plugins_uri( "https://cdn.example.net/assets/app.js" ), "domain_mapping_plugins_uri() leaves URL untouched when PLUGINDIR is absent" );

/* ==========================================================================
 * 3. Cross-Domain SSO hardening & shared_cookie_domain + dual-host exempt
 * ========================================================================== */
echo "3. Cross-Domain SSO hardening, shared_cookie_domain & dual-host exemption\n";

$assert(
	".wenpai.org" === WPDM_V3_Cross_Domain_SSO::resolve_cookie_domain( "shop.wenpai.org", array( "enabled" => true, "shared_cookie_domain" => "wenpai.org" ) ),
	"resolve_cookie_domain() matches subdomain on strict dot boundary"
);
$assert(
	".wenpai.org" === WPDM_V3_Cross_Domain_SSO::resolve_cookie_domain( "wenpai.org", array( "enabled" => true, "shared_cookie_domain" => "wenpai.org" ) ),
	"resolve_cookie_domain() matches root domain exactly"
);
$assert(
	"" === WPDM_V3_Cross_Domain_SSO::resolve_cookie_domain( "evilwenpai.org", array( "enabled" => true, "shared_cookie_domain" => "wenpai.org" ) ),
	"resolve_cookie_domain() blocks lookalike suffix evilwenpai.org"
);
$assert(
	"" === WPDM_V3_Cross_Domain_SSO::resolve_cookie_domain( "shop.wenpai.org", array( "enabled" => false, "shared_cookie_domain" => "wenpai.org" ) ),
	"resolve_cookie_domain() stays empty when SSO is disabled"
);

$assert( "exempt" === WP_Domain_Mapping_Dual_Host::classify_request_uri( "/?wpdm_sso=abc.2.123.def" ), "Dual-Host classify_request_uri() exempts ?wpdm_sso= token handoff" );
$assert( "exempt" === WP_Domain_Mapping_Dual_Host::classify_request_uri( "/?wpdm_sso_init=1&blog_id=2" ), "Dual-Host classify_request_uri() exempts ?wpdm_sso_init=1 initiation" );

WPDM_V3_Cross_Domain_SSO::update_settings( array( "enabled" => false ) );
$sso_inst  = WPDM_V3_Cross_Domain_SSO::get_instance();
$dis_issue = $sso_inst->rest_issue_token( null );
$dis_exch  = $sso_inst->rest_exchange_token( null );
$assert( is_wp_error( $dis_issue ) && "dm_sso_disabled" === $dis_issue->get_error_code(), "rest_issue_token() fails closed with dm_sso_disabled when disabled" );
$assert( is_wp_error( $dis_exch ) && "dm_sso_disabled" === $dis_exch->get_error_code(), "rest_exchange_token() fails closed with dm_sso_disabled when disabled" );

WPDM_V3_Cross_Domain_SSO::update_settings( array( "enabled" => true, "show_login_button" => true, "token_ttl" => 120 ) );
$tok_live = WPDM_V3_Cross_Domain_SSO::issue_token( 7, 2, "https://store.custom-shop.io/account" );
$assert( is_string( $tok_live ), "issue_token() succeeds for active blog #2" );
$wpdb->blogs_rows[2]->archived = 1;
$res_arch = WPDM_V3_Cross_Domain_SSO::consume_token( (string) $tok_live, 2 );
$wpdb->blogs_rows[2]->archived = 0;
$assert( is_wp_error( $res_arch ) && "dm_sso_invalid_token" === $res_arch->get_error_code(), "consume_token() rejects token if blog was archived after issuance" );

$GLOBALS["wpdm_test_state"]["current_blog_id"] = 2;
$_GET["redirect_to"]                           = "https://store.custom-shop.io/wp-admin/";
ob_start();
$sso_inst->render_login_button();
$btn_valid = (string) ob_get_clean();
$assert( false !== strpos( rawurldecode( $btn_valid ), "https://store.custom-shop.io/wp-admin/" ), "render_login_button() preserves validated redirect_to URL" );

$_GET["redirect_to"] = "https://evil.invalid/steal";
ob_start();
$sso_inst->render_login_button();
$btn_evil = (string) ob_get_clean();
$_GET     = array();
$assert( false === strpos( $btn_evil, "evil.invalid" ) && false !== strpos( rawurldecode( $btn_evil ), "store.custom-shop.io" ), "render_login_button() strips untrusted redirect_to and falls back to mapped primary" );

WPDM_V3_Cross_Domain_SSO::update_settings( array( "enabled" => false ) );
$GLOBALS["wpdm_test_state"]["current_blog_id"] = 1;

/* ==========================================================================
 * 4. Console POST validation, Batch Rewriter preview & dual-edition display
 * ========================================================================== */
echo "4. Console POST validation, Batch Rewriter preview & dual-edition display\n";

$console = WP_Domain_Mapping_Admin_Shell_Console::get_instance();

$_POST = array( "wpdm_console_action" => "add_domain", "blog_id" => "1", "domain" => "root-try.wenpai.org", "active" => "1" );
ob_start();
$console->render_page( "domains" );
$out_main = (string) ob_get_clean();
$assert( false !== strpos( $out_main, "不能直接为主站点绑定" ) && null === dm_get_domain_by_name( "root-try.wenpai.org" ), "add_domain POST rejects binding mapped domain to main site #1" );

$_POST = array( "wpdm_console_action" => "add_domain", "blog_id" => "9999", "domain" => "ghost.wenpai.org", "active" => "1" );
ob_start();
$console->render_page( "domains" );
$out_ghost = (string) ob_get_clean();
$assert( false !== strpos( $out_ghost, "不存在或已被删除" ) && null === dm_get_domain_by_name( "ghost.wenpai.org" ), "add_domain POST rejects non-existent blog #9999" );

$_POST = array( "wpdm_console_action" => "set_primary", "blog_id" => "3", "domain" => "store.custom-shop.io" );
ob_start();
$console->render_page( "domains" );
$out_idor = (string) ob_get_clean();
$row_own  = dm_get_domain_by_name( "store.custom-shop.io" );
$assert( false !== strpos( $out_idor, "不属于该站点" ) && is_object( $row_own ) && 2 === (int) $row_own->blog_id, "set_primary POST blocks cross-blog domain ownership takeover" );

update_site_option( "dm_cname", "edge.wenpai.org" );
$_POST = array( "wpdm_console_action" => "save_settings", "ipaddress" => "203.0.113.10", "cname" => "https://bad.host/path" );
ob_start();
$console->render_page( "settings" );
$out_cname = (string) ob_get_clean();
$assert( false !== strpos( $out_cname, "CNAME 域名格式无效" ) && "edge.wenpai.org" === get_site_option( "dm_cname" ), "save_settings POST rejects invalid CNAME and preserves prior valid value" );
delete_site_option( "dm_cname" );

$_POST = array(
	"wpdm_console_action"    => "batch_rewrite",
	"rewrite_mode"           => "preview",
	"old_suffix"             => "oldbrand.net",
	"new_suffix"             => "newbrand.com",
	"target_scheme"          => "https",
	"include_subdomains"     => "1",
	"rewrite_mapped_domains" => "1",
);
ob_start();
$console->render_page( "tools" );
$rw_html = (string) ob_get_clean();
$_POST   = array();
$assert(
	false !== strpos( $rw_html, "最近一次差异预览结果" )
	&& false !== strpos( $rw_html, "shop.oldbrand.net" )
	&& false !== strpos( $rw_html, "shop.newbrand.com" )
	&& false !== strpos( $rw_html, "待更新" )
	&& false !== strpos( $rw_html, "value=\"oldbrand.net\"" ),
	"Batch URL Rewriter dry-run preview renders diff table and preserves submitted form inputs"
);

$GLOBALS["wpdm_test_state"]["filters"]["wenpai_plugin_display"]     = array();
$GLOBALS["wpdm_test_state"]["filters"]["wpmultisite_brand_context"] = array();
add_filter( "wpmultisite_brand_context", static fn(): array => array( "commercial" => true ), 10, 1 );
$disp_comm = $console->resolve_display();
$assert( "薇晓朵站群域名绑定" === $disp_comm["name"] && true === $disp_comm["commercial"], "resolve_display() switches to 薇晓朵站群域名绑定 in commercial edition" );

add_filter( "wenpai_plugin_display", static fn(): array => array( "brand" => "自有品牌域名", "hide_links" => true ), 20, 2 );
$disp_brand_only = $console->resolve_display();
$assert( "自有品牌域名" === $disp_brand_only["name"] && true === $disp_brand_only["hide_vendor_links"], "resolve_display() honors brand-only white-label filter and hide_links" );
$GLOBALS["wpdm_test_state"]["filters"]["wenpai_plugin_display"]     = array();
$GLOBALS["wpdm_test_state"]["filters"]["wpmultisite_brand_context"] = array();

/* ==========================================================================
 * 5. Dashboard widget honesty, CSS tokens & health batch hygiene
 * ========================================================================== */
echo "5. Dashboard widget accuracy, zero raw hex & health batch hygiene\n";

delete_site_option( "dm_domain_health_results" );
ob_start();
WP_Domain_Mapping_Dashboard_Widgets::render_network_widget();
$w_html = (string) ob_get_clean();
$assert(
	false !== strpos( $w_html, "待执行首次健康检查" )
	&& false === strpos( $w_html, "解析与证书稳定" ),
	"Network Dashboard widget never falsely reports healthy when domains are unchecked"
);
$assert(
	false === strpos( $w_html, "#0a8754" )
	&& false === strpos( $w_html, "#b4690e" )
	&& false === strpos( $w_html, "#c92a2a" )
	&& false !== strpos( $w_html, "var(--wenpai-ink)" )
	&& false !== strpos( $w_html, "data-wenpai-art=\"1\"" ),
	"Network Dashboard widget radial SVG uses --wenpai-* CSS tokens and data-wenpai-art"
);

$hb_src = (string) file_get_contents( dirname( __DIR__ ) . "/includes/trait-tools-health-batch.php" );
$assert(
	false === strpos( $hb_src, "\x27number\x27 => 0" )
	&& false === strpos( $hb_src, "error_log(" ),
	"trait-tools-health-batch.php eliminates unbounded get_sites(number=>0) and raw error_log()"
);

$un_src = (string) file_get_contents( dirname( __DIR__ ) . "/uninstall.php" );
$assert(
	false !== strpos( $un_src, "wpdm_confirm_" )
	&& false !== strpos( $un_src, "dm_detected_ip_" )
	&& false !== strpos( $un_src, "wpdm_site_names_cache_" ),
	"uninstall.php cleans wpdm_confirm_, dm_detected_ip_, and wpdm_site_names_cache_ leftovers"
);

// 6. Subprocess test: sunrise.php honors SSO shared_cookie_domain on dot boundary.
$sunrise_probe = "define(\"MULTISITE\", true); require " . var_export( __DIR__ . "/bootstrap-wp-mock.php", true ) . "; "
	. "\$GLOBALS[\"wpdb\"]->reset_fixtures(); "
	. "\$GLOBALS[\"wpdb\"]->domains_rows[] = (object) array(\"id\" => 99, \"blog_id\" => 2, \"domain\" => \"shop.wenpai.org\", \"active\" => 1); "
	. "update_site_option(\"dm_sso_settings\", array(\"enabled\" => true, \"shared_cookie_domain\" => \"wenpai.org\")); "
	. "\$_SERVER[\"HTTP_HOST\"] = \"shop.wenpai.org\"; \$_SERVER[\"REQUEST_URI\"] = \"/\"; "
	. "require " . var_export( dirname( __DIR__ ) . "/sunrise.php", true ) . "; "
	. "echo defined(\"COOKIE_DOMAIN\") ? COOKIE_DOMAIN : \"UNSET\";";
$sunrise_out   = trim( (string) shell_exec( PHP_BINARY . " -r " . escapeshellarg( $sunrise_probe ) ) );
$assert( ".wenpai.org" === $sunrise_out, "sunrise.php applies .wenpai.org COOKIE_DOMAIN when SSO shared_cookie_domain matches" );

$sunrise_nonmatch = "define(\"MULTISITE\", true); require " . var_export( __DIR__ . "/bootstrap-wp-mock.php", true ) . "; "
	. "\$GLOBALS[\"wpdb\"]->reset_fixtures(); "
	. "update_site_option(\"dm_sso_settings\", array(\"enabled\" => true, \"shared_cookie_domain\" => \"wenpai.org\")); "
	. "\$_SERVER[\"HTTP_HOST\"] = \"store.custom-shop.io\"; \$_SERVER[\"REQUEST_URI\"] = \"/\"; "
	. "require " . var_export( dirname( __DIR__ ) . "/sunrise.php", true ) . "; "
	. "echo defined(\"COOKIE_DOMAIN\") ? COOKIE_DOMAIN : \"UNSET\";";
$sunrise_nm_out   = trim( (string) shell_exec( PHP_BINARY . " -r " . escapeshellarg( $sunrise_nonmatch ) ) );
$assert( "store.custom-shop.io" === $sunrise_nm_out, "sunrise.php keeps mapped host COOKIE_DOMAIN when host is outside shared_cookie_domain" );

if ( $failed > 0 ) {
	fwrite( STDERR, "\nFAILED: {$failed} / " . ( $passed + $failed ) . " assertions\n" );
	exit( 1 );
}

echo "\nPASS unit-full-audit-20261227 ({$passed}/{$passed} assertions)\n";
