<?php
/**
 * Offline unit tests for WP Domain Mapping v3.0 (G-WPMU-08).
 *
 * Covers:
 *  1. Brand headers, absence of mcp-adapter requirement, and sunrise.php backward compatibility.
 *  2. Domain Checker RFC validation, IP/internal blocking, conflict detection, and stubbed DNS/HTTPS probes.
 *  3. Public/Admin dual-host routing decisions, open-redirect sanitization, and URL filter rewriting.
 *  4. Batch URL Rewriter mandatory dry-run, dot-boundary matching, conflict isolation, snapshots, and rollback.
 *  5. 5 dual-channel wpmu/* Abilities (Core Abilities API + wpbee_connect_external_tools),
 *     Super Admin permission gate, Protected Blogs Lock, and two-phase HMAC confirm gate.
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

/* ==========================================================================
 * 1. Sunrise.php backward compatibility & v3.0 plugin metadata headers
 * ========================================================================== */
echo "1. Sunrise backward compatibility & v3.0 headers\n";
define( 'MULTISITE', true );
define( 'SUNRISE', 'on' );
$_SERVER['HTTP_HOST']   = 'store.custom-shop.io';
$_SERVER['REQUEST_URI'] = '/products/item-1';
$GLOBALS['current_blog'] = null;
$GLOBALS['current_site'] = (object) array( 'id' => 1, 'domain' => 'network.oldbrand.net', 'path' => '/', 'blog_id' => 1 );

require dirname( __DIR__ ) . '/sunrise.php';

$assert( defined( 'SUNRISE_LOADED' ) && SUNRISE_LOADED === true, 'sunrise.php defines SUNRISE_LOADED' );
$assert( defined( 'DOMAIN_MAPPING' ) && 1 === DOMAIN_MAPPING, 'sunrise.php defines DOMAIN_MAPPING=1' );
$assert( defined( 'MAPPED_DOMAIN' ) && MAPPED_DOMAIN === true, 'sunrise.php resolves existing mapped domain' );
$assert( is_object( $GLOBALS['current_blog'] ) && 2 === (int) $GLOBALS['current_blog']->blog_id, 'sunrise.php maps store.custom-shop.io to blog #2' );
$assert( 'shop.oldbrand.net' === ( $GLOBALS['dm_domain']['original'] ?? '' ), 'sunrise.php records original blog domain in $GLOBALS[dm_domain]' );

require_once dirname( __DIR__ ) . '/wp-domain-mapping.php';
do_action( 'plugins_loaded' );

$main_src = (string) file_get_contents( dirname( __DIR__ ) . '/wp-domain-mapping.php' );
$assert( '3.0.0' === WP_DOMAIN_MAPPING_VERSION, 'WP_DOMAIN_MAPPING_VERSION updated to 3.0.0' );
$assert( false !== strpos( $main_src, 'Plugin URI: https://wpmultisite.com/plugins/wp-domain-mapping/' ), 'Plugin URI points to wpmultisite.com' );
$assert( false !== strpos( $main_src, 'Author: 文派开源' ), 'Author aligned to 文派开源' );
$assert( false !== strpos( $main_src, 'Author URI: https://wpcy.com' ), 'Author URI aligned to https://wpcy.com' );
$assert( false !== strpos( $main_src, 'Update URI: https://updates.wenpai.net' ), 'Update URI points to updates.wenpai.net' );
$assert( false !== strpos( $main_src, 'Requires at least: 6.7' ) && false !== strpos( $main_src, 'Tested up to: 7.2' ), 'Requires at least 6.7 and Tested up to 7.2 declared' );
$assert( false === stripos( $main_src, 'Requires Plugins' ) && false === stripos( $main_src, 'mcp-adapter' ), 'Does not declare Requires Plugins: mcp-adapter' );

/* ==========================================================================
 * 2. Domain Checker: RFC syntax, IP/internal blocking, conflicts & stubbed DNS/TLS
 * ========================================================================== */
echo "2. Domain Checker validation, conflicts, and offline DNS/HTTPS stubs\n";
$ok_host = WP_Domain_Mapping_Checker::validate_bindable_host( 'https://Brand-Store.Example.org/' );
$assert( $ok_host['valid'] && 'brand-store.example.org' === $ok_host['domain'], 'Valid domain with HTTPS scheme normalized cleanly' );

$puny = WP_Domain_Mapping_Checker::validate_bindable_host( 'shop.xn--fiqs8s' );
$assert( $puny['valid'] && 'shop.xn--fiqs8s' === $puny['domain'], 'Valid Punycode TLD accepted' );

foreach ( array(
	'127.0.0.1'             => 'ip_address_forbidden',
	'192.168.1.25'          => 'ip_address_forbidden',
	'[::1]'                 => 'ip_address_forbidden',
	'shop.brand.com:8443'   => 'port_or_ipv6_forbidden',
	'localhost'             => 'internal_host_forbidden',
	'portal.local'          => 'internal_host_forbidden',
	'api.internal'          => 'internal_host_forbidden',
	'printer.home.arpa'     => 'internal_host_forbidden',
	'ftp://shop.brand.com'  => 'invalid_scheme',
	'shop.brand.com/admin'  => 'path_or_userinfo_forbidden',
	'-bad.brand.com'        => 'invalid_domain_syntax',
) as $bad_input => $expected_code ) {
	$res = WP_Domain_Mapping_Checker::validate_bindable_host( $bad_input );
	$assert( false === $res['valid'] && $expected_code === $res['error_code'], "Rejects illegal host '{$bad_input}' with {$expected_code}" );
}

$conf_mapped = WP_Domain_Mapping_Checker::check_conflict( 'store.custom-shop.io', 3 );
$assert( $conf_mapped['has_conflict'] && 2 === $conf_mapped['owner_blog_id'] && 'mapped_domain' === $conf_mapped['source'], 'Detects mapped_domain conflict owned by blog #2' );

$same_mapped = WP_Domain_Mapping_Checker::check_conflict( 'store.custom-shop.io', 2 );
$assert( ! $same_mapped['has_conflict'] && $same_mapped['same_blog'], 'Allows same-blog ownership when exclude_blog_id=2' );

$conf_native = WP_Domain_Mapping_Checker::check_conflict( 'docs.oldbrand.net', 2 );
$assert( $conf_native['has_conflict'] && 3 === $conf_native['owner_blog_id'] && 'native_blog_domain' === $conf_native['source'], 'Detects native wp_blogs domain conflict' );

update_site_option( 'dm_cname', 'edge.wpmultisite.net' );
WP_Domain_Mapping_Checker::set_resolvers(
	static function ( string $domain ): array {
		if ( 'rebind.attacker.org' === $domain ) {
			return array( 'a_records' => array( '10.0.0.8' ), 'cname_records' => array() );
		}
		return array( 'a_records' => array( '203.0.113.20' ), 'cname_records' => array( 'edge.wpmultisite.net.' ) );
	},
	static function ( string $domain ): array {
		return array( 'reachable' => true, 'ssl_valid' => true, 'status_code' => 200 );
	}
);

$pre_ok = WP_Domain_Mapping_Checker::check( 'fresh.client-shop.com', array( 'blog_id' => 3, 'check_dns' => true, 'check_https' => true ) );
$assert( $pre_ok['ready_to_bind'] && true === $pre_ok['dns']['matches_target'] && $pre_ok['https']['ssl_valid'] && $pre_ok['sunrise']['ready'], 'Stubbed DNS CNAME + HTTPS + sunrise precheck passes offline' );

$pre_rebind = WP_Domain_Mapping_Checker::check( 'rebind.attacker.org', array( 'blog_id' => 3, 'check_dns' => true, 'check_https' => true ) );
$assert( ! $pre_rebind['ready_to_bind'] && $pre_rebind['dns']['has_private_ip'] && 'private_ip_blocked' === $pre_rebind['https']['error'], 'Blocks DNS-rebinding private IP before HTTPS probe' );

/* ==========================================================================
 * 3. Public / Admin Dual-Host Routing Strategy
 * ========================================================================== */
echo "3. Public/Admin dual-host routing strategy\n";
$legacy_dec = WP_Domain_Mapping_Dual_Host::evaluate_request(
	array( 'blog_id' => 2, 'request_host' => 'store.custom-shop.io', 'request_uri' => '/wp-login.php', 'is_ssl' => true, 'is_main_site' => false )
);
$assert( 'pass' === $legacy_dec['action'] && 'dual_host_inactive' === $legacy_dec['reason'], 'Inactive dual-host policy leaves legacy routing untouched' );

$bad_ah = WP_Domain_Mapping_Dual_Host::set_site_admin_host( 2, '10.10.1.1' );
$assert( is_wp_error( $bad_ah ), 'Rejects IP literal as site admin_host' );

$saved_ah = WP_Domain_Mapping_Dual_Host::set_site_admin_host( 2, 'https://Admin-Shop.ICP-Verified.cn/' );
$assert( 'admin-shop.icp-verified.cn' === $saved_ah, 'Normalizes and stores per-site admin_host' );

$pub_login = WP_Domain_Mapping_Dual_Host::evaluate_request(
	array( 'blog_id' => 2, 'request_host' => 'store.custom-shop.io', 'request_uri' => '/wp-login.php?redirect_to=%2Fwp-admin%2F', 'is_ssl' => true, 'is_main_site' => false )
);
$assert(
	'redirect_to_admin_host' === $pub_login['action'] &&
	302 === $pub_login['status_code'] &&
	'https://admin-shop.icp-verified.cn/wp-login.php?redirect_to=%2Fwp-admin%2F' === $pub_login['target_url'],
	'Blocks wp-login.php on public_host and redirects to admin_host over HTTPS'
);

$open_redir = WP_Domain_Mapping_Dual_Host::evaluate_request(
	array( 'blog_id' => 2, 'request_host' => 'store.custom-shop.io', 'request_uri' => '//evil.org/wp-admin/index.php', 'is_ssl' => true, 'is_main_site' => false )
);
$assert( 0 === strpos( (string) $open_redir['target_url'], 'https://admin-shop.icp-verified.cn/' ), 'Sanitizes protocol-relative REQUEST_URI against open redirect' );

$on_admin = WP_Domain_Mapping_Dual_Host::evaluate_request(
	array( 'blog_id' => 2, 'request_host' => 'admin-shop.icp-verified.cn', 'request_uri' => '/wp-admin/edit.php', 'is_ssl' => true, 'is_main_site' => false )
);
$assert( 'pass' === $on_admin['action'] && 'on_admin_host' === $on_admin['reason'], 'Allows dashboard access directly on admin_host over HTTPS' );

$ajax_exempt = WP_Domain_Mapping_Dual_Host::evaluate_request(
	array( 'blog_id' => 2, 'request_host' => 'store.custom-shop.io', 'request_uri' => '/wp-admin/admin-ajax.php', 'is_ssl' => true, 'is_main_site' => false )
);
$assert( 'pass' === $ajax_exempt['action'] && 'exempt_endpoint' === $ajax_exempt['reason'], 'Exempts frontend admin-ajax.php on public_host' );

$admin_front = WP_Domain_Mapping_Dual_Host::evaluate_request(
	array( 'blog_id' => 2, 'request_host' => 'admin-shop.icp-verified.cn', 'request_uri' => '/catalog/oolong', 'is_ssl' => true, 'is_main_site' => false, 'permanent_redirect' => true )
);
$assert(
	'redirect_to_public_host' === $admin_front['action'] &&
	301 === $admin_front['status_code'] &&
	'https://store.custom-shop.io/catalog/oolong' === $admin_front['target_url'],
	'Redirects frontend traffic on admin_host to mapped public_host'
);

$dual_inst = WP_Domain_Mapping_Dual_Host::get_instance();
$assert(
	'https://admin-shop.icp-verified.cn/wp-admin/options.php' === $dual_inst->filter_admin_url( 'https://store.custom-shop.io/wp-admin/options.php', 'options.php', 2 ),
	'filter_admin_url rewrites host to site admin_host'
);

WP_Domain_Mapping_Dual_Host::update_network_policy( array( 'enabled' => true, 'network_admin_host' => 'site-{blog_id}.icp-hub.cn' ) );
$b3_hosts = WP_Domain_Mapping_Dual_Host::get_site_hosts( 3 );
$assert( $b3_hosts['dual_host_active'] && 'site-3.icp-hub.cn' === $b3_hosts['admin_host'], 'Network admin_host template {blog_id} expands for blog #3' );

/* ==========================================================================
 * 4. Batch URL Rewriter: mandatory dry_run, boundary match, snapshot & rollback
 * ========================================================================== */
echo "4. Batch URL Rewriter dry_run, snapshots, and rollback\n";
$dry_plan = WP_Domain_Mapping_URL_Rewriter::rewrite(
	array(
		'old_suffix'    => 'oldbrand.net',
		'new_suffix'    => 'newbrand.com',
		'target_scheme' => 'https',
	)
);
$assert( ! is_wp_error( $dry_plan ) && true === $dry_plan['dry_run'] && false === $dry_plan['executed'], 'Defaults strictly to dry_run=true when dry_run omitted' );
$assert( 2 === $dry_plan['matched_count'] && 0 === count( WP_Domain_Mapping_URL_Rewriter::get_snapshots() ), 'Matches blogs #2 and #3 (excludes main site #1 and lookalike myoldbrand.net #4) with zero DB writes' );
$assert( 'shop.oldbrand.net' === $GLOBALS['wpdb']->blogs_rows[2]->domain, 'Database untouched after dry_run preview' );

$ser_in  = serialize( array( 'url' => 'http://shop.oldbrand.net/hello', 'nested' => array( 'http://shop.oldbrand.net' ) ) );
$ser_out = WP_Domain_Mapping_URL_Rewriter::replace_serialized_safe( $ser_in, 'http://shop.oldbrand.net', 'https://shop.newbrand.com' );
$unser   = unserialize( $ser_out );
$assert( is_array( $unser ) && 'https://shop.newbrand.com/hello' === $unser['url'], 'Serialization-safe replacement preserves valid PHP serialized lengths' );

$exec_rw = WP_Domain_Mapping_URL_Rewriter::rewrite(
	array(
		'old_suffix'    => 'oldbrand.net',
		'new_suffix'    => 'newbrand.com',
		'target_scheme' => 'https',
		'dry_run'       => false,
	)
);
$assert( ! is_wp_error( $exec_rw ) && true === $exec_rw['executed'] && 2 === $exec_rw['updated_count'] && ! empty( $exec_rw['snapshot_id'] ), 'Executes batch rewrite when dry_run=false and records snapshot_id' );
$assert( 'shop.newbrand.com' === $GLOBALS['wpdb']->blogs_rows[2]->domain && 'https://shop.newbrand.com' === get_blog_option( 2, 'home' ), 'Blog #2 domain and HTTPS home option updated' );
$assert( 'myoldbrand.net' === $GLOBALS['wpdb']->blogs_rows[4]->domain, 'Lookalike domain myoldbrand.net untouched' );
$assert( null !== dm_get_domain_by_name( 'alias.newbrand.com' ), 'Mapped alias domain matching suffix rewritten to alias.newbrand.com' );

$rolled = WP_Domain_Mapping_URL_Rewriter::restore_snapshot( $exec_rw['snapshot_id'] );
$assert( ! is_wp_error( $rolled ) && 2 === $rolled['restored_count'], 'Restores snapshot across both rewritten blogs' );
$assert( 'shop.oldbrand.net' === $GLOBALS['wpdb']->blogs_rows[2]->domain && 'http://shop.oldbrand.net' === get_blog_option( 2, 'home' ) && null !== dm_get_domain_by_name( 'alias.oldbrand.net' ), 'Rollback restores original wp_blogs domain, HTTP option, and mapped alias' );

/* ==========================================================================
 * 5. 5 Dual-Channel wpmu/* Abilities: auth, Protected Blogs Lock & 2-phase confirm
 * ========================================================================== */
echo "5. 5 Dual-Channel wpmu/* Abilities auth and two-phase confirm gate\n";
do_action( 'wp_abilities_api_categories_init' );
do_action( 'wp_abilities_api_init' );
$core_abilities = wp_get_abilities();
$wpbee_tools    = apply_filters( 'wpbee_connect_external_tools', array() );

$expected_five = array(
	'wpmu/list-domains',
	'wpmu/check-domain',
	'wpmu/bind-domain',
	'wpmu/unbind-domain',
	'wpmu/batch-rewrite-urls',
);
foreach ( $expected_five as $tname ) {
	$assert(
		isset( $core_abilities[ $tname ] ) &&
		isset( $wpbee_tools[ $tname ] ) &&
		'wpmu' === $wpbee_tools[ $tname ]['category'] &&
		false === ( $wpbee_tools[ $tname ]['input_schema']['additionalProperties'] ?? true ),
		"Dual-registered {$tname} in Core Abilities API and wpbee_connect_external_tools with strict schema"
	);
}
$assert( true === $wpbee_tools['wpmu/list-domains']['annotations']['readonly'] && true === $wpbee_tools['wpmu/check-domain']['annotations']['readonly'], 'Read-only abilities annotated readonly=true' );
$assert(
	true === $wpbee_tools['wpmu/bind-domain']['annotations']['requires_confirm'] &&
	true === $wpbee_tools['wpmu/unbind-domain']['annotations']['requires_confirm'] &&
	true === $wpbee_tools['wpmu/batch-rewrite-urls']['annotations']['requires_confirm'],
	'All 3 mutating abilities annotated requires_confirm=true'
);

// Non-Super-Admin denied across all 5 tools.
$GLOBALS['wpdm_test_state']['caps']['manage_network_options'] = false;
foreach ( $expected_five as $tname ) {
	$perm = call_user_func( $wpbee_tools[ $tname ]['permission_callback'], array() );
	$assert( is_wp_error( $perm ) && 403 === ( $perm->get_error_data()['status'] ?? 0 ), "Denies non-Super-Admin on {$tname} with 403" );
}

// Single-site mode denied even if cap exists.
$GLOBALS['wpdm_test_state']['caps']['manage_network_options'] = true;
$GLOBALS['wpdm_test_state']['is_multisite']                   = false;
$single_perm = call_user_func( $wpbee_tools['wpmu/list-domains']['permission_callback'], array() );
$assert( is_wp_error( $single_perm ) && 'wpmu_multisite_required' === $single_perm->get_error_code(), 'Denies single-site invocation with 403' );

// Restore Super Admin on Multisite.
$GLOBALS['wpdm_test_state']['is_multisite'] = true;
foreach ( $expected_five as $tname ) {
	$assert( true === call_user_func( $wpbee_tools[ $tname ]['permission_callback'], array() ), "Grants strict true to Super Admin on {$tname}" );
}

// Read-only execution checks.
$list_res = call_user_func( $wpbee_tools['wpmu/list-domains']['execute_callback'], array( 'blog_id' => 2 ) );
$assert( 1 === count( $list_res['sites'] ) && 'admin-shop.icp-verified.cn' === $list_res['sites'][0]['admin_host'] && 'store.custom-shop.io' === $list_res['sites'][0]['primary_domain'], 'wpmu/list-domains returns mapped domains, primary flag, and admin_host' );

$chk_res = call_user_func( $wpbee_tools['wpmu/check-domain']['execute_callback'], array( 'domain' => 'brand3.client.io', 'blog_id' => 3, 'check_dns' => true, 'check_https' => true ) );
$assert( true === $chk_res['ready_to_bind'] && true === $chk_res['https']['ssl_valid'], 'wpmu/check-domain runs full precheck with injected stubs' );

// Protected blog lock & illegal domain rejection on wpmu/bind-domain.
update_site_option( 'wpbee_connect_protected_blogs', array( 1, 4 ) );
$prot_bind = call_user_func( $wpbee_tools['wpmu/bind-domain']['execute_callback'], array( 'blog_id' => 4, 'domain' => 'allowed.client.io' ) );
$assert( is_wp_error( $prot_bind ) && 'wpbee_connect_protected_blog' === $prot_bind->get_error_code(), 'wpmu/bind-domain enforces Protected Blogs Lock (403)' );

$ip_bind = call_user_func( $wpbee_tools['wpmu/bind-domain']['execute_callback'], array( 'blog_id' => 3, 'domain' => '192.168.0.10' ) );
$assert( is_wp_error( $ip_bind ) && 'wpmu_invalid_domain' === $ip_bind->get_error_code(), 'wpmu/bind-domain blocks private/IP literals' );

$conf_bind = call_user_func( $wpbee_tools['wpmu/bind-domain']['execute_callback'], array( 'blog_id' => 3, 'domain' => 'store.custom-shop.io' ) );
$assert( is_wp_error( $conf_bind ) && 'wpmu_domain_conflict' === $conf_bind->get_error_code(), 'wpmu/bind-domain blocks cross-blog domain conflict (409)' );

// Two-phase confirmation handshake on wpmu/bind-domain (plan -> tamper/mismatch/expire -> execute -> replay).
$now = 1796636000;
WP_Domain_Mapping_Abilities::set_clock( static function () use ( &$now ): int { return $now; } );

$bind_plan = call_user_func(
	$wpbee_tools['wpmu/bind-domain']['execute_callback'],
	array( 'blog_id' => 3, 'domain' => 'docs.wpmultisite.org', 'is_primary' => true, 'admin_host' => 'admin-docs.icp-verified.cn' )
);
$assert( 'plan_required' === ( $bind_plan['status'] ?? '' ) && ! empty( $bind_plan['confirm_token'] ) && null === dm_get_domain_by_name( 'docs.wpmultisite.org' ), 'wpmu/bind-domain returns plan_required with confirm_token and zero DB mutation' );

$tampered = call_user_func(
	$wpbee_tools['wpmu/bind-domain']['execute_callback'],
	array( 'blog_id' => 3, 'domain' => 'docs.wpmultisite.org', 'is_primary' => true, 'admin_host' => 'admin-docs.icp-verified.cn', 'dry_run' => false, 'confirm_token' => $bind_plan['confirm_token'] . 'tamper' )
);
$assert( is_wp_error( $tampered ) && 'wpbee_confirm_invalid_token' === $tampered->get_error_code(), 'Rejects tampered confirm_token signature (403)' );

$mismatch = call_user_func(
	$wpbee_tools['wpmu/bind-domain']['execute_callback'],
	array( 'blog_id' => 3, 'domain' => 'other.wpmultisite.org', 'is_primary' => true, 'admin_host' => 'admin-docs.icp-verified.cn', 'dry_run' => false, 'confirm_token' => $bind_plan['confirm_token'] )
);
$assert( is_wp_error( $mismatch ) && 'wpbee_confirm_payload_mismatch' === $mismatch->get_error_code(), 'Rejects confirm_token when payload domain changes (403)' );

$bind_done = call_user_func(
	$wpbee_tools['wpmu/bind-domain']['execute_callback'],
	array( 'blog_id' => 3, 'domain' => 'docs.wpmultisite.org', 'is_primary' => true, 'admin_host' => 'admin-docs.icp-verified.cn', 'dry_run' => false, 'confirm_token' => $bind_plan['confirm_token'] )
);
$assert( ! is_wp_error( $bind_done ) && 'completed' === $bind_done['status'] && 'docs.wpmultisite.org' === $bind_done['public_host'] && 'admin-docs.icp-verified.cn' === $bind_done['admin_host'], 'wpmu/bind-domain binds primary domain and admin_host after valid confirm_token' );

$bind_replay = call_user_func(
	$wpbee_tools['wpmu/bind-domain']['execute_callback'],
	array( 'blog_id' => 3, 'domain' => 'docs.wpmultisite.org', 'is_primary' => true, 'admin_host' => 'admin-docs.icp-verified.cn', 'dry_run' => false, 'confirm_token' => $bind_plan['confirm_token'] )
);
$assert( is_wp_error( $bind_replay ) && 'wpbee_confirm_replayed_token' === $bind_replay->get_error_code() && 409 === ( $bind_replay->get_error_data()['status'] ?? 0 ), 'Rejects replayed confirm_token with 409' );

// Expiry check (>600s) + unbind flow on wpmu/unbind-domain.
$unbind_plan_exp = call_user_func( $wpbee_tools['wpmu/unbind-domain']['execute_callback'], array( 'domain' => 'docs.wpmultisite.org', 'blog_id' => 3 ) );
$now            += 601;
$unbind_expired  = call_user_func(
	$wpbee_tools['wpmu/unbind-domain']['execute_callback'],
	array( 'domain' => 'docs.wpmultisite.org', 'blog_id' => 3, 'dry_run' => false, 'confirm_token' => $unbind_plan_exp['confirm_token'] )
);
$assert( is_wp_error( $unbind_expired ) && 'wpbee_confirm_expired_token' === $unbind_expired->get_error_code(), 'Rejects expired confirm_token after 10m TTL' );

$unbind_plan = call_user_func( $wpbee_tools['wpmu/unbind-domain']['execute_callback'], array( 'domain' => 'docs.wpmultisite.org', 'blog_id' => 3 ) );
$unbind_done = call_user_func(
	$wpbee_tools['wpmu/unbind-domain']['execute_callback'],
	array( 'domain' => 'docs.wpmultisite.org', 'blog_id' => 3, 'dry_run' => false, 'confirm_token' => $unbind_plan['confirm_token'] )
);
$assert( ! is_wp_error( $unbind_done ) && 'completed' === $unbind_done['status'] && 'docs.oldbrand.net' === $unbind_done['active_public_host'], 'wpmu/unbind-domain unbinds mapped domain and falls back to original_domain' );

// Two-phase wpmu/batch-rewrite-urls flow.
$batch_plan = call_user_func(
	$wpbee_tools['wpmu/batch-rewrite-urls']['execute_callback'],
	array( 'old_suffix' => 'oldbrand.net', 'new_suffix' => 'wpmultisite.net', 'target_scheme' => 'https' )
);
$assert( 'plan_required' === ( $batch_plan['status'] ?? '' ) && 2 === $batch_plan['matched_count'] && 'docs.oldbrand.net' === $GLOBALS['wpdb']->blogs_rows[3]->domain, 'wpmu/batch-rewrite-urls outputs per-site diff plan without mutating DB' );

$batch_done = call_user_func(
	$wpbee_tools['wpmu/batch-rewrite-urls']['execute_callback'],
	array( 'old_suffix' => 'oldbrand.net', 'new_suffix' => 'wpmultisite.net', 'target_scheme' => 'https', 'dry_run' => false, 'confirm_token' => $batch_plan['confirm_token'] )
);
$assert( ! is_wp_error( $batch_done ) && 'completed' === $batch_done['status'] && ! empty( $batch_done['snapshot_id'] ) && 'docs.wpmultisite.net' === $GLOBALS['wpdb']->blogs_rows[3]->domain, 'wpmu/batch-rewrite-urls saves snapshot and applies batch rewrite after confirmation' );

// Verify direct delegation to WPBEE_Connect_Confirm::gate() when loaded.
if ( ! class_exists( 'WPBEE_Connect_Confirm' ) ) {
	class WPBEE_Connect_Confirm {
		public static $calls = 0;
		public static function gate( string $tool, array $input, array $impact_summary = array(), ?int $ttl = null ) {
			self::$calls++;
			$dry = array_key_exists( 'dry_run', $input ) ? $input['dry_run'] : null;
			$tok = isset( $input['confirm_token'] ) ? (string) $input['confirm_token'] : '';
			if ( false !== $dry || '' === $tok ) {
				return array(
					'status'        => 'plan_required',
					'tool'          => $tool,
					'dry_run'       => true,
					'summary'       => $impact_summary,
					'confirm_token' => 'wpbee_delegated_tok_ok',
					'expires_in'    => 600,
				);
			}
			return 'wpbee_delegated_tok_ok' === $tok ? true : new WP_Error( 'wpbee_confirm_invalid_token', 'bad', array( 'status' => 403 ) );
		}
	}
}

$delegated_plan = call_user_func(
	$wpbee_tools['wpmu/bind-domain']['execute_callback'],
	array( 'blog_id' => 3, 'domain' => 'wpbee-bridged.wpmultisite.org' )
);
$assert( 1 === WPBEE_Connect_Confirm::$calls && 'wpbee_delegated_tok_ok' === ( $delegated_plan['confirm_token'] ?? '' ), 'Delegates confirm gate to WPBEE_Connect_Confirm::gate() when loaded' );

$delegated_exec = call_user_func(
	$wpbee_tools['wpmu/bind-domain']['execute_callback'],
	array( 'blog_id' => 3, 'domain' => 'wpbee-bridged.wpmultisite.org', 'dry_run' => false, 'confirm_token' => 'wpbee_delegated_tok_ok' )
);
$assert( 2 === WPBEE_Connect_Confirm::$calls && ! is_wp_error( $delegated_exec ) && 'completed' === ( $delegated_exec['status'] ?? '' ), 'Executes write when WPBEE_Connect_Confirm::gate() approves token' );

WP_Domain_Mapping_Abilities::set_clock( null );
WP_Domain_Mapping_Checker::reset_resolvers();

require __DIR__ . '/test-v3-cross-domain-sso.php';

if ( $failed > 0 ) {
	fwrite( STDERR, "\nFAILED: {$failed} / " . ( $passed + $failed ) . " assertions\n" );
	exit( 1 );
}

echo "\nPASS unit-domain-mapping-v3 ({$passed}/{$passed} assertions)\n";
