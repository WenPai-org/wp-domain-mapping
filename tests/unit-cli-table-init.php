<?php
/**
 * Offline unit tests for Defect #3 (P1):
 * - WP-CLI / activation hook table initialization when current_user_id is 0.
 * - Safe degradation with zero SQL errors when domain mapping tables do not exist yet.
 * - Cached table-existence lookup preventing repeated SHOW TABLES probes per request.
 *
 * Run: php tests/unit-cli-table-init.php
 *
 * @package WP_Domain_Mapping
 */

declare( strict_types=1 );

require_once __DIR__ . '/bootstrap-wp-mock.php';

/**
 * Strict $wpdb mock that records SQL errors whenever a missing table is queried.
 */
class WPDM_Strict_Table_WPDB extends WPDM_Mock_WPDB {

	/** @var array<string, bool> */
	public $existing_tables = array();

	/** @var list<string> */
	public $db_errors = array();

	/** @var int */
	public $show_tables_queries = 0;

	/** @var int */
	public $mapping_table_queries = 0;

	/** @var list<string> */
	public $created_tables = array();

	public function reset_table_tracking( array $existing = array() ): void {
		$this->existing_tables       = $existing;
		$this->db_errors             = array();
		$this->show_tables_queries   = 0;
		$this->mapping_table_queries = 0;
		$this->created_tables        = array();
	}

	private function assert_table_present( string $table, string $op ): bool {
		if ( ! empty( $this->existing_tables[ $table ] ) ) {
			return true;
		}
		$this->last_error  = "Table 'wpmu.{$table}' doesn't exist";
		$this->db_errors[] = "{$op}: {$this->last_error}";
		return false;
	}

	public function get_var( $query ) {
		$q = trim( (string) $query );
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/i", $q, $m ) ) {
			$this->show_tables_queries++;
			$table = str_replace( array( '\\\\_', '\\_', '\\\\%', '\\%' ), array( '_', '_', '%', '%' ), $m[1] );
			return ! empty( $this->existing_tables[ $table ] ) ? $table : null;
		}
		if ( preg_match( '/FROM\s+`?(wp_domain_mapping[a-z_]*)`?/i', $q, $m ) ) {
			$this->mapping_table_queries++;
			if ( ! $this->assert_table_present( $m[1], 'get_var' ) ) {
				return null;
			}
		}
		return parent::get_var( $query );
	}

	public function get_row( $query ) {
		$q = trim( (string) $query );
		if ( preg_match( '/FROM\s+`?(wp_domain_mapping[a-z_]*)`?/i', $q, $m ) ) {
			$this->mapping_table_queries++;
			if ( ! $this->assert_table_present( $m[1], 'get_row' ) ) {
				return null;
			}
		}
		return parent::get_row( $query );
	}

	public function get_results( $query ) {
		$q = trim( (string) $query );
		if ( preg_match( '/FROM\s+`?(wp_domain_mapping[a-z_]*)`?/i', $q, $m ) ) {
			$this->mapping_table_queries++;
			if ( ! $this->assert_table_present( $m[1], 'get_results' ) ) {
				return array();
			}
		}
		return parent::get_results( $query );
	}

	public function get_col( $query ) {
		$q = trim( (string) $query );
		if ( preg_match( '/FROM\s+`?(wp_domain_mapping[a-z_]*)`?/i', $q, $m ) ) {
			$this->mapping_table_queries++;
			if ( ! $this->assert_table_present( $m[1], 'get_col' ) ) {
				return array();
			}
		}
		return array();
	}

	public function insert( $table, $data, $format = null ) {
		if ( 0 === strpos( (string) $table, 'wp_domain_mapping' ) ) {
			$this->mapping_table_queries++;
			if ( ! $this->assert_table_present( (string) $table, 'insert' ) ) {
				return false;
			}
		}
		return parent::insert( $table, $data, $format );
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		if ( 0 === strpos( (string) $table, 'wp_domain_mapping' ) ) {
			$this->mapping_table_queries++;
			if ( ! $this->assert_table_present( (string) $table, 'update' ) ) {
				return false;
			}
		}
		return parent::update( $table, $data, $where, $format, $where_format );
	}

	public function delete( $table, $where, $where_format = null ) {
		if ( 0 === strpos( (string) $table, 'wp_domain_mapping' ) ) {
			$this->mapping_table_queries++;
			if ( ! $this->assert_table_present( (string) $table, 'delete' ) ) {
				return false;
			}
		}
		return parent::delete( $table, $where, $where_format );
	}

	public function query( $sql ) {
		$q = trim( (string) $sql );
		if ( preg_match( '/CREATE TABLE(?:\s+IF NOT EXISTS)?\s+`?([a-zA-Z0-9_]+)`?/i', $q, $m ) ) {
			$this->existing_tables[ $m[1] ] = true;
			$this->created_tables[]         = $m[1];
			return 1;
		}
		return parent::query( $sql );
	}
}

$strict_wpdb = new WPDM_Strict_Table_WPDB();
$strict_wpdb->reset_fixtures();
$strict_wpdb->reset_table_tracking( array() );
$GLOBALS['wpdb'] = $strict_wpdb;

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

echo "1. Missing table graceful degradation (zero DB errors, cached table check)\n";
$GLOBALS['wpdm_test_state']['current_user_id']        = 0;
$GLOBALS['wpdm_test_state']['caps']['manage_network'] = false;
$GLOBALS['wpdm_test_state']['caps']['manage_network_options'] = false;
WP_Domain_Mapping_Core::reset_schema_state();

$hosts = array();
for ( $i = 0; $i < 25; $i++ ) {
	$hosts = WP_Domain_Mapping_Dual_Host::get_site_hosts( 2 );
}
$assert( 0 === count( $strict_wpdb->db_errors ), '25x Dual_Host::get_site_hosts() with missing table emits zero DB errors' );
$assert( 0 === $strict_wpdb->mapping_table_queries, '25x Dual_Host::get_site_hosts() executes zero SELECTs against missing wp_domain_mapping' );
$assert( 1 === $strict_wpdb->show_tables_queries, 'In-request table-existence cache limits SHOW TABLES LIKE to 1 probe' );
$assert( array() === $hosts['mapped_domains'] && 'shop.oldbrand.net' === $hosts['public_host'], 'Dual_Host::get_site_hosts() degrades to empty mapped_domains and original domain' );

$assert( array() === dm_get_domains_by_blog_id( 2 ), 'dm_get_domains_by_blog_id() returns empty array when table missing' );
$assert( null === dm_get_domain_by_name( 'store.custom-shop.io' ), 'dm_get_domain_by_name() returns null when table missing' );
$assert( null === dm_domain_exists_for_another_blog( 'store.custom-shop.io', 3 ), 'dm_domain_exists_for_another_blog() returns null when table missing' );
$assert( false === dm_add_domain( 2, 'fresh.example.org', 1 ), 'dm_add_domain() returns false without DB error for unprivileged caller when table missing' );
$assert( false === dm_update_domain( 'store.custom-shop.io', 2, 1 ), 'dm_update_domain() returns false without DB error when table missing' );
$assert( false === dm_delete_domain( 'store.custom-shop.io' ), 'dm_delete_domain() returns false without DB error when table missing' );
dm_log_action( 'add', 'fresh.example.org', 2 );
$conflict = WP_Domain_Mapping_Checker::check_conflict( 'store.custom-shop.io', 3 );
$assert( false === $conflict['has_conflict'], 'Checker::check_conflict() skips missing domains table cleanly' );
WP_Domain_Mapping_Core::get_instance()->delete_blog_domain_mapping( 2, true );
$assert( 'https://shop.oldbrand.net' === WP_Domain_Mapping_Core::get_instance()->domain_mapping_siteurl( 'https://shop.oldbrand.net' ), 'Core::domain_mapping_siteurl() returns setting untouched when table missing' );
$assert( 0 === count( $strict_wpdb->db_errors ), 'All read/write/checker/core entrypoints emit zero DB errors when tables missing' );

echo "2. Unprivileged non-CLI direct create_tables() remains denied\n";
$direct_denied = WP_Domain_Mapping_Core::get_instance()->create_tables();
$assert( false === $direct_denied && empty( $strict_wpdb->created_tables ), 'Direct create_tables() returns false for non-admin outside CLI/activation' );

echo "3. register_activation_hook path (plugin_activation) creates tables with user_id=0\n";
WP_Domain_Mapping::get_instance()->plugin_activation();
$assert(
	! empty( $strict_wpdb->existing_tables['wp_domain_mapping'] ) &&
	! empty( $strict_wpdb->existing_tables['wp_domain_mapping_logins'] ) &&
	! empty( $strict_wpdb->existing_tables['wp_domain_mapping_logs'] ),
	'plugin_activation() creates all 3 tables even when user_id=0 and manage_network=false'
);
$hosts_after_act = WP_Domain_Mapping_Dual_Host::get_site_hosts( 2 );
$assert(
	'store.custom-shop.io' === $hosts_after_act['primary_domain'] && 0 === count( $strict_wpdb->db_errors ),
	'Cache invalidated immediately after activation so Dual_Host::get_site_hosts() reads mapped domains'
);

echo "4. WP-CLI context (WP_CLI=true, user_id=0) allows create_tables() directly\n";
define( 'WP_CLI', true );
$strict_wpdb->reset_table_tracking( array() );
WP_Domain_Mapping_Core::reset_schema_state();

$cli_ok = WP_Domain_Mapping_Core::get_instance()->create_tables();
$assert(
	true === $cli_ok &&
	! empty( $strict_wpdb->existing_tables['wp_domain_mapping'] ) &&
	! empty( $strict_wpdb->existing_tables['wp_domain_mapping_logins'] ) &&
	! empty( $strict_wpdb->existing_tables['wp_domain_mapping_logs'] ),
	'WP-CLI create_tables() creates all 3 tables with user_id=0 and manage_network=false'
);
$assert( 0 === count( $strict_wpdb->db_errors ), 'Zero DB errors throughout WP-CLI table initialization' );

if ( $failed > 0 ) {
	fwrite( STDERR, "\nFAILED: {$failed} / " . ( $passed + $failed ) . " assertions\n" );
	exit( 1 );
}

echo "\nPASS unit-cli-table-init ({$passed}/{$passed} assertions)\n";
