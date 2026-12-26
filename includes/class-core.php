<?php
/**
 * Core functionality for WP Domain Mapping plugin.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-core-remote-login.php';

/**
 * WP Domain Mapping Core Class.
 */
class WP_Domain_Mapping_Core {

	use WP_Domain_Mapping_Core_Remote_Login_Trait;

	/** @var WP_Domain_Mapping_Core|null */
	private static $instance = null;

	/** @var bool Whether tables have been verified/created in current request. */
	private static $tables_created = false;

	/** @var array<string, string> */
	private $tables = array();

	/** Get class instance. */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Reset in-request schema initialization state (for activation retry and tests).
	 *
	 * @return void
	 */
	public static function reset_schema_state() {
		self::$tables_created = false;
		if ( function_exists( 'dm_reset_table_exists_cache' ) ) {
			dm_reset_table_exists_cache();
		}
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->tables = dm_get_table_names();
		$this->init();
	}

	/**
	 * Initialize core functionality.
	 *
	 * @return void
	 */
	private function init() {
		$this->setup_general_hooks();

		if ( defined( 'DOMAIN_MAPPING' ) ) {
			$this->setup_domain_mapping_filters();
		} else {
			add_filter( 'admin_url', array( $this, 'domain_mapping_adminurl' ), 10, 3 );
		}
	}

	/**
	 * Setup general hooks.
	 *
	 * @return void
	 */
	private function setup_general_hooks() {
		add_action( 'wp_delete_site', array( $this, 'on_delete_site' ), 10, 1 );
		add_action( 'template_redirect', array( $this, 'redirect_to_mapped_domain' ) );
		add_action( 'admin_init', array( $this, 'redirect_admin' ) );

		if ( isset( $_GET['dm'] ) ) {
			add_action( 'template_redirect', array( $this, 'remote_login_js' ) );
		}
	}

	/**
	 * Setup domain mapping filters when DOMAIN_MAPPING is defined.
	 *
	 * @return void
	 */
	private function setup_domain_mapping_filters() {
		add_filter( 'plugins_url', array( $this, 'domain_mapping_plugins_uri' ), 1 );
		add_filter( 'theme_root_uri', array( $this, 'domain_mapping_themes_uri' ), 1 );
		add_filter( 'pre_option_siteurl', array( $this, 'domain_mapping_siteurl' ) );
		add_filter( 'pre_option_home', array( $this, 'domain_mapping_siteurl' ) );
		add_filter( 'the_content', array( $this, 'domain_mapping_post_content' ) );
		add_action( 'wp_head', array( $this, 'remote_login_js_loader' ) );
		add_action( 'login_head', array( $this, 'redirect_login_to_orig' ) );
		add_action( 'wp_logout', array( $this, 'remote_logout_loader' ), 9999 );

		add_filter( 'stylesheet_uri', array( $this, 'domain_mapping_post_content' ) );
		add_filter( 'stylesheet_directory', array( $this, 'domain_mapping_post_content' ) );
		add_filter( 'stylesheet_directory_uri', array( $this, 'domain_mapping_post_content' ) );
		add_filter( 'template_directory', array( $this, 'domain_mapping_post_content' ) );
		add_filter( 'template_directory_uri', array( $this, 'domain_mapping_post_content' ) );
		add_filter( 'plugins_url', array( $this, 'domain_mapping_post_content' ) );
	}

	/**
	 * Create required database tables.
	 *
	 * Permits network admins, WP-CLI executions (where current user ID may be 0),
	 * and plugin activation hooks to create tables idempotently.
	 *
	 * @param bool $force Bypass user capability check during trusted plugin activation.
	 * @return bool True when tables were created or verified, false when caller lacks permission.
	 */
	public function create_tables( $force = false ) {
		global $wpdb;

		$is_cli        = defined( 'WP_CLI' ) && WP_CLI;
		$is_activation = (bool) $force || (
			function_exists( 'doing_action' ) &&
			defined( 'WP_DOMAIN_MAPPING_BASENAME' ) &&
			doing_action( 'activate_' . WP_DOMAIN_MAPPING_BASENAME )
		);

		if ( ! $is_activation && ! $is_cli && ! dm_is_site_admin() ) {
			return false;
		}

		$this->tables = dm_get_table_names();
		$this->get_hash();

		if ( ! $force && self::$tables_created ) {
			return true;
		}

		$created         = 0;
		$charset_collate = $wpdb->get_charset_collate();

		if ( ! dm_table_exists( 'domains', true ) ) {
			$wpdb->query(
				"CREATE TABLE IF NOT EXISTS `{$this->tables['domains']}` (
					`id` bigint(20) NOT NULL auto_increment,
					`blog_id` bigint(20) NOT NULL,
					`domain` varchar(191) NOT NULL,
					`active` tinyint(4) default '1',
					PRIMARY KEY  (`id`),
					UNIQUE KEY `domain` (`domain`),
					KEY `blog_active` (`blog_id`, `active`)
				) $charset_collate;"
			);
			$created = 1;
		}

		if ( ! dm_table_exists( 'logins', true ) ) {
			$wpdb->query(
				"CREATE TABLE IF NOT EXISTS `{$this->tables['logins']}` (
					`id` varchar(64) NOT NULL,
					`user_id` bigint(20) NOT NULL,
					`blog_id` bigint(20) NOT NULL,
					`t` timestamp NOT NULL default CURRENT_TIMESTAMP,
					PRIMARY KEY  (`id`),
					KEY `user_blog` (`user_id`, `blog_id`),
					KEY `timestamp` (`t`)
				) $charset_collate;"
			);
			$created = 1;
		}

		if ( ! dm_table_exists( 'logs', true ) ) {
			$wpdb->query(
				"CREATE TABLE IF NOT EXISTS `{$this->tables['logs']}` (
					`id` bigint(20) NOT NULL auto_increment,
					`user_id` bigint(20) NOT NULL,
					`action` varchar(50) NOT NULL,
					`domain` varchar(191) NOT NULL,
					`blog_id` bigint(20) NOT NULL,
					`timestamp` timestamp NOT NULL default CURRENT_TIMESTAMP,
					PRIMARY KEY (`id`),
					KEY `blog_timestamp` (`blog_id`, `timestamp`),
					KEY `user_action` (`user_id`, `action`),
					KEY `domain_action` (`domain`, `action`),
					KEY `timestamp` (`timestamp`)
				) $charset_collate;"
			);
			$created = 1;
		}

		if ( $created ) {
			dm_reset_table_exists_cache();
			if ( ! $is_cli ) {
				add_action( 'admin_notices', static function () {
					echo '<div class="notice notice-success"><p>' . esc_html__( 'Domain mapping database tables created.', 'wp-domain-mapping' ) . '</p></div>';
				} );
			}
		}

		self::$tables_created = true;
		return true;
	}

	/**
	 * Delete blog domain mappings when a blog is deleted.
	 *
	 * @param int  $blog_id The blog ID.
	 * @param bool $drop    Whether to drop tables.
	 * @return void
	 */
	/** Handles `wp_delete_site` to clean domain mappings and dual-host metadata. */
	public function on_delete_site( $old_site ) {
		$blog_id = is_object( $old_site ) ? (int) ( $old_site->blog_id ?? 0 ) : (int) $old_site;
		if ( $blog_id > 0 ) { $this->delete_blog_domain_mapping( $blog_id, true ); }
	}

	public function delete_blog_domain_mapping( $blog_id, $drop = true ) {
		global $wpdb;

		$blog_id = (int) $blog_id;
		if ( $blog_id <= 0 || ! $drop ) {
			return;
		}

		$domains = array();
		if ( dm_table_exists( 'domains' ) ) {
			$found = $wpdb->get_col(
				$wpdb->prepare( "SELECT domain FROM {$this->tables['domains']} WHERE blog_id = %d", $blog_id )
			);
			$domains = is_array( $found ) ? $found : array();
			do_action( 'dm_delete_blog_domain_mappings', $domains );
			$wpdb->delete( $this->tables['domains'], array( 'blog_id' => $blog_id ), array( '%d' ) );
		}

		$admin_hosts = get_site_option( 'dm_site_admin_hosts', array() );
		if ( is_array( $admin_hosts ) && isset( $admin_hosts[ $blog_id ] ) ) {
			if ( '' !== (string) $admin_hosts[ $blog_id ] ) { $domains[] = (string) $admin_hosts[ $blog_id ]; }
			unset( $admin_hosts[ $blog_id ] );
			update_site_option( 'dm_site_admin_hosts', $admin_hosts );
		}
		if ( function_exists( 'delete_blog_option' ) ) { $opt_tbl = isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ? $wpdb->get_blog_prefix( $blog_id ) . 'options' : '';
		if ( '' !== $opt_tbl && $opt_tbl === (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $opt_tbl ) ) ) {
			delete_blog_option( $blog_id, 'dm_admin_host' );
		} }
		dm_clear_domain_cache( $blog_id, $domains );
	}

	/**
	 * Redirect to mapped domain.
	 *
	 * @return void
	 */
	public function redirect_to_mapped_domain() {
		global $current_blog;

		if ( is_main_site() || ( isset( $_GET['preview'] ) && 'true' == $_GET['preview'] ) ||
			( isset( $_POST['customize'] ) && isset( $_POST['theme'] ) && 'on' == $_POST['customize'] ) ) {
			return;
		}

		$protocol = is_ssl() ? 'https://' : 'http://';
		$url      = $this->domain_mapping_siteurl( false );

		if ( $url && $url != untrailingslashit( $protocol . $current_blog->domain . $current_blog->path ) ) {
			$redirect    = get_site_option( 'dm_301_redirect' ) ? 301 : 302;
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? str_replace( array( "\r", "\n", "\0" ), '', (string) $_SERVER['REQUEST_URI'] ) : '/';
			$request_uri = '/' . ltrim( $request_uri, "/\\ \t" );
			$blog_path   = isset( $current_blog->path ) ? (string) $current_blog->path : '/';

			if ( '/' !== $blog_path && 0 === strpos( $request_uri, $blog_path ) && ( ( defined( 'VHOST' ) && 'yes' != constant( 'VHOST' ) ) ||
				( defined( 'SUBDOMAIN_INSTALL' ) && false == constant( 'SUBDOMAIN_INSTALL' ) ) ) ) {
				$request_uri = '/' . ltrim( substr( $request_uri, strlen( $blog_path ) ), '/' );
			}

			wp_redirect( untrailingslashit( (string) $url ) . $request_uri, $redirect );
			exit;
		}
	}

	/**
	 * Redirect admin area if needed.
	 *
	 * @return void
	 */
	public function redirect_admin() {
		if ( empty( $_SERVER['REQUEST_URI'] ) || empty( $_SERVER['HTTP_HOST'] ) ) {
			return;
		}
		$raw_uri = str_replace( array( "\r", "\n", "\0" ), '', (string) $_SERVER['REQUEST_URI'] );
		if ( false !== strpos( $raw_uri, 'wp-admin/admin-ajax.php' ) ) {
			return;
		}
		$req_host = strtolower( rtrim( (string) preg_replace( '/:\d+$/', '', trim( (string) $_SERVER['HTTP_HOST'] ) ), '.' ) );
		$safe_uri = '/' . ltrim( $raw_uri, "/\\ \t" );

		if ( get_site_option( 'dm_redirect_admin' ) ) {
			$url         = (string) $this->get_original_url( 'siteurl' );
			$target_host = strtolower( rtrim( (string) wp_parse_url( $url, PHP_URL_HOST ), '.' ) );
			if ( '' !== $target_host && $target_host !== $req_host ) {
				wp_redirect( untrailingslashit( $url ) . $safe_uri );
				exit;
			}
		} else {
			global $current_blog;
			$url         = $this->domain_mapping_siteurl( false );
			$target_host = is_string( $url ) ? strtolower( rtrim( (string) wp_parse_url( $url, PHP_URL_HOST ), '.' ) ) : '';
			$blog_path   = ( is_object( $current_blog ) && isset( $current_blog->path ) ) ? (string) $current_blog->path : '/';
			$admin_uri   = ( '/' !== $blog_path && 0 === strpos( $safe_uri, $blog_path ) ) ? '/' . ltrim( substr( $safe_uri, strlen( $blog_path ) ), '/' ) : $safe_uri;
			if ( '' !== $target_host && $target_host !== $req_host ) {
				wp_redirect( untrailingslashit( (string) $url ) . $admin_uri );
				exit;
			}
		}
	}

	/**
	 * Map domain for site URL.
	 *
	 * @param string|false $setting The setting value.
	 * @return string|false The mapped URL.
	 */
	public function domain_mapping_siteurl( $setting ) {
		global $wpdb;
		static $return_url = array();

		if ( isset( $return_url[ $wpdb->blogid ] ) ) {
			if ( false !== $return_url[ $wpdb->blogid ] ) {
				return $return_url[ $wpdb->blogid ];
			}
			return $setting;
		}

		if ( ! dm_table_exists( 'domains' ) ) {
			return $setting;
		}

		$s      = $wpdb->suppress_errors();
		$domain = null;

		if ( 1 == get_site_option( 'dm_no_primary_domain' ) ) {
			if ( isset( $_SERVER['HTTP_HOST'] ) ) {
				$req_host = strtolower( rtrim( (string) preg_replace( '/:\d+$/', '', trim( (string) $_SERVER['HTTP_HOST'] ) ), '.' ) );
				$domain   = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT domain FROM {$this->tables['domains']} WHERE blog_id = %d AND domain = %s LIMIT 1",
						$wpdb->blogid,
						$req_host
					)
				);

				if ( null == $domain ) {
					$wpdb->suppress_errors( $s );
					$return_url[ $wpdb->blogid ] = untrailingslashit( $this->get_original_url( 'siteurl' ) );
					return $return_url[ $wpdb->blogid ];
				}
			}
		} else {
			$domain = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT domain FROM {$this->tables['domains']} WHERE blog_id = %d AND active = 1 LIMIT 1",
					$wpdb->blogid
				)
			);

			if ( null == $domain ) {
				$wpdb->suppress_errors( $s );
				$return_url[ $wpdb->blogid ] = untrailingslashit( $this->get_original_url( 'siteurl' ) );
				return $return_url[ $wpdb->blogid ];
			}
		}

		$wpdb->suppress_errors( $s );

		$protocol = is_ssl() ? 'https://' : 'http://';

		if ( $domain ) {
			$return_url[ $wpdb->blogid ] = untrailingslashit( $protocol . $domain );
			$setting                     = $return_url[ $wpdb->blogid ];
		} else {
			$return_url[ $wpdb->blogid ] = false;
		}

		return $setting;
	}

	/**
	 * Get the original URL for a site.
	 *
	 * @param string $url_type The URL type (siteurl or home).
	 * @param int    $blog_id  The blog ID.
	 * @return string The original URL.
	 */
	public function get_original_url( $url_type, $blog_id = 0 ) {
		global $wpdb;
		$id  = $blog_id ? $blog_id : $wpdb->blogid;
		$key = $id . '|' . (string) $url_type;
		static $orig_urls = array();
		if ( ! isset( $orig_urls[ $key ] ) ) {
			if ( defined( 'DOMAIN_MAPPING' ) ) {
				remove_filter( 'pre_option_' . $url_type, array( $this, 'domain_mapping_siteurl' ) );
			}
			$orig_url          = 0 == $blog_id ? (string) get_option( $url_type ) : (string) get_blog_option( $blog_id, $url_type );
			$orig_urls[ $key ] = is_ssl() ? str_replace( 'http://', 'https://', $orig_url ) : str_replace( 'https://', 'http://', $orig_url );
			if ( defined( 'DOMAIN_MAPPING' ) ) {
				add_filter( 'pre_option_' . $url_type, array( $this, 'domain_mapping_siteurl' ) );
			}
		}
		return $orig_urls[ $key ];
	}

	/**
	 * Map domain for admin URL.
	 *
	 * @param string $url     The URL.
	 * @param string $path    The path.
	 * @param int    $blog_id The blog ID.
	 * @return string The mapped URL.
	 */
	public function domain_mapping_adminurl( $url, $path, $blog_id = 0 ) {
		$index = strpos( $url, '/wp-admin' );

		if ( false !== $index ) {
			$url = $this->get_original_url( 'siteurl', $blog_id ) . substr( $url, $index );

			if ( ( is_ssl() || force_ssl_admin() ) && 0 === strpos( $url, 'http://' ) ) {
				$url = 'https://' . substr( $url, 7 );
			}
		}

		return $url;
	}

	/**
	 * Map domains in post content.
	 *
	 * @param string $post_content The post content.
	 * @return string The mapped content.
	 */
	public function domain_mapping_post_content( $post_content ) {
		$orig_url = $this->get_original_url( 'siteurl' );
		$url      = $this->domain_mapping_siteurl( 'NA' );

		if ( 'NA' == $url ) {
			return $post_content;
		}

		return str_replace( $orig_url, $url, $post_content );
	}

	/**
	 * Map domains in plugin URLs.
	 *
	 * @param string      $full_url The full URL.
	 * @param string|null $path     The path.
	 * @param string|null $plugin   The plugin.
	 * @return string The mapped URL.
	 */
	public function domain_mapping_plugins_uri( $full_url, $path = null, $plugin = null ) {
		$pos = defined( 'PLUGINDIR' ) ? stripos( (string) $full_url, PLUGINDIR ) : false;
		return ( false !== $pos && $pos > 0 ) ? get_option( 'siteurl' ) . substr( (string) $full_url, $pos - 1 ) : $full_url;
	}

	/**
	 * Map domains in theme URLs.
	 *
	 * @param string $full_url The full URL.
	 * @return string The mapped URL.
	 */
	public function domain_mapping_themes_uri( $full_url ) {
		return str_replace( $this->get_original_url( 'siteurl' ), get_option( 'siteurl' ), $full_url );
	}

	/**
	 * Get the domain mapping hash.
	 *
	 * @return string The hash.
	 */
	public function get_hash() {
		$remote_login_hash = get_site_option( 'dm_hash' );

		if ( empty( $remote_login_hash ) || ! is_string( $remote_login_hash ) ) {
			$remote_login_hash = $this->generate_secure_token();
			update_site_option( 'dm_hash', $remote_login_hash );
		}

		return $remote_login_hash;
	}
}
