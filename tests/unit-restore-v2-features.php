<?php
/**
 * Regression tests for restoring all v2 mature features inside the 4.0 Wenpai Admin Shell.
 *
 * Covers all 7 tabs (default overview + 6 tabs), subnav views, restored backend wiring, COOKIE_DOMAIN check,
 * table init action, ecosystem plugins (`wpicp`, `wp-china-yes`, `wpbee`, `feimail-smtp`),
 * per-action AJAX nonces, and <= 500L modular file budget.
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

$GLOBALS['wpdm_test_state']['is_admin'] = true;

if ( ! function_exists( 'network_admin_url' ) ) {
	function network_admin_url( $path = '' ) {
		return 'https://network.oldbrand.net/wp-admin/network/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		return (object) array( 'ID' => (int) $user_id, 'user_login' => 'netadmin' . (int) $user_id );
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
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
		$html = '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="mock-nonce-' . esc_attr( (string) $action ) . '" />';
		if ( $display ) {
			echo $html;
		}
		return $html;
	}
}
if ( ! function_exists( 'check_admin_referer' ) ) {
	function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
		return true;
	}
}
if ( ! function_exists( 'did_action' ) ) {
	function did_action( $hook ) {
		return ! empty( $GLOBALS['wpdm_did_actions'][ $hook ] ) ? (int) $GLOBALS['wpdm_did_actions'][ $hook ] : 0;
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook ) {
		return 1;
	}
}
if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
	function wp_kses_allowed_html( $context = '' ) {
		return array();
	}
}
if ( ! function_exists( 'wp_kses' ) ) {
	function wp_kses( $string, $allowed_html = array() ) {
		return (string) $string;
	}
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $data ) {
		return (string) $data;
	}
}
if ( ! function_exists( 'sanitize_html_class' ) ) {
	function sanitize_html_class( $class, $fallback = '' ) {
		$sanitized = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $class );
		return '' !== $sanitized ? $sanitized : (string) $fallback;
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
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default = false ) {
		return $GLOBALS['wpdm_test_state']['options'][ $option ] ?? $default;
	}
}

require_once dirname( __DIR__ ) . '/wp-domain-mapping.php';
do_action( 'plugins_loaded' );

class WPDM_Restore_Test_WPDB extends WPDM_Mock_WPDB {
	public function get_var( $query ) {
		$q = trim( (string) $query );
		if ( preg_match( '/SELECT\s+COUNT\(\*\)\s+FROM\s+wp_domain_mapping_logs/i', $q ) ) {
			return (string) count( $this->logs_rows );
		}
		if ( preg_match( '/SELECT\s+COUNT\(\*\)\s+FROM\s+wp_domain_mapping(?:\s|$)/i', $q ) ) {
			return (string) count( $this->domains_rows );
		}
		return parent::get_var( $query );
	}

	public function get_results( $query ) {
		$q = trim( (string) $query );
		if ( false !== stripos( $q, 'FROM wp_domain_mapping_logs' ) ) {
			$out = array();
			foreach ( $this->logs_rows as $r ) {
				$obj = (object) $r;
				if ( ! isset( $obj->timestamp ) ) {
					$obj->timestamp = '2026-12-24 10:00:00';
				}
				$out[] = $obj;
			}
			return $out;
		}
		if ( preg_match( '/FROM\s+wp_domain_mapping(?:\s|$)/i', $q ) && false === stripos( $q, 'WHERE blog_id =' ) && false === stripos( $q, 'WHERE blog_id IN' ) ) {
			return array_values( array_map( static fn( $r ) => clone $r, $this->domains_rows ) );
		}
		return parent::get_results( $query );
	}

	public function get_col( $query ) {
		$q = trim( (string) $query );
		if ( preg_match( '/SELECT\s+DISTINCT\s+action\s+FROM\s+wp_domain_mapping_logs/i', $q ) ) {
			$acts = array();
			foreach ( $this->logs_rows as $r ) {
				$acts[ (string) ( $r['action'] ?? 'add' ) ] = true;
			}
			return array_keys( $acts );
		}
		return parent::get_col( $query );
	}
}

$GLOBALS['wpdb'] = new WPDM_Restore_Test_WPDB();

$console = WP_Domain_Mapping_Admin_Shell_Console::get_instance();
$GLOBALS['wpdm_test_state']['is_super_admin'] = true;

// Ensure tables exist and seed domain + log + health fixtures.
WP_Domain_Mapping_Core::get_instance()->create_tables( true );
dm_add_domain( 2, 'shop.custom-brand.io', 1 );
dm_save_health_result(
	'shop.custom-brand.io',
	array(
		'domain'        => 'shop.custom-brand.io',
		'dns_status'    => 'success',
		'ssl_valid'     => true,
		'ssl_expiry'    => '2027-06-30 00:00:00',
		'accessible'    => true,
		'response_code' => 200,
		'last_check'    => '2026-12-24 10:00:00',
	)
);

echo "1. Tab 1 (domains): list + logs subnav & full functionality\n";
$_GET = array( 'page' => 'domain-mapping', 'tab' => 'domains', 'section' => 'list' );
ob_start();
$console->render_page( 'domains' );
$html_dom_list = (string) ob_get_clean();
$assert( false !== strpos( $html_dom_list, 'wenpai-subnav' ), 'Tab 1 renders Wenpai_Admin_UI::subnav()' );
$assert( false !== strpos( $html_dom_list, 'dm-site-select' ) && false !== strpos( $html_dom_list, 'name="blog_id"' ), 'Tab 1 list renders site dropdown + blog_id input' );
$assert( false !== strpos( $html_dom_list, 'name="s"' ) && false !== strpos( $html_dom_list, 'name="active"' ), 'Tab 1 list renders keyword search and primary filter' );
$assert( false !== strpos( $html_dom_list, 'shop.custom-brand.io' ) && false !== strpos( $html_dom_list, 'data-wenpai-confirm' ), 'Tab 1 list displays mapped domain and 4.0 confirm gate' );

$_GET = array( 'page' => 'domain-mapping', 'tab' => 'domains', 'section' => 'logs' );
ob_start();
$console->render_page( 'domains' );
$html_dom_logs = (string) ob_get_clean();
$assert( false !== strpos( $html_dom_logs, 'log_action' ) && false !== strpos( $html_dom_logs, '操作时间' ), 'Tab 1 logs renders action filter and audit table columns' );
$assert( false !== strpos( $html_dom_logs, 'shop.custom-brand.io' ) && false !== strpos( $html_dom_logs, '新增' ), 'Tab 1 logs displays recorded add log entry' );

echo "2. Tab 2 (dns-health): health batch/cron settings + DNS CNAME/A guide\n";
update_site_option( 'dm_health_check_progress', array( 'total' => 10, 'processed' => 4, 'started' => '2026-12-24 10:00:00', 'issues' => array() ) );
$_GET = array( 'page' => 'domain-mapping', 'tab' => 'dns-health', 'section' => 'health' );
ob_start();
$console->render_page( 'dns-health' );
$html_health = (string) ob_get_clean();
$assert( false !== strpos( $html_health, 'data-dm-health-running="1"' ) && false !== strpos( $html_health, 'dm-stop-batch-health' ), 'Tab 2 health renders live batch progress bar and stop button' );
$assert( false !== strpos( $html_health, '2027-06-30' ) && false !== strpos( $html_health, 'HTTP 200' ), 'Tab 2 health displays SSL expiry date and HTTP status code' );
$assert( false !== strpos( $html_health, 'dm_health_settings_nonce' ) && false !== strpos( $html_health, 'health_check_interval' ) && false !== strpos( $html_health, 'health_notifications_enabled' ), 'Tab 2 health renders scheduled cron & alert settings form with nonce' );
delete_site_option( 'dm_health_check_progress' );

update_site_option( 'dm_health_check_interval', 'twicedaily' );
update_site_option( 'dm_health_check_enabled', true );
WP_Domain_Mapping_Tools::get_instance()->schedule_health_check();
$sched_meta = get_site_option( 'dm_health_check_scheduled', array() );
$hb_src     = (string) file_get_contents( dirname( __DIR__ ) . '/includes/trait-tools-health-batch.php' );
$assert(
	'scheduled' === ( $sched_meta['status'] ?? '' ) && false !== strpos( $hb_src, "get_site_option( 'dm_health_check_interval'" ),
	'schedule_health_check() honors dm_health_check_interval option and records scheduled status'
);

update_site_option( 'dm_cname', 'edge.wpmultisite.cn' );
update_site_option( 'dm_ipaddress', '' );
$_SERVER['SERVER_ADDR'] = '203.0.113.55';
$_GET = array( 'page' => 'domain-mapping', 'tab' => 'dns-health', 'section' => 'dns' );
ob_start();
$console->render_page( 'dns-health' );
$html_dns = (string) ob_get_clean();
$assert( false !== strpos( $html_dns, 'CNAME 方式（推荐）' ) && false !== strpos( $html_dns, 'edge.wpmultisite.cn' ), 'Tab 2 dns renders CNAME guide with configured dm_cname' );
$assert( false !== strpos( $html_dns, '203.0.113.55' ) && false !== strpos( $html_dns, 'dm-copy-btn' ), 'Tab 2 dns auto-detects server IP and provides one-click copy buttons' );
$assert( false !== strpos( $html_dns, '常见解析注意事项' ), 'Tab 2 dns renders Chinese DNS notes' );

echo "3. Tab 3 (dual-host): v3 policy, capsule switches, override removal & WPICP isolation note\n";
WP_Domain_Mapping_Dual_Host::set_site_admin_host( 2, 'admin.wenpai.org' );
$_GET = array( 'page' => 'domain-mapping', 'tab' => 'dual-host' );
ob_start();
$console->render_page( 'dual-host' );
$html_dh = (string) ob_get_clean();
$assert( false !== strpos( $html_dh, 'wenpai-switch' ) && false !== strpos( $html_dh, 'data-wenpai-depends-on="enabled"' ), 'Tab 3 dual-host renders capsule switches with progressive disclosure' );
$assert( false !== strpos( $html_dh, 'remove_site_admin_host' ) && false !== strpos( $html_dh, 'admin.wenpai.org' ), 'Tab 3 dual-host renders per-site override remove action' );
$assert( false !== strpos( $html_dh, '文派备案' ) && false !== strpos( $html_dh, '分站独立备案' ) && false !== strpos( $html_dh, 'simple-row' ), 'Tab 3 dual-host renders WPICP per-site ICP isolation note using left-aligned UI::row()' );
$_POST = array( 'wpdm_console_action' => 'remove_site_admin_host', 'site_blog_id' => '2', '_wpnonce' => 'mock' );
ob_start();
$console->render_page( 'dual-host' );
$html_dh_rm = (string) ob_get_clean();
$_POST = array();
$assert( false !== strpos( $html_dh_rm, '已移除站点 #2 的独立后台主机覆盖' ), 'POST remove_site_admin_host clears per-site override and renders ok notice' );

echo "4. Tab 4 (tools): rewriter + CSV import/export subnav\n";
$_GET = array( 'page' => 'domain-mapping', 'tab' => 'tools', 'section' => 'import-export' );
ob_start();
$console->render_page( 'tools' );
$html_ie = (string) ob_get_clean();
$assert( false !== strpos( $html_ie, 'domain_mapping_export_nonce' ) && false !== strpos( $html_ie, 'domain_mapping_import_nonce' ), 'Tab 4 import-export renders export and import forms with backend nonces' );
$assert( false !== strpos( $html_ie, 'dm-import-csv-form' ) && false !== strpos( $html_ie, '标准 CSV 列格式说明' ), 'Tab 4 import-export renders upload form and standard CSV format guide' );
$assert( false === strpos( $html_ie, '🍃' ), 'Tab 4 import-export contains zero Emoji' );

echo "5. Tab 5 (settings): general/env subnav, unlock_gate, self-check, table init & ecosystem plugins\n";
$assert( function_exists( 'dm_check_cookie_domain_status' ) && function_exists( 'dm_is_cookie_domain_safe' ), 'Restored dm_check_cookie_domain_status() & dm_is_cookie_domain_safe() helpers' );
$_GET = array( 'page' => 'domain-mapping', 'tab' => 'settings', 'section' => 'general' );
ob_start();
$console->render_page( 'settings' );
$html_set_gen = (string) ob_get_clean();
$assert( false !== strpos( $html_set_gen, 'wenpai-subnav' ) && false !== strpos( $html_set_gen, 'wenpai-switch' ), 'Tab 5 general renders subnav and 4.0 capsule switches' );
$assert( false !== strpos( $html_set_gen, 'wenpai-unlock-gate__body' ) && false !== strpos( $html_set_gen, '全网白标品牌定制与统一站点诊断汇总' ) && false === strpos( $html_set_gen, '文派叶子（WPCY.COM）' ), 'Tab 5 general renders unlock_gate title/desc with pure Chinese brand name' );
$assert( false === strpos( $html_set_gen, 'example.com' ), 'Tab 5 general contains zero example.com dummy placeholders' );

$_GET = array( 'page' => 'domain-mapping', 'tab' => 'settings', 'section' => 'env' );
ob_start();
$console->render_page( 'settings' );
$html_set = (string) ob_get_clean();
$assert( false !== strpos( $html_set, '安装环境自检' ) && false !== strpos( $html_set, 'value="init_tables"' ), 'Tab 5 env renders installation self-check and init_tables button' );
$assert( false !== strpos( $html_set, '跨域名登录配置' ) && false !== strpos( $html_set, '早期引导常量' ) && false !== strpos( $html_set, '定时巡检机制' ), 'Tab 5 env renders pure Chinese labels (跨域名登录配置, 早期引导常量, 定时巡检机制)' );
$assert( false === strpos( $html_set, '（domain_mapping）' ) && false === strpos( $html_set, '（SUNRISE_LOADED）' ) && false === strpos( $html_set, 'wp-config.php SUNRISE 常量' ), 'Tab 5 env removes all raw English constant/table parentheticals' );
$assert( false === strpos( $html_set, '底座' ) && false === strpos( $html_set, '社区配套' ) && false !== strpos( $html_set, '按需接入事务邮件服务，保障证书临期与域名异常告警稳定送达。' ), 'Tab 5 env contains zero buzzwords or unrelated community copy and sets explicit partner card subtitle' );
$assert( false === strpos( $html_set, '/home/' ) && false === strpos( $html_set, '/Users/' ), 'Tab 5 env never leaks host absolute filesystem paths' );
$assert( false !== strpos( $html_set, '文派备案' ) && false !== strpos( $html_set, '文派叶子' ) && false !== strpos( $html_set, '文派小蜜蜂' ), 'Tab 5 env renders affiliated_plugins() for wpicp, wp-china-yes, wpbee' );
$assert( false !== strpos( $html_set, '菲邮 SMTP' ), 'Tab 5 env renders partner_plugins_html() for feimail-smtp' );

// Verify init_tables POST action works cleanly.
$_POST = array( 'wpdm_console_action' => 'init_tables', '_wpnonce' => 'mock' );
ob_start();
$console->render_page( 'settings' );
$html_init = (string) ob_get_clean();
$_POST = array();
$assert( false !== strpos( $html_init, '3 张数据表已全部初始化完成' ), 'POST init_tables initializes all 3 tables and renders ok notice' );

echo "6. Modular file line budget (<= 500L) & per-action AJAX nonces\n";
$root_dir = dirname( __DIR__ );
$oversize = array();
foreach ( array( 'includes', 'admin' ) as $sub ) {
	foreach ( glob( $root_dir . '/' . $sub . '/*.php' ) ?: array() as $php_file ) {
		$lc = count( file( $php_file ) ?: array() );
		if ( $lc > 500 ) {
			$oversize[] = basename( $php_file ) . " ({$lc}L)";
		}
	}
}
$assert( empty( $oversize ), 'All PHP files in includes/ and admin/ stay <= 500 lines' . ( $oversize ? ' [oversize: ' . implode( ', ', $oversize ) . ']' : '' ) );

$adm_src = (string) file_get_contents( $root_dir . '/includes/class-admin.php' );
$assert(
	false !== strpos( $adm_src, "'dm_check_domain_health'" )
	&& false !== strpos( $adm_src, "'dm_check_domain_health_batch'" )
	&& false !== strpos( $adm_src, "'dm_stop_health_check'" )
	&& false !== strpos( $adm_src, "'domain_mapping_import'" ),
	'class-admin.php localizes dedicated per-action nonces matching backend handlers'
);

echo "7. Flagship 4.0 visual parity across all tabs & subnav views\n";
$parity_views = array(
	array( 'overview', '' ),
	array( 'domains', '' ),
	array( 'domains', 'logs' ),
	array( 'dns-health', '' ),
	array( 'dns-health', 'dns-guide' ),
	array( 'dual-host', '' ),
	array( 'tools', 'rewriter' ),
	array( 'tools', 'import-export' ),
	array( 'settings', 'general' ),
	array( 'settings', 'env' ),
	array( 'help', '' ),
);
$parity_html       = array();
$raw_cb_hits       = array();
$primary_head_hits = array();
$multi_primary     = array();
$narrow_measure    = array();
foreach ( $parity_views as $view ) {
	list( $v_tab, $v_sec ) = $view;
	$_GET = array( 'page' => 'domain-mapping', 'tab' => $v_tab );
	if ( '' !== $v_sec ) {
		$_GET['section'] = $v_sec;
	}
	ob_start();
	$console->render_page( $v_tab );
	$rendered = (string) ob_get_clean();
	$key = $v_tab . ( '' !== $v_sec ? ':' . $v_sec : '' );
	$parity_html[ $key ] = $rendered;

	if ( preg_match( '/<input[^>]*type=["\']checkbox["\'](?![^>]*role=["\']switch["\'])/i', $rendered ) ) {
		$raw_cb_hits[] = $key;
	}
	if ( 'help' !== $v_tab && false !== strpos( $rendered, 'page-head' ) ) {
		$primary_head_hits[] = $key;
	}
	$pri_cnt = substr_count( $rendered, 'btn-primary' );
	if ( $pri_cnt > 1 ) {
		$multi_primary[] = $key . '(' . $pri_cnt . ')';
	}
	if ( false === strpos( $rendered, 'wenpai-measure-wide' ) ) {
		$narrow_measure[] = $key;
	}
}
$assert( false !== strpos( $parity_html['domains'], 'wpmud-brand-mark' ) && false !== strpos( $parity_html['domains'], 'viewBox="46 46 244 246"' ), 'Topbar renders unified official WPMultisite circular brand mark SVG' );
$assert( empty( $primary_head_hits ), 'All 6 primary tabs omit redundant page_head bloat' . ( $primary_head_hits ? ' [' . implode( ', ', $primary_head_hits ) . ']' : '' ) );
$assert( false !== strpos( $parity_html['help'], 'page-head' ), 'Help tab retains clean page_head header' );
$assert( empty( $raw_cb_hits ), 'Zero raw native checkboxes across all 11 tab/section views' . ( $raw_cb_hits ? ' [' . implode( ', ', $raw_cb_hits ) . ']' : '' ) );
$assert( empty( $multi_primary ), 'Every screen has at most 1 btn-primary across all 11 views' . ( $multi_primary ? ' [' . implode( ', ', $multi_primary ) . ']' : '' ) );
$assert( empty( $narrow_measure ), 'Every tab & subnav view applies wenpai-measure-wide' . ( $narrow_measure ? ' [' . implode( ', ', $narrow_measure ) . ']' : '' ) );
$assert( false === strpos( $parity_html['dns-health'], 'wenpai-stat-hub' ) && false === strpos( $parity_html['dns-health'], 'WP-Cron' ) && false !== strpos( $parity_html['dns-health'], 'data-wenpai-when="#dm-hc-enabled"' ) && false !== strpos( $parity_html['dns-health'], 'data-wenpai-when="#dm-hc-notify"' ) && false === strpos( $parity_html['dns-health'], 'dm-form-grid' ), 'Secondary dns-health tab stays pure native table + UI::row() with data-wenpai-when and omits raw WP-Cron' );
$assert( false !== strpos( $parity_html['domains'], '目标子站' ) && false === strpos( $parity_html['domains'], 'dm-form-grid' ) && false !== strpos( $parity_html['domains'], 'card-foot start' ), 'Secondary domains tab add form uses single-column UI::row() left-label right-control and right-aligned card_foot' );
$assert( false !== strpos( $parity_html['domains:logs'], 'dm-logs-filter-bar' ) || false !== strpos( $parity_html['domains:logs'], 'class="empty"' ), 'Secondary domains logs uses single-row horizontal filter bar or standard empty_state when empty' );
$assert( false !== strpos( $parity_html['tools:rewriter'], 'card-foot start' ) && false === strpos( $parity_html['tools:rewriter'], 'dm-form-grid' ) && false !== strpos( $parity_html['tools:rewriter'], 'old.wenpai.org' ) && false === strpos( $parity_html['tools:rewriter'], '一键' ), 'Secondary rewriter tab uses single-col UI::row(), wenpai.org placeholders, standard empty_state, and zero 一键' );
$assert( false !== strpos( $parity_html['tools:import-export'], 'card-foot start' ) && false !== strpos( $parity_html['tools:import-export'], 'dm-file-input' ) && false === strpos( $parity_html['tools:import-export'], '包含表头列（' ) && false === strpos( $parity_html['tools:import-export'], 'field-help' ), 'Secondary import-export tab uses homogeneous UI::row() rows with ? tip and zero English header parens' );
$assert( false !== strpos( $parity_html['dual-host'], 'card-foot start' ) && false !== strpos( $parity_html['dual-host'], 'plugin-install.php?tab=wenpai' ) && false !== strpos( $parity_html['dual-host'], 'btn-ghost' ), 'Secondary dual-host tab uses card_foot for policy and D-51 single-row WPICP card with blue ghost action' );
$assert( false !== strpos( $parity_html['settings:general'], 'dm-row-input' ) && false !== strpos( $parity_html['settings:general'], 'card-foot start' ), 'Secondary settings tab renders IP/CNAME in UI::row() with right-aligned card_foot' );
$assert( false !== strpos( $parity_html['dns-health'], 'card-foot start' ), 'Secondary dns-health tab renders right-aligned card_foot for schedule settings' );
$assert( false === strpos( $parity_html['help'], '一键' ), 'Help tab contains zero 一键 marketing filler' );

// Default Overview tab visual craft + secondary tab purity assertions.
$_GET = array( 'page' => 'domain-mapping' );
ob_start();
$console->render_page();
$html_default = (string) ob_get_clean();
$assert(
	false !== strpos( $html_default, 'dm-vc-overview-hero' )
	&& false !== strpos( $html_default, 'dm-vc-radial' )
	&& false !== strpos( $html_default, 'width="72" height="72"' )
	&& false !== strpos( $html_default, 'data-wenpai-art="1"' )
	&& false !== strpos( $html_default, 'dm-vc-horizon-bar' )
	&& false !== strpos( $html_default, 'SSL 有效期分布' )
	&& false !== strpos( $html_default, '运行健康检查' )
	&& false !== strpos( $html_default, '重点关注与近期映射' )
	&& false !== strpos( $html_default, '新增域名映射' )
	&& false !== strpos( $html_default, '管理全部域名' ),
	'Default landing tab is Overview (概览) with 72px radial health ring, SSL expiry horizon bar, and priority mappings card'
);
$assert(
	false === strpos( $parity_html['domains'], 'dm-vc-topology' )
	&& false === strpos( $parity_html['domains'], 'dm-vc-ratio-bar' ),
	'Secondary domains tab removes topology strip completely'
);
$assert(
	false === strpos( $parity_html['dns-health'], 'dm-vc-health-banner' )
	&& false === strpos( $parity_html['dns-health'], 'dm-vc-radial' )
	&& false === strpos( $parity_html['dns-health'], 'dm-vc-horizon-bar' ),
	'Secondary dns-health tab relocates radial health ring and horizon bar to Overview'
);
$assert(
	false === strpos( $parity_html['dual-host'], 'dm-vc-dh-svg' )
	&& false === strpos( $parity_html['dual-host'], 'dm-vc-dh-diagram' )
	&& false === strpos( $parity_html['dual-host'], 'example.com' )
	&& false === strpos( $parity_html['dual-host'], '已关闭' ),
	'Secondary dual-host tab completely removes 6-box SVG flowchart and keeps clean copy'
);
$assert(
	! method_exists( 'WP_Domain_Mapping_Admin_Console_Visuals', 'render_dual_host_diagram_card' )
	&& ! method_exists( 'WP_Domain_Mapping_Admin_Console_Visuals', 'domains_topology_strip_html' )
	&& ! method_exists( 'WP_Domain_Mapping_Admin_Console_Visuals', 'render_health_banner_card' ),
	'Dead secondary-tab visual methods pruned from WP_Domain_Mapping_Admin_Console_Visuals'
);

// Overview priority sorting (expiring/error domain sorted before healthy domain) & empty state.
dm_add_domain( 3, 'warn.custom-brand.io', 0 );
dm_save_health_result(
	'warn.custom-brand.io',
	array(
		'domain'        => 'warn.custom-brand.io',
		'dns_status'    => 'success',
		'ssl_valid'     => true,
		'ssl_expiry'    => gmdate( 'Y-m-d', time() + 10 * 86400 ),
		'accessible'    => true,
		'response_code' => 200,
		'last_check'    => '2026-12-25 10:00:00',
	)
);
ob_start();
$console->render_page( 'overview' );
$html_ov_sorted = (string) ob_get_clean();
$pos_warn       = strpos( $html_ov_sorted, 'warn.custom-brand.io' );
$pos_ok         = strpos( $html_ov_sorted, 'shop.custom-brand.io' );
$assert( false !== $pos_warn && false !== $pos_ok && $pos_warn < $pos_ok, 'Overview Card 2 sorts expiring/warning domains ahead of healthy domains' );

ob_start();
WP_Domain_Mapping_Admin_Console_Visuals::render_overview_domains_card( array(), $console->page_url( array( 'tab' => 'domains' ) ) );
$html_ov_empty = (string) ob_get_clean();
$assert( false !== strpos( $html_ov_empty, 'class="empty"' ) && false !== strpos( $html_ov_empty, 'tab=domains' ), 'Overview Card 2 renders native empty_state pointing to ?tab=domains when 0 mapped' );

$warn_ssl_html = WP_Domain_Mapping_Admin_Console_Visuals::ssl_runway_cell_html( array( 'dns_status' => 'success', 'ssl_valid' => true, 'accessible' => true, 'ssl_expiry' => gmdate( 'Y-m-d', time() + 14 * 86400 ) ) );
$ok_ssl_html   = WP_Domain_Mapping_Admin_Console_Visuals::ssl_runway_cell_html( array( 'dns_status' => 'success', 'ssl_valid' => true, 'accessible' => true, 'ssl_expiry' => gmdate( 'Y-m-d', time() + 120 * 86400 ) ) );
$assert( false !== strpos( $warn_ssl_html, 'dm-vc-runway-track' ) && false !== strpos( $warn_ssl_html, 'is-warn' ) && false !== strpos( $ok_ssl_html, 'is-ok' ), 'Inline 56px SSL runway capsule highlights <=30d certs in amber and >30d certs in emerald' );

$css_check = (string) file_get_contents( $root_dir . '/assets/css/admin.css' );
$assert(
	false === strpos( $css_check, 'dm-vc-dh-diagram' )
	&& false === strpos( $css_check, 'dm-vc-topology' )
	&& false === strpos( $css_check, '#' )
	&& false === strpos( $css_check, 'font-weight' ),
	'assets/css/admin.css prunes dead dual-host/topology rules and contains zero raw hex or font-weight'
);

echo "\n";
if ( $failed > 0 ) {
	echo "FAIL unit-restore-v2-features ({$passed} passed, {$failed} failed)\n";
	exit( 1 );
}
echo "PASS unit-restore-v2-features ({$passed}/{$passed} assertions)\n";
