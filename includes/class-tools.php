<?php
/**
 * Tools functionality for WP Domain Mapping plugin
 * Integrates health check, import/export, and site ID display features
 *
 * @package WP Domain Mapping
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * WP Domain Mapping Tools Class
 */
require_once __DIR__ . '/trait-tools-health-batch.php';
require_once __DIR__ . '/trait-tools-health-probes.php';
require_once __DIR__ . '/trait-tools-import-export.php';

class WP_Domain_Mapping_Tools {

    use WP_Domain_Mapping_Tools_Health_Batch_Trait;
    use WP_Domain_Mapping_Tools_Health_Probes_Trait;
    use WP_Domain_Mapping_Tools_Import_Export_Trait;

    /**
     * Class instance
     *
     * @var WP_Domain_Mapping_Tools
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
     * @return WP_Domain_Mapping_Tools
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
     * Initialize tools functionality
     */
    private function init() {
        // Setup hooks
        $this->setup_hooks();

        // Initialize cron for health checks
        $this->initialize_cron();
    }

    /**
     * Setup hooks
     */
    private function setup_hooks() {
        // Add Site ID to toolbar (only in multisite)
        if ( is_multisite() ) {
            add_action( 'admin_bar_menu', array( $this, 'add_site_id_to_toolbar' ), 100 );

            // Add Site ID column to sites list
            add_filter( 'manage_sites-network_columns', array( $this, 'add_site_id_column' ), 20 );
            add_action( 'manage_sites_custom_column', array( $this, 'display_site_id_column' ), 10, 2 );
            add_action( 'admin_print_styles', array( $this, 'site_id_column_style' ) );

            // Add SSL and Reachable columns
            add_filter( 'manage_sites-network_columns', array( $this, 'add_ssl_reachable_columns' ), 25 );
            add_filter( 'wpmu_blogs_columns', array( $this, 'add_ssl_reachable_columns' ), 25 );
            add_action( 'manage_blogs_custom_column', array( $this, 'display_ssl_reachable_column' ), 15, 3 );
            add_action( 'manage_sites_custom_column', array( $this, 'display_ssl_reachable_column' ), 15, 3 );
        }

        // AJAX handlers
        add_action( 'wp_ajax_dm_check_domain_health', array( $this, 'ajax_check_domain_health' ) );
        add_action( 'wp_ajax_dm_check_domain_health_batch', array( $this, 'ajax_check_domain_health_batch' ) );
        add_action( 'wp_ajax_dm_import_csv', array( $this, 'ajax_import_csv' ) );
        add_action( 'wp_ajax_dm_stop_health_check', array( $this, 'ajax_stop_health_check' ) );

        // Scheduled tasks
        add_action( 'dm_domain_health_check', array( $this, 'scheduled_health_check' ) );
        add_action( 'dm_domain_health_check_batch', array( $this, 'process_health_check_batch' ) );
        add_action( 'dm_cleanup_stuck_health_check', array( $this, 'cleanup_stuck_health_check' ) );

        // Admin init actions
        add_action( 'admin_init', array( $this, 'handle_export' ) );
        add_action( 'admin_init', array( $this, 'handle_health_manual_check' ) );
        add_action( 'admin_init', array( $this, 'handle_health_settings_save' ) );

        // WP-Cron status is surfaced inside Tab 5 Environment Self-Check (no raw English admin_notices).

        // Add cleanup hook - check for stuck health checks every hour
        if ( ! wp_next_scheduled( 'dm_cleanup_stuck_health_check' ) ) {
            wp_schedule_event( time(), 'hourly', 'dm_cleanup_stuck_health_check' );
        }
    }

    /**
     * Initialize cron for health checks
     */
    private function initialize_cron() {
        // Register activation/deactivation hooks
        register_activation_hook( WP_DOMAIN_MAPPING_BASENAME, array( $this, 'schedule_health_check' ) );
        register_deactivation_hook( WP_DOMAIN_MAPPING_BASENAME, array( $this, 'unschedule_health_check' ) );
    }

    // ========================================
    // Site ID Display Functions
    // ========================================

    /**
     * Add site ID to WordPress toolbar
     *
     * @param WP_Admin_Bar $admin_bar WordPress toolbar object
     */
    public function add_site_id_to_toolbar( $admin_bar ) {
        // HOST-SURFACES-STD-2026-24: opt-in only, strictly disabled by default and admin-only.
        if ( function_exists( 'is_admin' ) && ! is_admin() ) {
            return;
        }
        if ( 1 !== (int) get_site_option( 'dm_show_toolbar_site_id', 0 ) ) {
            return;
        }
        if ( ! current_user_can( 'manage_options' ) && ! is_super_admin() ) {
            return;
        }

        $blog_id = get_current_blog_id();

        $admin_bar->add_menu( array(
            'id'    => 'wp-site-ID',
            'title' => sprintf( __( '站点 ID: %d', 'wp-domain-mapping' ), $blog_id ),
            'href'  => is_super_admin() ? esc_url( network_admin_url( 'site-info.php?id=' . $blog_id ) ) : '#',
            'meta'  => array(
                'title' => is_super_admin() ? __( '编辑此站点', 'wp-domain-mapping' ) : __( '当前站点 ID', 'wp-domain-mapping' ),
                'class' => 'dm-site-id-menu',
            ),
        ) );
    }

    /**
     * Add site ID column to sites list
     *
     * @param array $columns Current columns
     * @return array Modified columns
     */
    public function add_site_id_column( $columns ) {
        // Add site ID column after first column
        $columns = array_slice( $columns, 0, 1, true ) +
                  array( 'dm_site_id' => __( '站点 ID', 'wp-domain-mapping' ) ) +
                  array_slice( $columns, 1, count( $columns ) - 1, true );

        return $columns;
    }

    /**
     * Display site ID column content
     *
     * @param string $column Column name
     * @param int $blog_id Site ID
     */
    public function display_site_id_column( $column, $blog_id ) {
        if ( 'dm_site_id' == $column ) {
            echo '<span class="dm-site-id-badge">' . esc_html( $blog_id ) . '</span>';
        }
    }

    /**
     * Add SSL and Reachable columns
     */
    public function add_ssl_reachable_columns( $columns ) {
        $new_columns = array();
        $ssl_reachable_added = false;

        foreach ( $columns as $key => $value ) {
            // First add the current column
            $new_columns[$key] = $value;

            // Insert SSL and Reachable columns after the Site ID column
            if ( $key === 'dm_site_id' && ! $ssl_reachable_added ) {
                $new_columns['ssl_status'] = __( 'SSL', 'wp-domain-mapping' );
                $new_columns['reachable_status'] = __( '可达性', 'wp-domain-mapping' );
                $ssl_reachable_added = true;
            }
        }

        // If Site ID column wasn't found but columns need to be added
        if ( ! $ssl_reachable_added ) {
            // Insert after checkbox (cb) column, before everything else
            $final_columns = array();
            foreach ( $new_columns as $key => $value ) {
                $final_columns[$key] = $value;
                if ( $key === 'cb' && ! $ssl_reachable_added ) {
                    $final_columns['ssl_status'] = __( 'SSL', 'wp-domain-mapping' );
                    $final_columns['reachable_status'] = __( '可达性', 'wp-domain-mapping' );
                    $ssl_reachable_added = true;
                }
            }
            return $final_columns;
        }

        return $new_columns;
    }

    /**
     * Display SSL and Reachable column content
     */
    public function display_ssl_reachable_column( $column, $blog_id ) {
        global $wpdb, $wp_list_table;
        static $primary_map = null;

        if ( 'ssl_status' === $column ) {
            $site_url = get_blog_option( $blog_id, 'siteurl', '' );
            if ( 0 === strpos( (string) $site_url, 'https://' ) ) {
                echo '<span class="dashicons dashicons-lock dm-icon-ok" title="' . esc_attr__( 'SSL 已启用', 'wp-domain-mapping' ) . '"></span>';
            } else {
                echo '<span class="dashicons dashicons-unlock dm-icon-muted" title="' . esc_attr__( '未启用 SSL', 'wp-domain-mapping' ) . '"></span>';
            }
            return;
        }

        if ( 'reachable_status' !== $column ) {
            return;
        }
        if ( is_main_site( $blog_id ) ) {
            echo '<span class="dashicons dashicons-yes-alt dm-icon-ok" title="' . esc_attr__( '主站可访问', 'wp-domain-mapping' ) . '"></span>';
            return;
        }

        if ( null === $primary_map ) {
            $primary_map = array();
            if ( dm_table_exists( 'domains' ) && is_object( $wp_list_table ) && ! empty( $wp_list_table->items ) && is_array( $wp_list_table->items ) ) {
                $ids = array();
                foreach ( $wp_list_table->items as $item ) {
                    $id = is_array( $item ) ? (int) ( $item['blog_id'] ?? 0 ) : (int) ( $item->blog_id ?? 0 );
                    if ( $id > 0 ) {
                        $ids[] = $id;
                    }
                }
                $ids = array_values( array_unique( $ids ) );
                if ( ! empty( $ids ) ) {
                    $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
                    $rows         = $wpdb->get_results(
                        $wpdb->prepare(
                            "SELECT blog_id, domain FROM {$this->tables['domains']} WHERE blog_id IN ({$placeholders}) AND active = 1",
                            ...$ids
                        )
                    );
                    foreach ( (array) $rows as $row ) {
                        $primary_map[ (int) $row->blog_id ] = (string) $row->domain;
                    }
                }
            }
        }

        $blog_id = (int) $blog_id;
        $domain  = isset( $primary_map[ $blog_id ] ) ? $primary_map[ $blog_id ] : '';
        if ( '' === $domain && dm_table_exists( 'domains' ) && ! array_key_exists( $blog_id, $primary_map ) ) {
            $rows = dm_get_domains_by_blog_id_cached( $blog_id );
            foreach ( (array) $rows as $r ) {
                if ( ! empty( $r->active ) ) {
                    $domain = (string) $r->domain;
                    break;
                }
            }
            $primary_map[ $blog_id ] = $domain;
        }
        if ( '' === $domain ) {
            $blog_details = get_blog_details( $blog_id );
            if ( $blog_details && ! empty( $blog_details->domain ) ) {
                $domain = (string) $blog_details->domain;
            }
        }

        if ( '' !== $domain ) {
            $health_result = dm_get_health_result( $domain );
            if ( is_array( $health_result ) && isset( $health_result['accessible'] ) ) {
                echo $health_result['accessible']
                    ? '<span class="dashicons dashicons-yes-alt dm-icon-ok" title="' . esc_attr__( '站点可访问', 'wp-domain-mapping' ) . '"></span>'
                    : '<span class="dashicons dashicons-warning dm-icon-bad" title="' . esc_attr__( '站点不可访问', 'wp-domain-mapping' ) . '"></span>';
                return;
            }
        }
        echo '<span class="dashicons dashicons-minus dm-icon-muted" title="' . esc_attr__( '未检测', 'wp-domain-mapping' ) . '"></span>';
    }

    /** Add minimal structural column width rules on native sites.php (zero hex/font-weight overrides). */
    public function site_id_column_style() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( is_object( $screen ) && 'sites-network' === $screen->id ) {
            if ( class_exists( 'Wenpai_Admin_Loader', false ) ) {
                Wenpai_Admin_Loader::enqueue( array( 'full' => false ) );
            }
            echo '<style type="text/css">th#dm_site_id{width:4.5em}th#ssl_status{width:3.5em}th#reachable_status{width:5em}.dm-site-id-badge{display:inline-block;padding:0 5px;border-radius:3px;font-size:12px;border:1px solid currentColor;opacity:.85}.dm-icon-ok{color:var(--wenpai-ok)}.dm-icon-bad{color:var(--wenpai-bad)}.dm-icon-muted{color:var(--wenpai-ink-3)}</style>';
        }
    }

}
