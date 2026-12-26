<?php
/**
 * Wave 1 P0 & P1 regression unit tests for WP Domain Mapping.
 *
 * Covers:
 * 1. Remote login default-off, CSPRNG hash/tokens, back URL open-redirect guard, UTC TTL.
 * 2. Anti-SSRF health checks (no cURL/FOLLOWLOCATION), Checker::probe_https, IDOR blog_id lock.
 * 3. Targeted dm_clear_domain_cache() and removal of wp_cache_flush() from batch health checks.
 * 4. sunrise.php persistent object cache + negative cache, no SHOW TABLES LIKE, clone $mapped_blog,
 *    HTTP_HOST normalization, and v3 dm_site_admin_hosts resolution.
 * 5. Primary domain UPDATE SQL fix (no invalid NOT LIKE array).
 * 6. Network dashboard widget dm_table_exists('domains') non-zero counts.
 * 7. Subsite handle_user_domain_actions() capability + dm_user_settings guard & nonce-first ordering.
 * 8. Hub ("主控") enqueue_admin_assets screen matching, pagination DivisionByZero guard, dead-code removal.
 *
 * @package WP_Domain_Mapping
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap-wp-mock.php';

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

/* ==========================================================================
 * 1. Sunrise.php: cache, negative cache, no SHOW TABLES, clone, v3 admin_host
 * ========================================================================== */
echo "1. Sunrise.php cache, negative cache, clone, HTTP_HOST normalization & v3 admin_host\n";

class WPDM_Sunrise_Spy_WPDB extends WPDM_Mock_WPDB {
	/** @var string[] */
	public $queries = array();

	public function get_var( $query ) {
		$this->queries[] = (string) $query;
		return parent::get_var( $query );
	}

	public function get_row( $query ) {
		$this->queries[] = (string) $query;
		if ( false !== stripos( (string) $query, 'COUNT(*) AS total' ) ) {
			$total     = count( $this->domains_rows );
			$primaries = 0;
			$blogs     = array();
			foreach ( $this->domains_rows as $r ) {
				if ( ! empty( $r->active ) ) {
					++$primaries;
				}
				$blogs[ (int) $r->blog_id ] = true;
			}
			return (object) array(
				'total'     => $total,
				'primaries' => $primaries,
				'sites'     => count( $blogs ),
			);
		}
		return parent::get_row( $query );
	}

	public function get_results( $query ) {
		if ( false !== stripos( (string) $query, 'ORDER BY id DESC LIMIT 4' ) || false !== stripos( (string) $query, 'ORDER BY active DESC, id DESC LIMIT 50' ) ) {
			return array_values( $this->domains_rows );
		}
		return parent::get_results( $query );
	}
}

$spy = new WPDM_Sunrise_Spy_WPDB();
$spy->reset_fixtures();
// Give blog #2 a non-root original path to test clone preservation of DM_ORIGINAL_PATH.
$spy->blogs_rows[2]->path = '/subpath/';
$GLOBALS['wpdb']          = $spy;

define( 'MULTISITE', true );
define( 'SUNRISE', 'on' );

// 1a. Mapped host with uppercase + port -> normalizes, resolves blog #2, clones $mapped_blog.
$_SERVER['HTTP_HOST']    = 'Store.Custom-Shop.IO:8443';
$_SERVER['REQUEST_URI']  = '/products';
$GLOBALS['current_blog'] = null;
$GLOBALS['current_site'] = (object) array( 'id' => 1, 'domain' => 'network.oldbrand.net', 'path' => '/', 'blog_id' => 1 );

require dirname( __DIR__ ) . '/sunrise.php';

$show_tables_hits = array_filter(
	$spy->queries,
	static function ( string $q ): bool {
		return false !== stripos( $q, 'SHOW TABLES LIKE' );
	}
);
$assert( empty( $show_tables_hits ), 'sunrise.php executes zero SHOW TABLES LIKE queries' );
$assert( is_object( $GLOBALS['current_blog'] ) && 2 === (int) $GLOBALS['current_blog']->blog_id, 'sunrise.php normalizes Store.Custom-Shop.IO:8443 to blog #2' );
$assert( '/' === $GLOBALS['current_blog']->path, 'sunrise.php rewrites $current_blog->path to / for mapped subpath blog' );
$assert( defined( 'DM_ORIGINAL_PATH' ) && '/subpath/' === DM_ORIGINAL_PATH, 'sunrise.php clones $mapped_blog so DM_ORIGINAL_PATH preserves /subpath/' );
$assert( 2 === wp_cache_get( 'dm_host_store.custom-shop.io', 'domain_mapping' ), 'sunrise.php caches positive mapping in dm_host_<domain>' );

// 1b. Second lookup for cached host issues zero domain_mapping SELECT queries.
$spy->queries            = array();
$_SERVER['HTTP_HOST']    = 'store.custom-shop.io';
$GLOBALS['current_blog'] = null;
require dirname( __DIR__ ) . '/sunrise.php';
$dm_selects = array_filter(
	$spy->queries,
	static function ( string $q ): bool {
		return false !== stripos( $q, 'FROM wp_domain_mapping' );
	}
);
$assert( empty( $dm_selects ), 'sunrise.php serves cached host without querying wp_domain_mapping' );
$assert( is_object( $GLOBALS['current_blog'] ) && 2 === (int) $GLOBALS['current_blog']->blog_id, 'sunrise.php resolves blog #2 from object cache' );

// 1c. Unmapped host stores negative cache ('none') and avoids DB query on second hit.
$spy->queries            = array();
$_SERVER['HTTP_HOST']    = 'unmapped.example.org';
$GLOBALS['current_blog'] = null;
require dirname( __DIR__ ) . '/sunrise.php';
$assert( 'none' === wp_cache_get( 'dm_host_unmapped.example.org', 'domain_mapping' ), 'sunrise.php sets negative cache for unmapped domain' );
$assert( null === $GLOBALS['current_blog'], 'sunrise.php leaves current_blog null for unmapped domain' );

$spy->queries = array();
require dirname( __DIR__ ) . '/sunrise.php';
$assert( empty( $spy->queries ), 'sunrise.php serves negative cache with zero DB queries' );

// 1d. v3 dual-host dm_site_admin_hosts resolution in sunrise.php.
update_site_option( 'dm_site_admin_hosts', array( 3 => 'admin-docs.example.com' ) );
$spy->queries            = array();
$_SERVER['HTTP_HOST']    = 'ADMIN-DOCS.example.com:443';
$GLOBALS['current_blog'] = null;
require dirname( __DIR__ ) . '/sunrise.php';
$assert( is_object( $GLOBALS['current_blog'] ) && 3 === (int) $GLOBALS['current_blog']->blog_id, 'sunrise.php resolves v3 dm_site_admin_hosts host to blog #3' );
$assert( 3 === wp_cache_get( 'dm_host_admin-docs.example.com', 'domain_mapping' ), 'sunrise.php caches resolved v3 admin_host in dm_host_<domain>' );

// Load full plugin now.
require_once dirname( __DIR__ ) . '/wp-domain-mapping.php';

/* ==========================================================================
 * 2. Remote login default-off, CSPRNG tokens, open-redirect guard & UTC TTL
 * ========================================================================== */
echo "2. Remote login security hardening (default-off, CSPRNG, back URL, UTC)\n";
$core = WP_Domain_Mapping_Core::get_instance();
delete_site_option( 'dm_remote_login' );
$assert( false === $core->is_remote_login_enabled(), 'Remote login is disabled by default when option unset' );

update_site_option( 'dm_remote_login', 1 );
$assert( true === $core->is_remote_login_enabled(), 'Remote login activates only when dm_remote_login === 1' );
update_site_option( 'dm_remote_login', 0 );

delete_site_option( 'dm_hash' );
$hash = $core->get_hash();
$assert( is_string( $hash ) && 64 === strlen( $hash ) && ctype_xdigit( $hash ), 'Core::get_hash() generates 64-char hex CSPRNG token' );

$tok1 = $core->generate_secure_token();
$tok2 = $core->generate_secure_token();
$assert( 64 === strlen( $tok1 ) && ctype_xdigit( $tok1 ) && $tok1 !== $tok2, 'generate_secure_token() produces unique 64-char CSPRNG hex tokens' );

$assert(
	'https://store.custom-shop.io/checkout?step=2' === $core->validate_remote_login_back_url( 'https://store.custom-shop.io/checkout?step=2', 2 ),
	'validate_remote_login_back_url() accepts registered mapped domain for blog #2'
);
$assert(
	'https://shop.oldbrand.net/wp-admin/' === $core->validate_remote_login_back_url( 'https://shop.oldbrand.net/wp-admin/', 2 ),
	'validate_remote_login_back_url() accepts original blog domain for blog #2'
);
$assert(
	'https://admin-docs.example.com/wp-admin/' === $core->validate_remote_login_back_url( 'https://admin-docs.example.com/wp-admin/', 3 ),
	'validate_remote_login_back_url() accepts v3 admin_host for blog #3'
);
$assert(
	null === $core->validate_remote_login_back_url( 'https://evil.attacker.com/steal', 2 ),
	'validate_remote_login_back_url() blocks external attacker domain'
);
$assert(
	null === $core->validate_remote_login_back_url( 'https://store.custom-shop.io@evil.attacker.com/', 2 ),
	'validate_remote_login_back_url() blocks userinfo spoofing open redirect'
);
$assert(
	null === $core->validate_remote_login_back_url( 'https://docs.oldbrand.net/', 2 ),
	'validate_remote_login_back_url() blocks domain belonging to a different blog'
);
$assert(
	null === $core->validate_remote_login_back_url( 'javascript:alert(1)', 2 ),
	'validate_remote_login_back_url() blocks non-HTTP(S) scheme'
);

$now = 1800000000;
$assert( false === $core->is_login_token_expired( gmdate( 'Y-m-d H:i:s', $now - 60 ), $now ), 'UTC token 60s old is valid' );
$assert( true === $core->is_login_token_expired( gmdate( 'Y-m-d H:i:s', $now - 301 ), $now ), 'UTC token 301s old is expired' );

/* ==========================================================================
 * 3. Health check anti-SSRF & cross-site IDOR lock
 * ========================================================================== */
echo "3. Health check anti-SSRF and quick-health-check IDOR lock\n";
$tools = WP_Domain_Mapping_Tools::get_instance();

$https_called = false;
WP_Domain_Mapping_Checker::set_resolvers(
	static function ( string $domain ): array {
		if ( 'rebind.example.com' === $domain ) {
			return array( 'a_records' => array( '169.254.169.254' ), 'cname_records' => array() );
		}
		return array( 'a_records' => array( '93.184.216.34' ), 'cname_records' => array() );
	},
	static function ( string $domain ) use ( &$https_called ): array {
		$https_called = true;
		return array( 'reachable' => true, 'ssl_valid' => true, 'status_code' => 200, 'error' => null );
	}
);

$res_ip = $tools->check_domain_health( '169.254.169.254' );
$assert( false === $res_ip['accessible'] && 'ip_address_forbidden' === $res_ip['error'] && ! $https_called, 'check_domain_health() rejects cloud metadata IP literal without probing' );

$res_rebind = $tools->check_domain_health( 'rebind.example.com' );
$assert( false === $res_rebind['accessible'] && 'private_ip_blocked' === $res_rebind['error'] && ! $https_called, 'check_domain_health() blocks private/link-local DNS rebinding without probing HTTPS' );

$direct_probe = WP_Domain_Mapping_Checker::probe_https( 'rebind.example.com' );
$assert( false === $direct_probe['reachable'] && 'private_ip_blocked' === $direct_probe['error'] && ! $https_called, 'Checker::probe_https() enforces DNS public-IP check even when $dns_result omitted' );

update_site_option( 'dm_ipaddress', '93.184.216.34' );
$res_ok = $tools->check_domain_health( 'shop.valid-brand.com' );
$assert( true === $res_ok['accessible'] && true === $res_ok['ssl_valid'] && 'success' === $res_ok['dns_status'] && 200 === $res_ok['response_code'], 'check_domain_health() succeeds via Checker for valid public domain' );
WP_Domain_Mapping_Checker::reset_resolvers();

$includes_dir = dirname( __DIR__ ) . '/includes';
$curl_found   = false;
$flush_found  = false;
foreach ( glob( $includes_dir . '/*.php' ) as $php_file ) {
	$src = (string) file_get_contents( $php_file );
	if ( false !== strpos( $src, 'curl_init' ) || false !== strpos( $src, 'CURLOPT_FOLLOWLOCATION' ) ) {
		$curl_found = true;
	}
	if ( false !== strpos( $src, 'wp_cache_flush(' ) ) {
		$flush_found = true;
	}
}
$assert( ! $curl_found, 'Zero bare curl_init() or CURLOPT_FOLLOWLOCATION remain in includes/' );
$assert( ! $flush_found, 'Zero global wp_cache_flush() calls remain in includes/' );

// IDOR lock in resolve_quick_health_blog_id().
$admin                                           = WP_Domain_Mapping_Admin::get_instance();
$GLOBALS['wpdm_test_state']['current_blog_id']   = 2;
$GLOBALS['wpdm_test_state']['caps']['manage_network'] = false;
$GLOBALS['wpdm_test_state']['caps']['manage_network_options'] = false;
$assert( 2 === $admin->resolve_quick_health_blog_id( 3 ), 'Non-super-admin quick health check is locked to current blog #2 even when requesting blog #3' );

$GLOBALS['wpdm_test_state']['caps']['manage_network'] = true;
$GLOBALS['wpdm_test_state']['caps']['manage_network_options'] = true;
$assert( 3 === $admin->resolve_quick_health_blog_id( 3 ), 'Super admin can still run quick health check for requested blog #3' );

/* ==========================================================================
 * 4. Targeted dm_clear_domain_cache() does not flush unrelated blogs
 * ========================================================================== */
echo "4. Targeted dm_clear_domain_cache() invalidation\n";
wp_cache_set( 'dm_domains_2', array( (object) array( 'domain' => 'store.custom-shop.io' ) ), 'domain_mapping' );
wp_cache_set( 'dm_host_store.custom-shop.io', 2, 'domain_mapping' );
wp_cache_set( 'dm_domains_3', array( (object) array( 'domain' => 'other.example.com' ) ), 'domain_mapping' );
wp_cache_set( 'dm_host_other.example.com', 3, 'domain_mapping' );

dm_clear_domain_cache( 2 );
$assert( false === wp_cache_get( 'dm_domains_2', 'domain_mapping' ), 'dm_clear_domain_cache(2) invalidates dm_domains_2' );
$assert( false === wp_cache_get( 'dm_host_store.custom-shop.io', 'domain_mapping' ), 'dm_clear_domain_cache(2) invalidates dm_host_store.custom-shop.io' );
$assert( false !== wp_cache_get( 'dm_domains_3', 'domain_mapping' ), 'dm_clear_domain_cache(2) preserves unrelated blog #3 dm_domains_3' );
$assert( 3 === wp_cache_get( 'dm_host_other.example.com', 'domain_mapping' ), 'dm_clear_domain_cache(2) preserves unrelated blog #3 dm_host_other.example.com' );

/* ==========================================================================
 * 5. Primary domain SQL fix & Network Dashboard widget non-zero counts
 * ========================================================================== */
echo "5. Primary domain SQL fix & Network Dashboard widget\n";
$actions_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/trait-admin-actions.php' );
$assert( false === strpos( $actions_src, 'NOT LIKE' ), 'trait-admin-actions.php contains zero invalid NOT LIKE array updates' );
$assert( false !== strpos( $actions_src, 'SET active = 0 WHERE blog_id = %d AND domain != %s' ), 'trait-admin-actions.php uses prepared UPDATE ... WHERE blog_id = %d AND domain != %s' );

ob_start();
WP_Domain_Mapping_Dashboard_Widgets::render_network_widget();
$widget_html = (string) ob_get_clean();
$assert( false !== strpos( $widget_html, '共 2 个域名' ), 'Network dashboard widget displays real mapped domain count (2, not 0)' );
$assert( false !== strpos( $widget_html, 'store.custom-shop.io' ), 'Network dashboard widget lists mapped domain store.custom-shop.io' );

/* ==========================================================================
 * 6. Subsite user actions guard, Hub screen matching, pagination & dead code
 * ========================================================================== */
echo "6. User action guards, Hub screen matching, pagination & dead code cleanup\n";
$GLOBALS['wpdm_test_state']['caps']['manage_options'] = false;
update_site_option( 'dm_user_settings', 1 );
$assert( false === $admin->can_manage_user_domains(), 'can_manage_user_domains() denies users without manage_options' );

$GLOBALS['wpdm_test_state']['caps']['manage_options'] = true;
update_site_option( 'dm_user_settings', 0 );
$assert( false === $admin->can_manage_user_domains(), 'can_manage_user_domains() denies when dm_user_settings is disabled' );

update_site_option( 'dm_user_settings', 1 );
$assert( true === $admin->can_manage_user_domains(), 'can_manage_user_domains() allows manage_options when dm_user_settings enabled' );

$assert( true === $admin->is_plugin_admin_screen( 'sites_page_domains' ), 'Matches native sites_page_domains' );
$assert( true === $admin->is_plugin_admin_screen( 'settings_page_domain-mapping' ), 'Matches native settings_page_domain-mapping' );
$assert( true === $admin->is_plugin_admin_screen( 'tools_page_domainmapping' ), 'Matches native tools_page_domainmapping' );
$assert( true === $admin->is_plugin_admin_screen( '%e4%b8%bb%e6%8e%a7_page_domains' ), 'Matches Hub ("主控") encoded domains screen hook' );
$assert( true === $admin->is_plugin_admin_screen( 'wpmultisite_page_domain-mapping' ), 'Matches Hub custom parent domain-mapping hook' );
$assert( false === $admin->is_plugin_admin_screen( 'options-general.php' ), 'Rejects unrelated admin screen hook' );

$core_tabs_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/trait-admin-console-tabs-core.php' );
$assert( 2 === substr_count( $core_tabs_src, 'max( 1, min( 200, absint(' ), 'trait-admin-console-tabs-core.php clamps both per_page and logs_per_page to [1, 200]' );

$dead_files = array(
	'admin/templates.php',
	'admin/domains-page.php',
	'admin/logs-table.php',
	'includes/class-health.php',
	'includes/class-importer.php',
	'admin/settings-page.php',
	'includes/admin-ui.php',
	'includes/class-site-id.php',
);
foreach ( $dead_files as $df ) {
	$assert( ! file_exists( dirname( __DIR__ ) . '/' . $df ), "Dead code file removed: {$df}" );
}

echo "\n";
if ( $failed > 0 ) {
	echo "FAIL unit-wave1-p0-regressions ({$passed} passed, {$failed} failed)\n";
	exit( 1 );
}
echo "PASS unit-wave1-p0-regressions ({$passed}/{$passed} assertions)\n";
