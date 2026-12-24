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

        // Add debug hooks
        add_action( 'admin_notices', array( $this, 'show_cron_debug_info' ) );

        // Add manual trigger cron hook (only for debugging)
        if ( isset( $_GET['dm_test_cron'] ) && current_user_can( 'manage_network' ) ) {
            add_action( 'admin_init', array( $this, 'test_cron_execution' ) );
        }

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
        // Only show to admins or network admins
        if ( ! current_user_can( 'manage_options' ) && ! is_super_admin() ) {
            return;
        }

        $blog_id = get_current_blog_id();

        $admin_bar->add_menu( array(
            'id'    => 'wp-site-ID',
            'title' => sprintf( __( 'Site ID: %d', 'wp-domain-mapping' ), $blog_id ),
            'href'  => is_super_admin() ? esc_url( network_admin_url( 'site-info.php?id=' . $blog_id ) ) : '#',
            'meta'  => array(
                'title' => is_super_admin() ? __( 'Edit this site', 'wp-domain-mapping' ) : __( 'Current site ID', 'wp-domain-mapping' ),
                'class' => 'dm-site-id-menu'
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
                  array( 'dm_site_id' => __( 'Site ID', 'wp-domain-mapping' ) ) +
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
                $new_columns['reachable_status'] = __( 'Reachable', 'wp-domain-mapping' );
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
                    $final_columns['reachable_status'] = __( 'Reachable', 'wp-domain-mapping' );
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
        global $wpdb;

        if ( $column == 'ssl_status' ) {
            // Check if site uses HTTPS
            $site_url = get_blog_option( $blog_id, 'siteurl', '' );
            if ( strpos( $site_url, 'https://' ) === 0 ) {
                echo '<span class="dashicons dashicons-lock" style="color: #46b450;" title="' . esc_attr__( 'SSL Enabled', 'wp-domain-mapping' ) . '"></span>';
            } else {
                echo '<span class="dashicons dashicons-unlock" style="color: #999;" title="' . esc_attr__( 'No SSL', 'wp-domain-mapping' ) . '"></span>';
            }
        }

        if ( $column == 'reachable_status' ) {
            // Check if this is the main site
            if ( is_main_site( $blog_id ) ) {
                // Main site is always reachable if we can access the admin
                echo '<span class="dashicons dashicons-yes-alt" style="color: #46b450;" title="' . esc_attr__( 'Main site is accessible', 'wp-domain-mapping' ) . '"></span>';
                return;
            }

            // Get primary domain for this blog
            $domain = $wpdb->get_var( $wpdb->prepare(
                "SELECT domain FROM {$this->tables['domains']} WHERE blog_id = %d AND active = 1 LIMIT 1",
                $blog_id
            ));

            if ( ! $domain ) {
                // No mapped domain, check original domain
                $blog_details = get_blog_details( $blog_id );
                if ( $blog_details ) {
                    $domain = $blog_details->domain;
                }
            }

            if ( $domain ) {
                $health_result = dm_get_health_result( $domain );

                if ( $health_result && isset( $health_result['accessible'] ) ) {
                    if ( $health_result['accessible'] ) {
                        echo '<span class="dashicons dashicons-yes-alt" style="color: #46b450;" title="' . esc_attr__( 'Site is accessible', 'wp-domain-mapping' ) . '"></span>';
                    } else {
                        echo '<span class="dashicons dashicons-warning" style="color: #dc3232;" title="' . esc_attr__( 'Site is not accessible', 'wp-domain-mapping' ) . '"></span>';
                    }
                } else {
                    echo '<span class="dashicons dashicons-minus" style="color: #999;" title="' . esc_attr__( 'Not checked', 'wp-domain-mapping' ) . '"></span>';
                }
            } else {
                echo '<span class="dashicons dashicons-minus" style="color: #999;" title="' . esc_attr__( 'No domain', 'wp-domain-mapping' ) . '"></span>';
            }
        }
    }

    /**
     * Add custom styles for site ID column
     */
    public function site_id_column_style() {
        if ( 'sites-network' == get_current_screen()->id ) {
            ?>
            <style type="text/css">
                th#dm_site_id { width: 3.5em; }
                th#ssl_status { width: 3em; }
                th#reachable_status { width: 5em; }
                .dm-site-id-badge {
                    display: inline-block;
                    background: #2271b1;
                    color: #fff;
                    font-weight: 500;
                    padding: 0 5px;
                    border-radius: 3px;
                    font-size: 12px;
                }
            </style>
            <?php
        }
    }

}
