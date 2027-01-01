<?php
/**
 * Plugin Name: 文派多站点域名绑定
 * Plugin URI: https://wpmultisite.com/plugins/wp-domain-mapping/
 * Description: 文派多站点域名绑定（WP Domain Mapping）：为 WordPress 多站点子站绑定独立域名，支持前后台双域路由、DNS 与 SSL 健康巡检、CSV 批量导入导出及批量 URL 改写。
 * Version: 3.0.0
 * Author: 文派开源
 * Author URI: https://wpcy.com
 * Update URI: https://updates.wenpai.net
 * Network: true
 * Requires at least: 6.7
 * Tested up to: 7.2
 * Requires PHP: 7.4
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-domain-mapping
 * Domain Path: /languages
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define plugin constants.
define( 'WP_DOMAIN_MAPPING_VERSION', '3.0.0' );
define( 'WP_DOMAIN_MAPPING_DIR_URL', plugin_dir_url( __FILE__ ) );
define( 'WP_DOMAIN_MAPPING_DIR_PATH', plugin_dir_path( __FILE__ ) );
define( 'WP_DOMAIN_MAPPING_BASENAME', plugin_basename( __FILE__ ) );

// Define table name constants if not already defined (backward compatible with sunrise.php).
if ( ! defined( 'WP_DOMAIN_MAPPING_TABLE_DOMAINS' ) ) {
	define( 'WP_DOMAIN_MAPPING_TABLE_DOMAINS', 'domain_mapping' );
	define( 'WP_DOMAIN_MAPPING_TABLE_LOGINS', 'domain_mapping_logins' );
	define( 'WP_DOMAIN_MAPPING_TABLE_LOGS', 'domain_mapping_logs' );
}

// Include core and legacy modules.
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/functions.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-core.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-admin.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-tools.php';

// Include v3.0 modules (updater, precheck, dual-host routing, batch URL rewriter, abilities).
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-wenpai-updater.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-domain-checker.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-dual-host.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-v3-cross-domain-sso.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-url-rewriter.php';
// Dual-kernel WenPai Admin UI & Plugin Core.
if ( file_exists( WP_DOMAIN_MAPPING_DIR_PATH . 'lib/wenpai-admin-ui/php/load.php' ) ) {
	require_once WP_DOMAIN_MAPPING_DIR_PATH . 'lib/wenpai-admin-ui/php/load.php';
}
if ( file_exists( WP_DOMAIN_MAPPING_DIR_PATH . 'lib/wenpai-admin-ui/core/load.php' ) ) {
	require_once WP_DOMAIN_MAPPING_DIR_PATH . 'lib/wenpai-admin-ui/core/load.php';
}
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-admin-shell-console.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-v3-network-admin.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-abilities.php';
require_once WP_DOMAIN_MAPPING_DIR_PATH . 'includes/class-dashboard-widgets.php';


/**
 * Main Domain Mapping Class.
 */
class WP_Domain_Mapping {

	/**
	 * Plugin instance.
	 *
	 * @var WP_Domain_Mapping|null
	 */
	private static $instance = null;

	/**
	 * Core instance.
	 *
	 * @var WP_Domain_Mapping_Core
	 */
	public $core;

	/**
	 * Admin instance.
	 *
	 * @var WP_Domain_Mapping_Admin
	 */
	public $admin;

	/**
	 * Tools instance.
	 *
	 * @var WP_Domain_Mapping_Tools
	 */
	public $tools;

	/**
	 * Dual-host routing instance.
	 *
	 * @var WP_Domain_Mapping_Dual_Host
	 */
	public $dual_host;

	/**
	 * Cross-domain SSO instance.
	 *
	 * @var WPDM_V3_Cross_Domain_SSO
	 */
	public $sso;

	/**
	 * Network Admin v3 tools page instance.
	 *
	 * @var WP_Domain_Mapping_V3_Network_Admin
	 */
	public $v3_network_admin;

	/**
	 * Get plugin instance.
	 *
	 * @return WP_Domain_Mapping
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->init();
	}

	/**
	 * Initialize plugin components and WordPress hooks.
	 *
	 * @return void
	 */
	private function init() {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		$this->setup_updater();

		$this->core             = WP_Domain_Mapping_Core::get_instance();
		$this->dual_host        = WP_Domain_Mapping_Dual_Host::get_instance();
		$this->sso              = WPDM_V3_Cross_Domain_SSO::get_instance();
		$this->admin            = WP_Domain_Mapping_Admin::get_instance();
		$this->tools            = WP_Domain_Mapping_Tools::get_instance();
		WP_Domain_Mapping_Admin_Shell_Console::get_instance();
		$this->v3_network_admin = WP_Domain_Mapping_V3_Network_Admin::get_instance();

		WP_Domain_Mapping_Abilities::init();

		register_activation_hook( __FILE__, array( $this, 'plugin_activation' ) );
		register_deactivation_hook( __FILE__, array( $this, 'plugin_deactivation' ) );
	}

	/**
	 * Load plugin textdomain.
	 *
	 * @return void
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'wp-domain-mapping', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}

	/**
	 * Setup WenPai Bridge update client via Update URI: https://updates.wenpai.net.
	 *
	 * @return void
	 */
	private function setup_updater() {
		if ( class_exists( '\\WenPai\\PluginCore\\Updater\\UpdaterClient' ) ) {
			( new \WenPai\PluginCore\Updater\UpdaterClient( WP_DOMAIN_MAPPING_BASENAME, WP_DOMAIN_MAPPING_VERSION, array( 'slug' => 'wp-domain-mapping' ) ) )->register();
		} elseif ( class_exists( 'WP_Domain_Mapping_Updater' ) ) {
			new WP_Domain_Mapping_Updater( WP_DOMAIN_MAPPING_BASENAME, WP_DOMAIN_MAPPING_VERSION );
		}
		if ( class_exists( 'WP_Domain_Mapping_Dashboard_Widgets' ) ) {
			WP_Domain_Mapping_Dashboard_Widgets::register_hooks();
		}
	}

	/**
	 * Actions to perform on plugin activation.
	 *
	 * @return void
	 */
	public function plugin_activation() {
		$this->core->create_tables( true );
		$this->core->get_hash();
		$this->tools->schedule_health_check();
	}

	/**
	 * Actions to perform on plugin deactivation.
	 *
	 * @return void
	 */
	public function plugin_deactivation() {
		$this->tools->unschedule_health_check();
	}
}

/**
 * Initialize the plugin singleton.
 *
 * @return WP_Domain_Mapping
 */
function wp_domain_mapping_init() {
	return WP_Domain_Mapping::get_instance();
}
if ( function_exists( 'did_action' ) && did_action( 'plugins_loaded' ) ) {
	wp_domain_mapping_init();
} elseif ( function_exists( 'add_action' ) ) {
	add_action( 'plugins_loaded', 'wp_domain_mapping_init', 10 );
} else {
	wp_domain_mapping_init();
}

// Bisheng Open Plugin Editable Contract v1.0 (zero lock-in; lazy path registration only).
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'bisheng_plugin_manifests', static function ( $manifests ) {
		if ( is_array( $manifests ) ) {
			$manifests['wp-domain-mapping'] = __DIR__ . '/bisheng.json';
		}
		return $manifests;
	} );
}
