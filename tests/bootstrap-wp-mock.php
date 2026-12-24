<?php
/**
 * Self-contained offline WordPress Multisite & $wpdb mock bootstrap for
 * WP Domain Mapping v3.0 unit tests (zero network, zero external DB).
 *
 * @package WP_Domain_Mapping
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/wpdm_test_wp_content' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );

if ( ! is_dir( WP_CONTENT_DIR ) ) {
	@mkdir( WP_CONTENT_DIR, 0777, true );
}
file_put_contents( WP_CONTENT_DIR . '/sunrise.php', "<?php // test sunrise drop-in\n" );

$GLOBALS['wpdm_test_state'] = array(
	'is_multisite'     => true,
	'main_site_id'     => 1,
	'current_blog_id'  => 1,
	'blog_stack'       => array(),
	'current_user_id'  => 1,
	'caps'             => array( 'manage_network' => true, 'manage_network_options' => true, 'manage_options' => true ),
	'is_ssl'           => true,
	'site_options'     => array(),
	'site_transients'  => array(),
	'blog_options'     => array(),
	'cache'            => array(),
	'filters'          => array(),
	'actions'          => array(),
	'ability_cats'     => array(),
	'abilities'        => array(),
);

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_messages() {
			return array( $this->message );
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

/**
 * Minimal in-memory $wpdb mock supporting wp_blogs, wp_domain_mapping, and wp_domain_mapping_logs.
 */
class WPDM_Mock_WPDB {
	public $base_prefix = 'wp_';
	public $prefix      = 'wp_';
	public $blogid      = 1;
	public $blogs       = 'wp_blogs';
	public $insert_id   = 0;
	public $last_error  = '';

	/** @var array<int, object> */
	public $blogs_rows = array();

	/** @var array<int, object> */
	public $domains_rows = array();

	/** @var array<int, array<string, mixed>> */
	public $logs_rows = array();

	private $next_domain_id = 1;

	public function reset_fixtures() {
		$this->blogs_rows = array(
			1 => (object) array( 'blog_id' => 1, 'site_id' => 1, 'domain' => 'network.oldbrand.net', 'path' => '/', 'archived' => 0, 'deleted' => 0, 'spam' => 0, 'mature' => 0 ),
			2 => (object) array( 'blog_id' => 2, 'site_id' => 1, 'domain' => 'shop.oldbrand.net', 'path' => '/', 'archived' => 0, 'deleted' => 0, 'spam' => 0, 'mature' => 0 ),
			3 => (object) array( 'blog_id' => 3, 'site_id' => 1, 'domain' => 'docs.oldbrand.net', 'path' => '/', 'archived' => 0, 'deleted' => 0, 'spam' => 0, 'mature' => 0 ),
			4 => (object) array( 'blog_id' => 4, 'site_id' => 1, 'domain' => 'myoldbrand.net', 'path' => '/', 'archived' => 0, 'deleted' => 0, 'spam' => 0, 'mature' => 0 ),
		);
		$this->domains_rows   = array(
			1 => (object) array( 'id' => 1, 'blog_id' => 2, 'domain' => 'store.custom-shop.io', 'active' => 1 ),
			2 => (object) array( 'id' => 2, 'blog_id' => 2, 'domain' => 'alias.oldbrand.net', 'active' => 0 ),
		);
		$this->logs_rows      = array();
		$this->next_domain_id = 3;

		$GLOBALS['wpdm_test_state']['blog_options'] = array(
			1 => array( 'blogname' => 'Main Network', 'siteurl' => 'https://network.oldbrand.net', 'home' => 'https://network.oldbrand.net' ),
			2 => array( 'blogname' => 'Flagship Shop', 'siteurl' => 'http://shop.oldbrand.net', 'home' => 'http://shop.oldbrand.net' ),
			3 => array( 'blogname' => 'Docs Portal', 'siteurl' => 'http://docs.oldbrand.net', 'home' => 'http://docs.oldbrand.net' ),
			4 => array( 'blogname' => 'Lookalike Domain', 'siteurl' => 'http://myoldbrand.net', 'home' => 'http://myoldbrand.net' ),
		);
	}

	public function get_blog_prefix( $blog_id = 0 ) {
		$bid = $blog_id ? (int) $blog_id : $this->blogid;
		return 1 === $bid ? $this->base_prefix : $this->base_prefix . $bid . '_';
	}

	public function get_charset_collate() {
		return 'DEFAULT CHARACTER SET utf8mb4';
	}

	public function suppress_errors( $suppress = true ) {
		return false;
	}

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$idx = 0;
		return preg_replace_callback(
			'/%(?:d|s)/',
			static function ( $m ) use ( $args, &$idx ) {
				$val = $args[ $idx++ ] ?? '';
				if ( '%d' === $m[0] ) {
					return (string) (int) $val;
				}
				return "'" . addslashes( (string) $val ) . "'";
			},
			(string) $query
		);
	}

	public function get_var( $query ) {
		$q = trim( (string) $query );
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/i", $q, $m ) ) {
			return str_replace( array( '\\\\_', '\\_', '\\\\%', '\\%' ), array( '_', '_', '%', '%' ), $m[1] );
		}
		if ( preg_match( "/SELECT blog_id FROM wp_domain_mapping WHERE domain = '([^']+)'/i", $q, $m ) ) {
			foreach ( $this->domains_rows as $r ) {
				if ( strtolower( $r->domain ) === strtolower( $m[1] ) ) {
					return (string) $r->blog_id;
				}
			}
			return null;
		}
		if ( preg_match( '/SELECT domain FROM wp_domain_mapping WHERE blog_id = (\d+) AND active = 1/i', $q, $m ) ) {
			foreach ( $this->domains_rows as $r ) {
				if ( (int) $r->blog_id === (int) $m[1] && 1 === (int) $r->active ) {
					return $r->domain;
				}
			}
			return null;
		}
		return null;
	}

	public function get_row( $query ) {
		$q = trim( (string) $query );
		if ( false !== stripos( $q, 'FROM wp_domain_mapping' ) ) {
			if ( preg_match( "/WHERE domain = '([^']+)' AND blog_id != (\d+)/i", $q, $m ) ) {
				foreach ( $this->domains_rows as $r ) {
					if ( strtolower( $r->domain ) === strtolower( $m[1] ) && (int) $r->blog_id !== (int) $m[2] ) {
						return clone $r;
					}
				}
				return null;
			}
			if ( preg_match( "/WHERE domain = '([^']+)'/i", $q, $m ) ) {
				foreach ( $this->domains_rows as $r ) {
					if ( strtolower( $r->domain ) === strtolower( $m[1] ) ) {
						return clone $r;
					}
				}
				return null;
			}
		}
		if ( false !== stripos( $q, 'FROM wp_blogs' ) ) {
			if ( preg_match( '/WHERE blog_id = (\d+)/i', $q, $m ) ) {
				$bid = (int) $m[1];
				return isset( $this->blogs_rows[ $bid ] ) ? clone $this->blogs_rows[ $bid ] : null;
			}
			if ( preg_match( "/WHERE domain = '([^']+)'/i", $q, $m ) ) {
				foreach ( $this->blogs_rows as $b ) {
					if ( strtolower( $b->domain ) === strtolower( $m[1] ) ) {
						return clone $b;
					}
				}
				return null;
			}
		}
		return null;
	}

	public function get_results( $query ) {
		$q = trim( (string) $query );
		if ( preg_match( '/FROM wp_domain_mapping WHERE blog_id = (\d+)/i', $q, $m ) ) {
			$bid = (int) $m[1];
			$out = array();
			foreach ( $this->domains_rows as $r ) {
				if ( (int) $r->blog_id === $bid ) {
					$out[] = clone $r;
				}
			}
			usort(
				$out,
				static function ( $a, $b ) {
					if ( (int) $b->active !== (int) $a->active ) {
						return (int) $b->active - (int) $a->active;
					}
					return strcmp( $a->domain, $b->domain );
				}
			);
			return $out;
		}
		if ( preg_match( '/FROM wp_domain_mapping WHERE blog_id IN \(([^)]+)\)/i', $q, $m ) ) {
			$ids = array_map( 'intval', explode( ',', $m[1] ) );
			$out = array();
			foreach ( $this->domains_rows as $r ) {
				if ( in_array( (int) $r->blog_id, $ids, true ) ) {
					$out[] = clone $r;
				}
			}
			return $out;
		}
		if ( false !== stripos( $q, 'FROM wp_blogs' ) ) {
			$out = array();
			foreach ( $this->blogs_rows as $b ) {
				$out[] = clone $b;
			}
			if ( preg_match( '/LIMIT\s+(\d+)(?:\s+OFFSET\s+(\d+))?/i', $q, $lm ) ) {
				$out = array_slice( $out, isset( $lm[2] ) ? (int) $lm[2] : 0, (int) $lm[1] );
			}
			return $out;
		}
		return array();
	}

	public function get_col( $query ) {
		$q = trim( (string) $query );
		if ( preg_match( '/SELECT\s+domain\s+FROM\s+wp_domain_mapping\s+WHERE\s+blog_id\s*=\s*(\d+)/i', $q, $m ) ) {
			$bid = (int) $m[1];
			$out = array();
			foreach ( $this->domains_rows as $r ) {
				if ( (int) $r->blog_id === $bid ) {
					$out[] = (string) $r->domain;
				}
			}
			return $out;
		}
		if ( preg_match( '/SELECT\s+DISTINCT\s+blog_id\s+FROM\s+wp_domain_mapping/i', $q ) ) {
			$ids = array();
			foreach ( $this->domains_rows as $r ) {
				$ids[ (int) $r->blog_id ] = (int) $r->blog_id;
			}
			ksort( $ids );
			$out = array_values( $ids );
			if ( preg_match( '/LIMIT\s+(\d+)(?:\s+OFFSET\s+(\d+))?/i', $q, $lm ) ) {
				$out = array_slice( $out, isset( $lm[2] ) ? (int) $lm[2] : 0, (int) $lm[1] );
			}
			return $out;
		}
		return array();
	}

	public function insert( $table, $data, $format = null ) {
		if ( 'wp_domain_mapping' === $table ) {
			foreach ( $this->domains_rows as $r ) {
				if ( strtolower( $r->domain ) === strtolower( (string) $data['domain'] ) ) {
					return false;
				}
			}
			$id                        = $this->next_domain_id++;
			$this->insert_id           = $id;
			$this->domains_rows[ $id ] = (object) array(
				'id'      => $id,
				'blog_id' => (int) $data['blog_id'],
				'domain'  => (string) $data['domain'],
				'active'  => (int) $data['active'],
			);
			return 1;
		}
		if ( 'wp_domain_mapping_logs' === $table ) {
			$this->logs_rows[] = $data;
			return 1;
		}
		return 1;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$updated = 0;
		if ( 'wp_domain_mapping' === $table ) {
			foreach ( $this->domains_rows as $r ) {
				$match = true;
				foreach ( $where as $wk => $wv ) {
					if ( (string) $r->$wk !== (string) $wv ) {
						$match = false;
						break;
					}
				}
				if ( $match ) {
					foreach ( $data as $dk => $dv ) {
						$r->$dk = ( 'active' === $dk || 'blog_id' === $dk ) ? (int) $dv : (string) $dv;
					}
					$updated++;
				}
			}
			return $updated;
		}
		if ( 'wp_blogs' === $table && isset( $where['blog_id'] ) ) {
			$bid = (int) $where['blog_id'];
			if ( ! isset( $this->blogs_rows[ $bid ] ) ) {
				return false;
			}
			foreach ( $data as $dk => $dv ) {
				if ( 'last_updated' !== $dk ) {
					$this->blogs_rows[ $bid ]->$dk = $dv;
				}
			}
			return 1;
		}
		return $updated;
	}

	public function delete( $table, $where, $where_format = null ) {
		$deleted = 0;
		if ( 'wp_domain_mapping' === $table ) {
			foreach ( $this->domains_rows as $id => $r ) {
				$match = true;
				foreach ( $where as $wk => $wv ) {
					if ( (string) $r->$wk !== (string) $wv ) {
						$match = false;
						break;
					}
				}
				if ( $match ) {
					unset( $this->domains_rows[ $id ] );
					$deleted++;
				}
			}
		}
		return $deleted;
	}

	public function query( $sql ) {
		return 1;
	}
}

$GLOBALS['wpdb'] = new WPDM_Mock_WPDB();
$GLOBALS['wpdb']->reset_fixtures();

function __( $text, $domain = 'default' ) { return (string) $text; }
function _e( $text, $domain = 'default' ) { echo (string) $text; }
function _n( $single, $plural, $number, $domain = 'default' ) { return 1 === (int) $number ? $single : $plural; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $text, $domain = 'default' ) { return esc_html( $text ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_url( $url ) { return (string) $url; }
function wp_kses( $str, $allowed = array() ) { return (string) $str; }
function wp_kses_post( $str ) { return (string) $str; }
function sanitize_text_field( $str ) { return trim( strip_tags( (string) $str ) ); }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function wp_unslash( $val ) { return $val; }
function absint( $maybeint ) { return abs( (int) $maybeint ); }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
function trailingslashit( $s ) { return untrailingslashit( $s ) . '/'; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function wp_json_encode( $data ) { return json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
function wp_salt( $scheme = 'auth' ) { return 'unit-test-fixed-salt-value-for-hmac-2026-wpmultisite'; }
function wp_generate_password( $length = 12 ) { return substr( bin2hex( random_bytes( max( 8, (int) $length ) ) ), 0, (int) $length ); }
function current_time( $type ) { return 'mysql' === $type ? '2026-12-07 12:00:00' : time(); }
function plugin_dir_url( $file ) { return 'https://network.oldbrand.net/wp-content/plugins/wp-domain-mapping/'; }
function plugin_dir_path( $file ) { return rtrim( dirname( $file ), '/\\' ) . '/'; }
function plugin_basename( $file ) { return 'wp-domain-mapping/' . basename( $file ); }
function is_multisite() { return ! empty( $GLOBALS['wpdm_test_state']['is_multisite'] ); }
function is_ssl() { return ! empty( $GLOBALS['wpdm_test_state']['is_ssl'] ); }
function is_admin() { return ! empty( $GLOBALS['wpdm_test_state']['is_admin'] ); }
function get_main_site_id() { return (int) $GLOBALS['wpdm_test_state']['main_site_id']; }
function is_main_site( $site_id = null ) {
	$id = null !== $site_id ? (int) $site_id : get_current_blog_id();
	return $id === get_main_site_id();
}
function get_current_blog_id() { return (int) $GLOBALS['wpdm_test_state']['current_blog_id']; }
function get_current_user_id() { return (int) $GLOBALS['wpdm_test_state']['current_user_id']; }
function current_user_can( $cap ) { return ! empty( $GLOBALS['wpdm_test_state']['caps'][ $cap ] ); }
function is_super_admin() { return current_user_can( 'manage_network_options' ); }

function get_site( $blog_id ) {
	$bid = (int) $blog_id;
	return isset( $GLOBALS['wpdb']->blogs_rows[ $bid ] ) ? clone $GLOBALS['wpdb']->blogs_rows[ $bid ] : null;
}
function get_sites( $args = array() ) {
	$rows = array_values( array_map( static function ( $b ) { return clone $b; }, $GLOBALS['wpdb']->blogs_rows ) );
	if ( ! empty( $args['count'] ) ) {
		return count( $rows );
	}
	$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
	if ( isset( $args['number'] ) && (int) $args['number'] > 0 ) {
		$rows = array_slice( $rows, $offset, (int) $args['number'] );
	} elseif ( $offset > 0 ) {
		$rows = array_slice( $rows, $offset );
	}
	return $rows;
}
function get_site_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['wpdm_test_state']['site_options'] ) ? $GLOBALS['wpdm_test_state']['site_options'][ $key ] : $default;
}
function add_site_option( $key, $value ) {
	$GLOBALS['wpdm_test_state']['site_options'][ $key ] = $value;
	return true;
}
function update_site_option( $key, $value ) {
	$GLOBALS['wpdm_test_state']['site_options'][ $key ] = $value;
	return true;
}
function delete_site_option( $key ) {
	unset( $GLOBALS['wpdm_test_state']['site_options'][ $key ] );
	return true;
}
function set_site_transient( $key, $value, $expiration = 0 ) {
	$GLOBALS['wpdm_test_state']['site_transients'][ $key ] = $value;
	return true;
}
function get_site_transient( $key ) {
	return $GLOBALS['wpdm_test_state']['site_transients'][ $key ] ?? false;
}
function delete_site_transient( $key ) {
	unset( $GLOBALS['wpdm_test_state']['site_transients'][ $key ] );
	return true;
}
function get_blog_option( $blog_id, $key, $default = false ) {
	$bid = (int) $blog_id;
	return $GLOBALS['wpdm_test_state']['blog_options'][ $bid ][ $key ] ?? $default;
}
function update_blog_option( $blog_id, $key, $value ) {
	$bid = (int) $blog_id;
	$GLOBALS['wpdm_test_state']['blog_options'][ $bid ][ $key ] = $value;
	return true;
}
function delete_blog_option( $blog_id, $key ) {
	unset( $GLOBALS['wpdm_test_state']['blog_options'][ (int) $blog_id ][ $key ] );
	return true;
}
function get_option( $key, $default = false ) { return get_blog_option( get_current_blog_id(), $key, $default ); }
function update_option( $key, $value ) { return update_blog_option( get_current_blog_id(), $key, $value ); }
function switch_to_blog( $new_blog_id ) {
	$GLOBALS['wpdm_test_state']['blog_stack'][]      = $GLOBALS['wpdm_test_state']['current_blog_id'];
	$GLOBALS['wpdm_test_state']['current_blog_id']   = (int) $new_blog_id;
	$GLOBALS['wpdb']->blogid                         = (int) $new_blog_id;
	return true;
}
function restore_current_blog() {
	if ( ! empty( $GLOBALS['wpdm_test_state']['blog_stack'] ) ) {
		$prev                                          = (int) array_pop( $GLOBALS['wpdm_test_state']['blog_stack'] );
		$GLOBALS['wpdm_test_state']['current_blog_id'] = $prev;
		$GLOBALS['wpdb']->blogid                       = $prev;
	}
	return true;
}
function clean_blog_cache( $blog_id ) {}
function wp_cache_get( $key, $group = '' ) { return $GLOBALS['wpdm_test_state']['cache'][ $group . ':' . $key ] ?? false; }
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) { $GLOBALS['wpdm_test_state']['cache'][ $group . ':' . $key ] = $data; return true; }
function wp_cache_delete( $key, $group = '' ) { unset( $GLOBALS['wpdm_test_state']['cache'][ $group . ':' . $key ] ); return true; }
function wp_cache_flush_group( $group = '' ) { $GLOBALS['wpdm_test_state']['cache'] = array(); return true; }
function is_serialized( $data ) {
	if ( ! is_string( $data ) ) { return false; }
	$data = trim( $data );
	return 'N;' === $data || (bool) preg_match( '/^[aOsibd]:[0-9]+:/s', $data );
}
function add_filter( $hook, $cb, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['wpdm_test_state']['filters'][ $hook ][ $priority ][] = array( 'cb' => $cb, 'args' => $accepted_args );
	return true;
}
function remove_filter( $hook, $cb, $priority = 10 ) { return true; }
function apply_filters( $hook, $value, ...$rest ) {
	if ( empty( $GLOBALS['wpdm_test_state']['filters'][ $hook ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['wpdm_test_state']['filters'][ $hook ] );
	foreach ( $GLOBALS['wpdm_test_state']['filters'][ $hook ] as $cbs ) {
		foreach ( $cbs as $item ) {
			$params = array_slice( array_merge( array( $value ), $rest ), 0, max( 1, (int) $item['args'] ) );
			$value  = call_user_func_array( $item['cb'], $params );
		}
	}
	return $value;
}
function add_action( $hook, $cb, $priority = 10, $accepted_args = 1 ) { return add_filter( $hook, $cb, $priority, $accepted_args ); }
function remove_action( $hook, $cb, $priority = 10 ) { return true; }
function do_action( $hook, ...$args ) {
	if ( empty( $GLOBALS['wpdm_test_state']['filters'][ $hook ] ) ) {
		return;
	}
	ksort( $GLOBALS['wpdm_test_state']['filters'][ $hook ] );
	foreach ( $GLOBALS['wpdm_test_state']['filters'][ $hook ] as $cbs ) {
		foreach ( $cbs as $item ) {
			call_user_func_array( $item['cb'], array_slice( $args, 0, (int) $item['args'] ) );
		}
	}
}
function register_activation_hook( $file, $cb ) {}
function register_deactivation_hook( $file, $cb ) {}
function wp_next_scheduled( $hook ) { return time() + 3600; }
function wp_schedule_event( $ts, $rec, $hook ) { return true; }
function wp_unschedule_event( $ts, $hook ) { return true; }
function wp_clear_scheduled_hook( $hook ) { return 0; }
function load_plugin_textdomain( $d, $f = false, $p = '' ) { return true; }
function wp_register_ability_category( $slug, array $args ) {
	$GLOBALS['wpdm_test_state']['ability_cats'][ $slug ] = $args;
	return true;
}
function wp_has_ability_category( $slug ) { return isset( $GLOBALS['wpdm_test_state']['ability_cats'][ $slug ] ); }
function wp_register_ability( $name, array $args ) {
	$GLOBALS['wpdm_test_state']['abilities'][ $name ] = $args;
	return true;
}
function wp_has_ability( $name ) { return isset( $GLOBALS['wpdm_test_state']['abilities'][ $name ] ); }
function wp_get_abilities() { return $GLOBALS['wpdm_test_state']['abilities']; }

if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) {
		if ( is_object( $args ) ) {
			$parsed = get_object_vars( $args );
		} elseif ( is_array( $args ) ) {
			$parsed = $args;
		} else {
			parse_str( (string) $args, $parsed );
		}
		return is_array( $defaults ) ? array_merge( $defaults, $parsed ) : $parsed;
	}
}
if ( ! function_exists( 'disabled' ) ) {
	function disabled( $disabled, $current = true, $display = true ) {
		$res = ( (string) $disabled === (string) $current ) ? ' disabled="disabled"' : '';
		if ( $display ) {
			echo $res;
		}
		return $res;
	}
}
