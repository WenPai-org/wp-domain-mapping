<?php
/**
 * Comprehensive offline unit tests for WPDM_V3_Cross_Domain_SSO (Clean-Room Cross-Domain SSO).
 *
 * Runnable standalone (`php tests/test-v3-cross-domain-sso.php`) or included
 * from `tests/unit-domain-mapping-v3.php`.
 *
 * @package WP_Domain_Mapping
 */

declare( strict_types=1 );

$wpdm_sso_standalone = ! isset( $assert ) || ! is_callable( $assert );
if ( $wpdm_sso_standalone ) {
	require_once __DIR__ . '/bootstrap-wp-mock.php';
	if ( ! function_exists( 'did_action' ) ) {
		function did_action( $hook ) {
			return ! empty( $GLOBALS['wpdm_did_actions'][ $hook ] ) ? (int) $GLOBALS['wpdm_did_actions'][ $hook ] : 0;
		}
	}
	require_once dirname( __DIR__ ) . '/wp-domain-mapping.php';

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
}

// Lightweight test doubles for WP_Session_Tokens, REST request, and WP helpers if absent.
if ( ! class_exists( 'WP_Session_Tokens' ) ) {
	class WP_Session_Tokens {
		/** @var array<int, int> */
		public static $destroyed_counts = array();
		/** @var int */
		private $uid = 0;

		public static function get_instance( int $user_id ): self {
			$inst      = new self();
			$inst->uid = $user_id;
			return $inst;
		}
		public function destroy_all(): void {
			self::$destroyed_counts[ $this->uid ] = ( self::$destroyed_counts[ $this->uid ] ?? 0 ) + 1;
		}
	}
}
if ( ! class_exists( 'WPDM_SSO_Test_Request' ) ) {
	class WPDM_SSO_Test_Request {
		/** @var array<string, mixed> */
		private $params;
		/** @var array<string, string> */
		private $headers;
		public function __construct( array $params = array(), array $headers = array() ) {
			$this->params  = $params;
			$this->headers = $headers;
		}
		public function get_param( string $key ) {
			return $this->params[ $key ] ?? null;
		}
		public function get_header( string $key ): string {
			return (string) ( $this->headers[ $key ] ?? '' );
		}
	}
}
if ( ! function_exists( 'get_blog_details' ) ) {
	function get_blog_details( $blog_id = null ) {
		$bid = null !== $blog_id ? (int) $blog_id : get_current_blog_id();
		return get_site( $bid );
	}
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return get_current_user_id() > 0;
	}
}
if ( ! function_exists( 'wp_set_auth_cookie' ) ) {
	function wp_set_auth_cookie( $user_id, $remember = false ) {
		$GLOBALS['wpdm_sso_auth_cookies'][] = array( 'user_id' => (int) $user_id, 'remember' => (bool) $remember );
	}
}
if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( $user_id ) {
		$GLOBALS['wpdm_test_state']['current_user_id'] = (int) $user_id;
	}
}
if ( ! function_exists( 'network_home_url' ) ) {
	function network_home_url( $path = '' ) {
		return 'https://network.oldbrand.net/' . ltrim( (string) $path, '/' );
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
if ( ! function_exists( 'network_admin_url' ) ) {
	function network_admin_url( $path = '' ) {
		return 'https://network.oldbrand.net/wp-admin/network/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'did_action' ) ) {
	function did_action( $hook ) {
		return ! empty( $GLOBALS['wpdm_did_actions'][ $hook ] ) ? (int) $GLOBALS['wpdm_did_actions'][ $hook ] : 0;
	}
}
if ( ! function_exists( 'sanitize_html_class' ) ) {
	function sanitize_html_class( $class, $fallback = '' ) {
		$sanitized = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $class );
		return '' !== $sanitized ? $sanitized : (string) $fallback;
	}
}
if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
	function wp_kses_allowed_html( $context = '' ) {
		return array();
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

echo "6. Cross-Domain SSO (WPDM_V3_Cross_Domain_SSO) security, token lifecycle & 4.0 UI\n";

// Reset fixtures so blog #2 has store.custom-shop.io + alias.oldbrand.net and shop.oldbrand.net.
$GLOBALS['wpdb']->reset_fixtures();
$GLOBALS['wpdm_test_state']['site_transients'] = array();
$GLOBALS['wpdm_sso_auth_cookies']              = array();
delete_site_option( WPDM_V3_Cross_Domain_SSO::OPTION_KEY );
delete_site_option( WPDM_V3_Cross_Domain_SSO::SIGNING_KEY_OPTION );
$sso_now = 1798000000;
WPDM_V3_Cross_Domain_SSO::set_clock( static function () use ( &$sso_now ): int { return $sso_now; } );

// 6a. Safe defaults, clamping & hostname validation.
$defs = WPDM_V3_Cross_Domain_SSO::get_settings();
$assert(
	false === $defs['enabled']
	&& 120 === $defs['token_ttl']
	&& true === $defs['sync_logout']
	&& false === $defs['show_login_button']
	&& '主站账号登录' === $defs['button_label']
	&& array() === $defs['allowed_blog_ids']
	&& '' === $defs['shared_cookie_domain']
	&& 30 === $defs['rate_limit_per_min'],
	'SSO defaults strictly opt-in (enabled=false) with safe TTL, rate limit & sync_logout'
);

$clamped_low = WPDM_V3_Cross_Domain_SSO::sanitize_settings( array(
	'enabled'              => true,
	'token_ttl'            => 15,
	'rate_limit_per_min'   => 2,
	'button_label'         => '   ',
	'allowed_blog_ids'     => '3, 2, 0, -5, 2',
	'shared_cookie_domain' => 'https://evil.example/path',
) );
$assert(
	60 === $clamped_low['token_ttl']
	&& 10 === $clamped_low['rate_limit_per_min']
	&& '主站账号登录' === $clamped_low['button_label']
	&& array( 2, 3 ) === $clamped_low['allowed_blog_ids']
	&& '' === $clamped_low['shared_cookie_domain'],
	'sanitize_settings() clamps lower bounds (TTL=60, rate=10), deduplicates blog IDs, strips bad cookie domain'
);

$clamped_high = WPDM_V3_Cross_Domain_SSO::sanitize_settings( array(
	'token_ttl'            => 999,
	'rate_limit_per_min'   => 500,
	'shared_cookie_domain' => 'WenPai.Org',
) );
$assert(
	300 === $clamped_high['token_ttl']
	&& 120 === $clamped_high['rate_limit_per_min']
	&& 'wenpai.org' === $clamped_high['shared_cookie_domain'],
	'sanitize_settings() clamps upper bounds (TTL=300, rate=120) and normalizes valid hostname'
);

foreach ( array( '127.0.0.1', 'https://wenpai.org', 'wenpai.org:8443', 'user@wenpai.org', 'wenpai.org/x', '-bad.org', 'localhost' ) as $bad_host ) {
	$upd_bad = WPDM_V3_Cross_Domain_SSO::update_settings( array( 'shared_cookie_domain' => $bad_host ) );
	$assert( is_wp_error( $upd_bad ) && 'dm_sso_invalid_cookie_domain' === $upd_bad->get_error_code(), "update_settings() rejects invalid shared_cookie_domain '{$bad_host}'" );
}

$saved_ok = WPDM_V3_Cross_Domain_SSO::update_settings( array(
	'enabled'              => true,
	'token_ttl'            => 120,
	'sync_logout'          => true,
	'show_login_button'    => true,
	'button_label'         => '主站统一登录',
	'allowed_blog_ids'     => array(),
	'shared_cookie_domain' => 'wenpai.org',
	'rate_limit_per_min'   => 30,
) );
$assert( ! is_wp_error( $saved_ok ) && true === $saved_ok['enabled'] && 'wenpai.org' === $saved_ok['shared_cookie_domain'], 'update_settings() persists valid SSO configuration' );

// 6b. Open-redirect protection (strict scheme + mapped/registered host allowlist).
$assert( WPDM_V3_Cross_Domain_SSO::is_allowed_redirect_url( 'https://store.custom-shop.io/checkout?a=1', 2 ), 'Accepts mapped primary domain for blog #2' );
$assert( WPDM_V3_Cross_Domain_SSO::is_allowed_redirect_url( 'https://alias.oldbrand.net/promo', 2 ), 'Accepts mapped alias domain for blog #2' );
$assert( WPDM_V3_Cross_Domain_SSO::is_allowed_redirect_url( 'https://shop.oldbrand.net/wp-admin/', 2 ), 'Accepts registered network domain for blog #2' );
$assert( WPDM_V3_Cross_Domain_SSO::is_allowed_redirect_url( 'http://docs.oldbrand.net/', 3 ), 'Accepts registered domain for blog #3' );

foreach ( array(
	'https://evil.example/wp-admin',
	'//evil.example/wp-admin',
	'javascript:alert(1)',
	'https://user:pass@store.custom-shop.io/',
	'https://store.custom-shop.io.evil.example/',
	'https://store.custom-shop.io\\@evil.example/',
	"https://store.custom-shop.io/\r\nX-Injected: 1",
	'ftp://store.custom-shop.io/',
	'https://docs.oldbrand.net/',
) as $evil_url ) {
	$assert( ! WPDM_V3_Cross_Domain_SSO::is_allowed_redirect_url( $evil_url, 2 ), 'Blocks disallowed/open-redirect URL for blog #2: ' . str_replace( array( "\r", "\n" ), '', $evil_url ) );
}

$bad_redir_tok = WPDM_V3_Cross_Domain_SSO::issue_token( 42, 2, 'https://evil.example/steal' );
$assert( is_wp_error( $bad_redir_tok ) && 'dm_sso_invalid_redirect' === $bad_redir_tok->get_error_code(), 'issue_token() rejects external open-redirect URL' );

// 6c. Token issuance, valid consumption & strict single-use replay rejection.
$tok = WPDM_V3_Cross_Domain_SSO::issue_token( 42, 2, 'https://store.custom-shop.io/account' );
$assert( is_string( $tok ) && 1 === preg_match( '/^[a-f0-9]{64}\.2\.\d+\.[a-f0-9]{64}$/', $tok ), 'issue_token() emits 32-byte CSPRNG + HMAC-SHA256 signed token' );

$consumed = WPDM_V3_Cross_Domain_SSO::consume_token( $tok, 2 );
$assert(
	is_array( $consumed )
	&& 42 === $consumed['user_id']
	&& 2 === $consumed['target_blog_id']
	&& 'https://store.custom-shop.io/account' === $consumed['redirect_to'],
	'consume_token() validates HMAC and returns user_id, target_blog_id, redirect_to'
);

$replayed = WPDM_V3_Cross_Domain_SSO::consume_token( $tok, 2 );
$assert( is_wp_error( $replayed ) && 'dm_sso_token_replayed' === $replayed->get_error_code() && 409 === ( $replayed->get_error_data()['status'] ?? 0 ), 'consume_token() rejects 2nd replay attempt with 409 after atomic transient burn' );

// 6d. Tampered HMAC, wrong target blog, expired token & blog allowlist enforcement.
$tok2        = WPDM_V3_Cross_Domain_SSO::issue_token( 42, 2 );
$last_char   = substr( (string) $tok2, -1 );
$tampered    = substr( (string) $tok2, 0, -1 ) . ( 'a' === $last_char ? 'b' : 'a' );
$tampered_rs = WPDM_V3_Cross_Domain_SSO::consume_token( $tampered, 2 );
$assert( is_wp_error( $tampered_rs ) && 'dm_sso_invalid_signature' === $tampered_rs->get_error_code(), 'Rejects tampered HMAC signature with dm_sso_invalid_signature' );

$wrong_blog = WPDM_V3_Cross_Domain_SSO::consume_token( (string) $tok2, 3 );
$assert( is_wp_error( $wrong_blog ) && 'dm_sso_blog_mismatch' === $wrong_blog->get_error_code(), 'Rejects token presented to wrong target blog' );

$sso_now   += 121;
$expired_rs = WPDM_V3_Cross_Domain_SSO::consume_token( (string) $tok2, 2 );
$assert( is_wp_error( $expired_rs ) && 'dm_sso_token_expired' === $expired_rs->get_error_code(), 'Rejects expired token after token_ttl elapses' );

WPDM_V3_Cross_Domain_SSO::update_settings( array( 'enabled' => true, 'allowed_blog_ids' => array( 2 ) ) );
$blocked_blog = WPDM_V3_Cross_Domain_SSO::issue_token( 42, 3 );
$assert( is_wp_error( $blocked_blog ) && 'dm_sso_invalid_blog' === $blocked_blog->get_error_code(), 'Enforces allowed_blog_ids restriction during issue_token()' );

$GLOBALS['wpdb']->blogs_rows[2]->archived = 1;
$archived_blog                            = WPDM_V3_Cross_Domain_SSO::issue_token( 42, 2 );
$assert( is_wp_error( $archived_blog ) && 'dm_sso_invalid_blog' === $archived_blog->get_error_code(), 'Rejects archived/inactive site during issue_token()' );
$GLOBALS['wpdb']->blogs_rows[2]->archived = 0;

// 6e. Per-IP sliding-window rate limit (429 after threshold, resets after 60s).
WPDM_V3_Cross_Domain_SSO::update_settings( array( 'enabled' => true, 'rate_limit_per_min' => 10 ) );
$rl_all_ok = true;
for ( $i = 0; $i < 10; $i++ ) {
	if ( true !== WPDM_V3_Cross_Domain_SSO::check_rate_limit( '203.0.113.55', 'sso_exchange' ) ) {
		$rl_all_ok = false;
	}
}
$assert( $rl_all_ok, 'Permits 10 requests within rate_limit_per_min=10 threshold' );

$rl_11th = WPDM_V3_Cross_Domain_SSO::check_rate_limit( '203.0.113.55', 'sso_exchange' );
$assert( is_wp_error( $rl_11th ) && 'dm_sso_rate_limited' === $rl_11th->get_error_code() && 429 === ( $rl_11th->get_error_data()['status'] ?? 0 ), 'Blocks 11th request from same IP+route with HTTP 429' );
$assert( true === WPDM_V3_Cross_Domain_SSO::check_rate_limit( '203.0.113.56', 'sso_exchange' ), 'Isolates rate limit bucket by client IP' );

$sso_now += 61;
$assert( true === WPDM_V3_Cross_Domain_SSO::check_rate_limit( '203.0.113.55', 'sso_exchange' ), 'Sliding window resets cleanly after 60 seconds' );

// 6f. Cross-domain logout session revocation & REST status/exchange + subsite login button.
$sso_inst = WPDM_V3_Cross_Domain_SSO::get_instance();
WP_Session_Tokens::$destroyed_counts = array();

WPDM_V3_Cross_Domain_SSO::update_settings( array( 'enabled' => false, 'sync_logout' => true ) );
$sso_inst->handle_sync_logout( 42 );
$assert( empty( WP_Session_Tokens::$destroyed_counts[42] ), 'handle_sync_logout() stays inert when SSO is disabled' );

WPDM_V3_Cross_Domain_SSO::update_settings( array( 'enabled' => true, 'sync_logout' => true, 'show_login_button' => true, 'button_label' => '主站账号登录' ) );
$sso_inst->handle_sync_logout( 42 );
$assert( 1 === ( WP_Session_Tokens::$destroyed_counts[42] ?? 0 ), 'handle_sync_logout() revokes all WP_Session_Tokens when enabled & sync_logout=true' );

$status_res = $sso_inst->rest_get_status();
$assert(
	is_array( $status_res )
	&& true === $status_res['enabled']
	&& ! array_key_exists( 'signing_key', $status_res )
	&& ! array_key_exists( 'secret', $status_res ),
	'REST GET /sso/status returns sanitized config without leaking secrets'
);

$GLOBALS['wpdm_test_state']['current_user_id'] = 0;
$unauth_perm = $sso_inst->rest_permission_issue( new WPDM_SSO_Test_Request() );
$assert( is_wp_error( $unauth_perm ) && 'dm_sso_auth_required' === $unauth_perm->get_error_code() && 401 === ( $unauth_perm->get_error_data()['status'] ?? 0 ), 'REST POST /sso/issue rejects unauthenticated caller with 401' );

$GLOBALS['wpdm_test_state']['current_blog_id'] = 2;
$GLOBALS['wpdm_test_state']['current_user_id'] = 7;
$issue_res = $sso_inst->rest_issue_token( new WPDM_SSO_Test_Request( array( 'target_blog_id' => 2, 'redirect_to' => 'https://store.custom-shop.io/orders' ) ) );
$assert( is_array( $issue_res ) && ! empty( $issue_res['token'] ) && false !== strpos( (string) $issue_res['sso_url'], 'wpdm_sso=' ), 'REST POST /sso/issue returns signed token and SSO URL' );

$exch_res = $sso_inst->rest_exchange_token( new WPDM_SSO_Test_Request( array( 'token' => $issue_res['token'], 'remember' => true ) ) );
$assert( is_array( $exch_res ) && true === $exch_res['authenticated'] && 7 === $exch_res['user_id'] && ! empty( $GLOBALS['wpdm_sso_auth_cookies'] ), 'REST POST /sso/exchange consumes token and sets auth cookie' );

ob_start();
$sso_inst->render_login_button();
$btn_html = (string) ob_get_clean();
$assert(
	false !== strpos( $btn_html, 'wpdm_sso_init=1' )
	&& false !== strpos( $btn_html, 'blog_id=2' )
	&& false !== strpos( $btn_html, '主站账号登录' )
	&& false === stripos( $btn_html, '<script' ),
	'render_login_button() renders clean subsite SSO button with zero inline JS'
);

// 6g. 4.0 dual-host tab rendering & POST save handler (valid & invalid cookie domain).
$GLOBALS['wpdm_test_state']['current_blog_id'] = 1;
$GLOBALS['wpdm_test_state']['current_user_id'] = 1;
$wpdm_sso_prev_admin                           = ! empty( $GLOBALS['wpdm_test_state']['is_admin'] );
$GLOBALS['wpdm_test_state']['is_admin']        = true;
if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
	do_action( 'plugins_loaded' );
}
if ( ! class_exists( 'Wenpai_Admin_UI', false ) && function_exists( 'wenpai_admin_ui_boot' ) ) {
	wenpai_admin_ui_boot();
}
$assert( class_exists( 'Wenpai_Admin_UI', false ), 'Wenpai_Admin_UI booted cleanly for 4.0 console tests' );
$console = WP_Domain_Mapping_Admin_Shell_Console::get_instance();
$_GET    = array( 'page' => 'domain-mapping', 'tab' => 'dual-host' );
$_POST   = array(
	'wpdm_console_action'      => 'save_sso_settings',
	'sso_enabled'              => '1',
	'sso_token_ttl'            => '180',
	'sso_sync_logout'          => '1',
	'sso_show_login_button'    => '1',
	'sso_button_label'         => '主站账号快捷登录',
	'sso_allowed_blog_ids'     => '2, 3',
	'sso_shared_cookie_domain' => 'wenpai.org',
	'sso_rate_limit_per_min'   => '45',
);
ob_start();
$console->render_page( 'dual-host' );
$dh_html = (string) ob_get_clean();
$_POST   = array();

$after_post = WPDM_V3_Cross_Domain_SSO::get_settings();
$assert(
	true === $after_post['enabled']
	&& 180 === $after_post['token_ttl']
	&& array( 2, 3 ) === $after_post['allowed_blog_ids']
	&& 'wenpai.org' === $after_post['shared_cookie_domain']
	&& 45 === $after_post['rate_limit_per_min'],
	'POST save_sso_settings updates dm_sso_settings cleanly through 4.0 console'
);
$assert(
	false !== strpos( $dh_html, '跨站单点登录' )
	&& false !== strpos( $dh_html, 'save_sso_settings' )
	&& false !== strpos( $dh_html, 'data-wenpai-when="#dm-sso-enabled"' )
	&& substr_count( $dh_html, 'btn-primary' ) <= 1
	&& false === strpos( $dh_html, 'example.com' ),
	'dual-host tab renders native 4.0 跨站单点登录 card with <= 1 btn-primary and clean copy'
);

// Verify invalid shared_cookie_domain POST shows error notice and preserves previous valid setting.
$_POST = array(
	'wpdm_console_action'      => 'save_sso_settings',
	'sso_enabled'              => '1',
	'sso_shared_cookie_domain' => 'https://bad.host/evil',
);
ob_start();
$console->render_page( 'dual-host' );
$dh_err_html = (string) ob_get_clean();
$_POST       = array();
$assert(
	false !== strpos( $dh_err_html, '共享根域名格式无效' )
	&& 'wenpai.org' === WPDM_V3_Cross_Domain_SSO::get_settings()['shared_cookie_domain'],
	'Invalid shared_cookie_domain POST displays error notice and preserves previous valid config'
);

// 6h. Backward compatibility with legacy dm_remote_login.
$assert( false === WP_Domain_Mapping_Core::get_instance()->is_remote_login_enabled(), 'Legacy dm_remote_login remains disabled by default and backward compatible' );

// Cleanup test state.
delete_site_option( WPDM_V3_Cross_Domain_SSO::OPTION_KEY );
delete_site_option( WPDM_V3_Cross_Domain_SSO::SIGNING_KEY_OPTION );
WPDM_V3_Cross_Domain_SSO::set_clock( null );
$GLOBALS['wpdm_test_state']['is_admin'] = $wpdm_sso_prev_admin;
$_GET                                   = array();
$_POST                                  = array();

if ( $wpdm_sso_standalone ) {
	if ( $failed > 0 ) {
		fwrite( STDERR, "\nFAILED: {$failed} / " . ( $passed + $failed ) . " assertions\n" );
		exit( 1 );
	}
	echo "\nPASS test-v3-cross-domain-sso ({$passed}/{$passed} assertions)\n";
}
