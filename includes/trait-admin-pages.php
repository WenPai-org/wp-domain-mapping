<?php
/**
 * Admin page rendering and sunrise/network warnings for WP_Domain_Mapping_Admin.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page renderers and configuration warnings extracted from WP_Domain_Mapping_Admin.
 */
trait WP_Domain_Mapping_Admin_Pages_Trait {

    /**
     * Check if sunrise.php is properly configured
     *
     * @param bool $die Whether to die with an error message
     * @return bool True if there's a problem, false if everything is okay
     */
    public function sunrise_warning( $die = true ) {
        if ( ! file_exists( WP_CONTENT_DIR . '/sunrise.php' ) ) {
            if ( ! $die ) return true;
            if ( dm_is_site_admin() ) {
                wp_die(
                    sprintf(
                        /* translators: %1$s: Content directory, %2$s: WordPress install path */
                        esc_html__( 'Please copy sunrise.php to %1$s/sunrise.php and ensure the SUNRISE definition is in %2$swp-config.php', 'wp-domain-mapping' ),
                        esc_html( WP_CONTENT_DIR ),
                        esc_html( ABSPATH )
                    )
                );
            } else {
                wp_die( esc_html__( "This plugin has not been configured correctly yet.", 'wp-domain-mapping' ) );
            }
        } elseif ( ! defined( 'SUNRISE' ) ) {
            if ( ! $die ) return true;
            if ( dm_is_site_admin() ) {
                wp_die(
                    sprintf(
                        /* translators: %s: WordPress install path */
                        esc_html__( 'Please uncomment the line <em>define( \'SUNRISE\', \'on\' );</em> or add it to your %swp-config.php', 'wp-domain-mapping' ),
                        esc_html( ABSPATH )
                    )
                );
            } else {
                wp_die( esc_html__( "This plugin has not been configured correctly yet.", 'wp-domain-mapping' ) );
            }
        } elseif ( ! defined( 'SUNRISE_LOADED' ) ) {
            if ( ! $die ) return true;
            if ( dm_is_site_admin() ) {
                wp_die(
                    sprintf(
                        /* translators: %s: WordPress install path */
                        esc_html__( 'Please edit your %swp-config.php and move the line <em>define( \'SUNRISE\', \'on\' );</em> above the last require_once() in that file or make sure you updated sunrise.php.', 'wp-domain-mapping' ),
                        esc_html( ABSPATH )
                    )
                );
            } else {
                wp_die( esc_html__( "This plugin has not been configured correctly yet.", 'wp-domain-mapping' ) );
            }
        }
        return false;
    }

    /**
     * Display warning message for network configuration
     */
    public function domain_mapping_warning() {
        echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Domain Mapping Disabled.', 'wp-domain-mapping' ) . '</strong> ' .
             sprintf(
                /* translators: %s: URL to WordPress network creation documentation */
                wp_kses(
                    __( 'You must <a href="%1$s">create a network</a> for it to work.', 'wp-domain-mapping' ),
                    array( 'a' => array( 'href' => array() ) )
                ),
                'http://codex.wordpress.org/Create_A_Network'
             ) . '</p></div>';
    }


    /**
     * Render domains admin page
     */
    public function render_domains_admin() {
        if ( ! dm_is_site_admin() ) {
            return false;
        }

        $this->sunrise_warning();

        // Include the admin page template
        dm_render_domains_page();
    }

    /**
     * Render admin configuration page
     */
    public function render_admin_page() {
        if ( ! dm_is_site_admin() ) {
            return false;
        }

        $this->sunrise_warning();

        global $current_site;
        if ( isset($current_site->path) && $current_site->path != "/" ) {
            wp_die( sprintf(
                esc_html__( "<strong>Warning!</strong> This plugin will only work if WordPress is installed in the root directory of your webserver. It is currently installed in '%s'.", "wp-domain-mapping" ),
                esc_html( $current_site->path )
            ));
        }

        // Initialize options if needed
        if ( get_site_option( 'dm_remote_login', 'NA' ) == 'NA' ) {
            add_site_option( 'dm_remote_login', 0 );
        }

        if ( get_site_option( 'dm_redirect_admin', 'NA' ) == 'NA' ) {
            add_site_option( 'dm_redirect_admin', 1 );
        }

        if ( get_site_option( 'dm_user_settings', 'NA' ) == 'NA' ) {
            add_site_option( 'dm_user_settings', 1 );
        }

        // Handle form submission
        if ( ! empty( $_POST['action'] ) && $_POST['action'] == 'update' ) {
            check_admin_referer( 'domain_mapping' );

            // Validate and save IP addresses
            $ipok = true;
            $ipaddresses = explode( ',', sanitize_text_field( $_POST['ipaddress'] ) );

            foreach ( $ipaddresses as $address ) {
                if ( ( $ip = trim( $address ) ) && ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
                    $ipok = false;
                    break;
                }
            }

            if ( $ipok ) {
                update_site_option( 'dm_ipaddress', sanitize_text_field( $_POST['ipaddress'] ) );
            }

            // Save remote login option
            if ( intval( $_POST['always_redirect_admin'] ) == 0 ) {
                $_POST['dm_remote_login'] = 0;
            }

            update_site_option( 'dm_remote_login', intval( $_POST['dm_remote_login'] ) );

            // Validate and save CNAME
            if ( ! preg_match( '/(--|\.\.)/', $_POST['cname'] ) && preg_match( '|^([a-zA-Z0-9-\.])+$|', $_POST['cname'] ) ) {
                update_site_option( 'dm_cname', sanitize_text_field( $_POST['cname'] ) );
            } else {
                update_site_option( 'dm_cname', '' );
            }

            // Save other options
            update_site_option( 'dm_301_redirect', isset( $_POST['permanent_redirect'] ) ? intval( $_POST['permanent_redirect'] ) : 0 );
            update_site_option( 'dm_redirect_admin', isset( $_POST['always_redirect_admin'] ) ? intval( $_POST['always_redirect_admin'] ) : 0 );
            update_site_option( 'dm_user_settings', isset( $_POST['dm_user_settings'] ) ? intval( $_POST['dm_user_settings'] ) : 0 );
            update_site_option( 'dm_no_primary_domain', isset( $_POST['dm_no_primary_domain'] ) ? intval( $_POST['dm_no_primary_domain'] ) : 0 );

            // Add settings saved notice
            add_settings_error(
                'dm_settings',
                'settings_updated',
                __( 'Settings saved.', 'wp-domain-mapping' ),
                'updated'
            );
        }

        // Include the admin page template
        dm_render_admin_page();
    }

    /**
     * Render user management page
     */
    public function render_manage_page() {
        global $wpdb, $parent_file;

        if ( isset( $_GET['updated'] ) ) {
            do_action( 'dm_echo_updated_msg' );
        }

        $this->sunrise_warning();

        if ( ! get_site_option( 'dm_ipaddress' ) && ! get_site_option( 'dm_cname' ) ) {
            if ( dm_is_site_admin() ) {
                echo wp_kses(
                    __( "Please set the IP address or CNAME of your server in the <a href='wp-admin/network/settings.php?page=domain-mapping'>site admin page</a>.", 'wp-domain-mapping' ),
                    array( 'a' => array( 'href' => array() ) )
                );
            } else {
                esc_html_e( "This plugin has not been configured correctly yet.", 'wp-domain-mapping' );
            }
            return false;
        }

        $protocol = is_ssl() ? 'https://' : 'http://';
        $domains = dm_get_domains_by_blog_id( $wpdb->blogid );

        // Include the user page template
        dm_render_user_page( $protocol, $domains );
    }
}
