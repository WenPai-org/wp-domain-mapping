<?php
/**
 * Admin functionality for WP Domain Mapping plugin
 *
 * @package WP Domain Mapping
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * WP Domain Mapping Admin Class
 */
require_once __DIR__ . '/trait-admin-dashboard-widget.php';
require_once __DIR__ . '/trait-admin-widget-ajax.php';
require_once __DIR__ . '/trait-admin-actions.php';
require_once __DIR__ . '/trait-admin-pages.php';

class WP_Domain_Mapping_Admin {

    use WP_Domain_Mapping_Admin_Dashboard_Widget_Trait;
    use WP_Domain_Mapping_Admin_Widget_Ajax_Trait;
    use WP_Domain_Mapping_Admin_Actions_Trait;
    use WP_Domain_Mapping_Admin_Pages_Trait;

    /**
     * Registered admin page hook suffixes.
     *
     * @var string[]
     */
    private $page_hooks = array();

    /**
     * Class instance
     *
     * @var WP_Domain_Mapping_Admin
     */
    private static $instance = null;

    /**
     * Database table names
     *
     * @var array
     */
    private $tables = array();

    /**
     * Get class instance
     *
     * @return WP_Domain_Mapping_Admin
     */
    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        $this->tables = dm_get_table_names();
        $this->init();
    }

    /**
     * Initialize admin functionality
     */
    private function init() {
        // Setup admin-related hooks
        $this->setup_admin_hooks();

        // Load admin pages
        require_once WP_DOMAIN_MAPPING_DIR_PATH . 'admin/pages.php';
    }

    /**
     * Setup admin hooks
     */
    private function setup_admin_hooks() {
        // Add menu pages
        add_action( 'admin_menu', array( $this, 'add_admin_pages' ) );
        add_action( 'network_admin_menu', array( $this, 'add_network_admin_pages' ) );

        // Add AJAX handlers
        add_action( 'wp_ajax_dm_handle_actions', array( $this, 'ajax_handle_actions' ) );

        // Add domain link to sites list
        add_filter( 'manage_sites_action_links', array( $this, 'add_domain_link_to_sites' ), 10, 2 );

        // Add custom columns
        add_filter( 'wpmu_blogs_columns', array( $this, 'add_domain_mapping_columns' ) );
        add_action( 'manage_blogs_custom_column', array( $this, 'display_domain_mapping_column' ), 1, 3 );
        add_action( 'manage_sites_custom_column', array( $this, 'display_domain_mapping_column' ), 1, 3 );

        // 添加仪表盘小工具
        add_action( 'wp_dashboard_setup', array( $this, 'add_dashboard_widget' ) );

        // 添加仪表盘小工具的AJAX处理
        add_action( 'wp_ajax_dm_refresh_widget_status', array( $this, 'ajax_refresh_widget_status' ) );
        add_action( 'wp_ajax_dm_quick_health_check', array( $this, 'ajax_quick_health_check' ) );

        // Handle user domain mapping actions
        if ( isset( $_GET['page'] ) && 'domainmapping' === $_GET['page'] ) {
            add_action( 'admin_init', array( $this, 'handle_user_domain_actions' ) );
        }

        // Enqueue admin scripts and styles
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
    }

    /**
     * Add admin menu pages
     */
    public function add_admin_pages() {
        global $current_site, $wpdb, $wp_db_version;

        if ( ! isset( $current_site ) && $wp_db_version >= 15260 ) {
            add_action( 'admin_notices', array( $this, 'domain_mapping_warning' ) );
            return false;
        }

        if ( isset($current_site->path) && $current_site->path != "/" ) {
            wp_die( esc_html__( "The domain mapping plugin only works if WordPress is installed in the root directory of your webserver. It is currently installed in '%s'.", 'wp-domain-mapping' ) );
        }

        if ( get_site_option( 'dm_user_settings' ) && $current_site->blog_id != $wpdb->blogid && ! $this->sunrise_warning( false ) ) {
            $hook = add_management_page(
                __( 'Domain Mapping', 'wp-domain-mapping' ),
                __( 'Domain Mapping', 'wp-domain-mapping' ),
                'manage_options',
                'domainmapping',
                array( $this, 'render_manage_page' )
            );
            if ( is_string( $hook ) && '' !== $hook ) {
                $this->page_hooks[] = $hook;
            }
        }
    }

    /**
     * Add network admin menu pages
     */
    public function add_network_admin_pages() {
        $hub_parent      = function_exists( 'apply_filters' ) ? (string) apply_filters( 'wpmultisite_hub_parent_slug', '' ) : '';
        $settings_parent = '' !== $hub_parent ? $hub_parent : 'settings.php';
        $sites_parent    = '' !== $hub_parent ? $hub_parent : 'sites.php';
        $settings_hook = add_submenu_page(
            $settings_parent,
            __( '域名映射设置', 'wp-domain-mapping' ),
            __( '域名映射', 'wp-domain-mapping' ),
            'manage_network',
            'domain-mapping',
            array( $this, 'render_admin_page' )
        );
        if ( is_string( $settings_hook ) && '' !== $settings_hook ) {
            $this->page_hooks[] = $settings_hook;
        }

        $domains_hook = add_submenu_page(
            $sites_parent,
            __( '独立域名管理', 'wp-domain-mapping' ),
            __( '独立域名', 'wp-domain-mapping' ),
            'manage_network',
            'domains',
            array( $this, 'render_domains_admin' )
        );
        if ( is_string( $domains_hook ) && '' !== $domains_hook ) {
            $this->page_hooks[] = $domains_hook;
        }
    }


    /**
     * Enqueue admin scripts and styles
     */
    /**
     * Checks whether the current admin screen hook belongs to this plugin,
     * including submenus mounted under the WPMultisite Hub ("主控") parent menu.
     *
     * @param string $hook Current admin screen hook suffix.
     * @return bool
     */
    public function is_plugin_admin_screen( $hook ) {
        $hook = (string) $hook;
        if ( '' === $hook ) {
            return false;
        }

        if ( in_array( $hook, $this->page_hooks, true ) ) {
            return true;
        }

        if ( in_array( $hook, array( 'sites_page_domains', 'settings_page_domain-mapping', 'tools_page_domainmapping' ), true ) ) {
            return true;
        }

        foreach ( array( '_page_domains', '_page_domain-mapping', '_page_domainmapping' ) as $suffix ) {
            $len = strlen( $suffix );
            if ( strlen( $hook ) >= $len && substr( $hook, -$len ) === $suffix ) {
                return true;
            }
        }

        return false;
    }

    public function enqueue_admin_assets( $hook ) {
        // Only load on our admin pages (supports native and Hub "主控" parent menus).
        if ( ! $this->is_plugin_admin_screen( $hook ) ) {
            return;
        }

        wp_enqueue_style(
            'wp-domain-mapping-admin',
            WP_DOMAIN_MAPPING_DIR_URL . 'assets/css/admin.css',
            array(),
            WP_DOMAIN_MAPPING_VERSION
        );

        wp_enqueue_script(
            'wp-domain-mapping-admin',
            WP_DOMAIN_MAPPING_DIR_URL . 'assets/js/admin.js',
            array( 'jquery' ),
            WP_DOMAIN_MAPPING_VERSION,
            true
        );

        wp_localize_script( 'wp-domain-mapping-admin', 'wpDomainMapping', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'domain_mapping' ),
            'messages' => array(
                'domainRequired' => __( 'Domain is required.', 'wp-domain-mapping' ),
                'siteRequired' => __( 'Site ID is required.', 'wp-domain-mapping' ),
                'saving' => __( 'Saving...', 'wp-domain-mapping' ),
                'processing' => __( 'Processing...', 'wp-domain-mapping' ),
                'error' => __( 'An error occurred.', 'wp-domain-mapping' ),
                'noSelection' => __( 'Please select at least one domain.', 'wp-domain-mapping' ),
                'invalidDomain' => __( 'Invalid domain format.', 'wp-domain-mapping' ),
                'checking' => __( 'Checking...', 'wp-domain-mapping' ), // 新增
            )
        ));
    }

    /**
     * Add "Domains" link to sites list
     *
     * @param array $actions The row actions
     * @param int $blog_id The blog ID
     * @return array Modified actions
     */
    public function add_domain_link_to_sites( $actions, $blog_id ) {
        $domains_url = add_query_arg(
            array( 'page' => 'domains', 'blog_id' => $blog_id ),
            network_admin_url( 'sites.php' )
        );

        $actions['domains'] = '<a href="' . esc_url( $domains_url ) . '">' .
                              esc_html__( 'Domains', 'wp-domain-mapping' ) . '</a>';

        return $actions;
    }

    /**
     * Add domain mapping columns to sites list
     *
     * @param array $columns The columns
     * @return array Modified columns
     */
    public function add_domain_mapping_columns( $columns ) {
        $columns['map'] = __( 'Mapping', 'wp-domain-mapping' );
        return $columns;
    }

    /**
     * Display domain mapping column content
     *
     * @param string $column The column name
     * @param int $blog_id The blog ID
     */
    public function display_domain_mapping_column( $column, $blog_id ) {
        global $wpdb;
        static $maps = false;

        if ( $column == 'map' ) {
            if ( $maps === false ) {
                $work = $wpdb->get_results( "SELECT blog_id, domain FROM {$this->tables['domains']} ORDER BY blog_id" );
                $maps = array();

                if ( $work ) {
                    foreach ( $work as $blog ) {
                        $maps[$blog->blog_id][] = $blog->domain;
                    }
                }
            }

            if ( ! empty( $maps[$blog_id] ) && is_array( $maps[$blog_id] ) ) {
                foreach ( $maps[$blog_id] as $blog ) {
                    echo esc_html( $blog ) . '<br />';
                }
            }
        }
    }

    /**
     * Default updated messages
     */
    public static function echo_default_updated_msg() {
        if ( ! isset( $_GET['updated'] ) ) {
            return;
        }

        switch ( $_GET['updated'] ) {
            case "add":
                $msg = __( 'New domain added.', 'wp-domain-mapping' );
                break;
            case "exists":
                $msg = __( 'New domain already exists.', 'wp-domain-mapping' );
                break;
            case "primary":
                $msg = __( 'New primary domain.', 'wp-domain-mapping' );
                break;
            case "del":
                $msg = __( 'Domain deleted.', 'wp-domain-mapping' );
                break;
            default:
                return;
        }

        echo "<div class='notice notice-success'><p>" . esc_html( $msg ) . "</p></div>";
    }
}

// Add default updated messages action
add_action( 'dm_echo_updated_msg', array( WP_Domain_Mapping_Admin::class, 'echo_default_updated_msg' ) );
