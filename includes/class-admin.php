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
        add_action( 'wp_ajax_dm_user_check_domain_health', array( $this, 'ajax_user_check_domain_health' ) );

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

        if ( $this->is_non_root_install() ) {
            add_action( 'network_admin_notices', array( $this, 'render_root_path_warning' ) );
            add_action( 'admin_notices', array( $this, 'render_root_path_warning' ) );
            return false;
        }

        if ( get_site_option( 'dm_user_settings' ) && $current_site->blog_id != $wpdb->blogid && ! $this->sunrise_warning( false ) ) {
            $hook = add_management_page(
                __( '域名映射', 'wp-domain-mapping' ),
                __( '域名映射', 'wp-domain-mapping' ),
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
        if ( $this->is_non_root_install() ) {
            add_action( 'network_admin_notices', array( $this, 'render_root_path_warning' ) );
        }
        $hub_parent      = function_exists( 'apply_filters' ) ? (string) apply_filters( 'wpmultisite_hub_parent_slug', '' ) : '';
        $settings_parent = '' !== $hub_parent ? $hub_parent : 'settings.php';
        $page_title      = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
            ? (string) WP_Domain_Mapping_Admin_Shell_Console::get_instance()->resolve_display()['name']
            : __( '文派多站点域名绑定', 'wp-domain-mapping' );
        $settings_hook   = add_submenu_page(
            $settings_parent,
            $page_title,
            __( '域名', 'wp-domain-mapping' ),
            'manage_network_options',
            'domain-mapping',
            array( $this, 'render_admin_page' )
        );
        if ( is_string( $settings_hook ) && '' !== $settings_hook ) {
            $this->page_hooks[] = $settings_hook;
        }

        // Hidden compatibility routes (no duplicate sidebar submenus; redirect to unified tabs).
        foreach ( array(
            'domains'                 => 'render_domains_admin',
            'domain-mapping-v3-tools' => 'render_v3_redirect',
        ) as $legacy_slug => $cb ) {
            $legacy_hook = add_submenu_page( null, __( '域名映射', 'wp-domain-mapping' ), '', 'manage_network_options', $legacy_slug, array( $this, $cb ) );
            if ( is_string( $legacy_hook ) && '' !== $legacy_hook ) {
                $this->page_hooks[] = $legacy_hook;
            }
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
        if ( ( 'index.php' === $hook || 'sites.php' === $hook ) && class_exists( 'Wenpai_Admin_Loader', false ) ) {
            Wenpai_Admin_Loader::enqueue( array( 'full' => false ) );
            return;
        }
        // Only load on our admin pages (supports native and Hub "主控" parent menus).
        if ( ! $this->is_plugin_admin_screen( $hook ) ) {
            return;
        }

        $style_deps = array();
        if ( class_exists( 'Wenpai_Admin_Loader', false ) ) {
            Wenpai_Admin_Loader::enqueue(
                array(
                    'screen' => (string) $hook,
                    'body'   => 'wp-domain-mapping-admin',
                )
            );
            $style_deps[] = Wenpai_Admin_Loader::STYLE_HANDLE;
        }

        wp_enqueue_style(
            'wp-domain-mapping-admin',
            WP_DOMAIN_MAPPING_DIR_URL . 'assets/css/admin.css',
            $style_deps,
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
            'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'domain_mapping' ),
            'nonces'   => array(
                'domainMapping'   => wp_create_nonce( 'domain_mapping' ),
                'healthCheck'     => wp_create_nonce( 'dm_check_domain_health' ),
                'userHealthCheck' => wp_create_nonce( 'dm_user_check_domain_health' ),
                'healthBatch'     => wp_create_nonce( 'dm_check_domain_health_batch' ),
                'healthStop'      => wp_create_nonce( 'dm_stop_health_check' ),
                'importCsv'       => wp_create_nonce( 'domain_mapping_import' ),
            ),
            'messages' => array(
                'domainRequired' => __( '请输入独立域名。', 'wp-domain-mapping' ),
                'siteRequired'   => __( '请选择或输入站点 ID。', 'wp-domain-mapping' ),
                'saving'         => __( '正在保存...', 'wp-domain-mapping' ),
                'processing'     => __( '正在处理...', 'wp-domain-mapping' ),
                'error'          => __( '操作失败，请稍后重试。', 'wp-domain-mapping' ),
                'noSelection'    => __( '请至少选择一条域名记录。', 'wp-domain-mapping' ),
                'invalidDomain'  => __( '域名格式无效。', 'wp-domain-mapping' ),
                'checking'       => __( '检测中...', 'wp-domain-mapping' ),
                'copied'         => __( '已复制', 'wp-domain-mapping' ),
                'copyFailed'     => __( '复制失败，请手动选中复制。', 'wp-domain-mapping' ),
                'importing'      => __( '正在上传并导入 CSV...', 'wp-domain-mapping' ),
                'importError'    => __( 'CSV 导入请求失败，请检查文件格式与网络。', 'wp-domain-mapping' ),
                'dnsCheckDone'   => __( '已完成 DNS 与 HTTPS 解析检测。', 'wp-domain-mapping' ),
                'dnsCheckFailed' => __( '解析检测失败，请稍后重试。', 'wp-domain-mapping' ),
            ),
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
        $domains_url = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
            ? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->page_url( array( 'tab' => 'domains', 'blog_id' => absint( $blog_id ) ) )
            : add_query_arg( array( 'page' => 'domain-mapping', 'tab' => 'domains', 'blog_id' => absint( $blog_id ) ), network_admin_url( 'settings.php' ) );

        $actions['domains'] = '<a href="' . esc_url( $domains_url ) . '">' .
                              esc_html__( '域名映射', 'wp-domain-mapping' ) . '</a>';

        return $actions;
    }

    /**
     * Add domain mapping columns to sites list
     *
     * @param array $columns The columns
     * @return array Modified columns
     */
    public function add_domain_mapping_columns( $columns ) {
        $columns['map'] = __( '映射域名', 'wp-domain-mapping' );
        return $columns;
    }

    /**
     * Display domain mapping column content
     *
     * @param string $column The column name
     * @param int $blog_id The blog ID
     */
    public function display_domain_mapping_column( $column, $blog_id ) {
        global $wpdb, $wp_list_table;
        static $maps = null;

        if ( 'map' !== $column || ! dm_table_exists( 'domains' ) ) {
            return;
        }

        if ( null === $maps ) {
            $maps = array();
            $ids  = array();
            if ( is_object( $wp_list_table ) && ! empty( $wp_list_table->items ) && is_array( $wp_list_table->items ) ) {
                foreach ( $wp_list_table->items as $item ) {
                    $id = is_array( $item ) ? (int) ( $item['blog_id'] ?? 0 ) : (int) ( $item->blog_id ?? 0 );
                    if ( $id > 0 ) {
                        $ids[] = $id;
                    }
                }
            }
            $ids = array_values( array_unique( $ids ) );
            if ( ! empty( $ids ) ) {
                $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
                $work         = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT blog_id, domain FROM {$this->tables['domains']} WHERE blog_id IN ({$placeholders}) ORDER BY active DESC, domain ASC",
                        ...$ids
                    )
                );
                foreach ( (array) $work as $row ) {
                    $maps[ (int) $row->blog_id ][] = (string) $row->domain;
                }
            }
        }

        $blog_id = (int) $blog_id;
        if ( ! array_key_exists( $blog_id, $maps ) ) {
            $rows             = dm_get_domains_by_blog_id_cached( $blog_id );
            $maps[ $blog_id ] = array_map( static fn( $r ) => (string) $r->domain, is_array( $rows ) ? $rows : array() );
        }

        if ( ! empty( $maps[ $blog_id ] ) ) {
            foreach ( $maps[ $blog_id ] as $dom ) {
                echo esc_html( $dom ) . '<br />';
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
                $msg = __( '域名映射已添加。', 'wp-domain-mapping' );
                break;
            case "exists":
                $msg = __( '该域名已存在映射记录。', 'wp-domain-mapping' );
                break;
            case "primary":
                $msg = __( '主域名已更新。', 'wp-domain-mapping' );
                break;
            case "del":
                $msg = __( '已解除域名映射。', 'wp-domain-mapping' );
                break;
            default:
                return;
        }

        echo "<div class='notice notice-success'><p>" . esc_html( $msg ) . "</p></div>";
    }
}

// Add default updated messages action
add_action( 'dm_echo_updated_msg', array( WP_Domain_Mapping_Admin::class, 'echo_default_updated_msg' ) );
