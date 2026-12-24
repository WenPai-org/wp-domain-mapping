<?php
/**
 * Admin AJAX and subsite domain action handlers for WP_Domain_Mapping_Admin.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Domain mutation handlers extracted from WP_Domain_Mapping_Admin.
 */
trait WP_Domain_Mapping_Admin_Actions_Trait {

    /**
     * AJAX handler for domain actions - IMPROVED SECURITY
     */
    public function ajax_handle_actions() {
        // Verify nonce first
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'domain_mapping' ) ) {
            wp_send_json_error( __( 'Security check failed.', 'wp-domain-mapping' ) );
        }

        // Check permissions
        if ( ! current_user_can( 'manage_network' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'wp-domain-mapping' ) );
        }

        global $wpdb;

        // Sanitize and validate inputs
        $action = isset( $_POST['action_type'] ) ? sanitize_key( $_POST['action_type'] ) : '';
        $domain = isset( $_POST['domain'] ) ? dm_clean_domain( sanitize_text_field( $_POST['domain'] ) ) : '';
        $blog_id = isset( $_POST['blog_id'] ) ? absint( $_POST['blog_id'] ) : 0;
        $active = isset( $_POST['active'] ) ? absint( $_POST['active'] ) : 0;
        $orig_domain = isset( $_POST['orig_domain'] ) ? dm_clean_domain( sanitize_text_field( $_POST['orig_domain'] ) ) : '';
        $current_user_id = get_current_user_id();

        // Validate action type
        $allowed_actions = array( 'save', 'delete' );
        if ( ! in_array( $action, $allowed_actions ) ) {
            wp_send_json_error( __( 'Invalid action.', 'wp-domain-mapping' ) );
        }

        switch ( $action ) {
            case 'save':
                // Enhanced validation for save action
                if ( $blog_id <= 0 || $blog_id === 1 ) {
                    wp_send_json_error( __( 'Invalid site ID.', 'wp-domain-mapping' ) );
                }

                // Validate domain format
                if ( empty( $domain ) || ! dm_validate_domain( $domain ) ) {
                    wp_send_json_error( __( 'Invalid domain format.', 'wp-domain-mapping' ) );
                }

                // Check if blog exists
                if ( ! get_blog_details( $blog_id ) ) {
                    wp_send_json_error( __( 'Site does not exist.', 'wp-domain-mapping' ) );
                }

                // For editing, check if domain changed
                $domain_changed = ! empty( $orig_domain ) && $orig_domain !== $domain;

                if ( $domain_changed || empty( $orig_domain ) ) {
                    // Check if domain exists for another blog
                    $exists = dm_domain_exists_for_another_blog( $domain, $blog_id );

                    if ( $exists ) {
                        wp_send_json_error( sprintf(
                            __( 'Domain %s is already mapped to site ID %d.', 'wp-domain-mapping' ),
                            esc_html( $domain ),
                            intval( $exists->blog_id )
                        ));
                    }
                }

                $wpdb->query( 'START TRANSACTION' );

                try {
                    if ( empty( $orig_domain ) ) {
                        // Insert new domain
                        $success = $wpdb->insert(
                            $this->tables['domains'],
                            array(
                                'blog_id' => $blog_id,
                                'domain' => $domain,
                                'active' => $active
                            ),
                            array( '%d', '%s', '%d' )
                        );

                        if ( $success ) {
                            // If setting as primary, reset other domains safely via prepared SQL
                            if ( $active ) {
                                $wpdb->query(
                                    $wpdb->prepare(
                                        "UPDATE {$this->tables['domains']} SET active = 0 WHERE blog_id = %d AND domain != %s",
                                        $blog_id,
                                        $domain
                                    )
                                );
                            }

                            // Log the action and invalidate targeted domain cache
                            dm_log_action( 'add', $domain, $blog_id, $current_user_id );
                            dm_clear_domain_cache( $blog_id, array( $domain ) );

                            $wpdb->query( 'COMMIT' );
                            wp_send_json_success( __( 'Domain added successfully.', 'wp-domain-mapping' ) );
                        } else {
                            $wpdb->query( 'ROLLBACK' );
                            wp_send_json_error( __( 'Failed to add domain.', 'wp-domain-mapping' ) );
                        }
                    } else {
                        // Validate original domain exists
                        $orig_exists = dm_get_domain_by_name( $orig_domain );
                        if ( ! $orig_exists || $orig_exists->blog_id != $blog_id ) {
                            $wpdb->query( 'ROLLBACK' );
                            wp_send_json_error( __( 'Original domain not found or access denied.', 'wp-domain-mapping' ) );
                        }

                        // Update existing domain
                        $update_data = array(
                            'blog_id' => $blog_id,
                            'active' => $active
                        );
                        $update_format = array( '%d', '%d' );

                        // If domain changed, update it
                        if ( $domain_changed ) {
                            $update_data['domain'] = $domain;
                            $update_format[] = '%s';
                        }

                        // If setting as primary, reset other domains first
                        if ( $active ) {
                            $wpdb->update(
                                $this->tables['domains'],
                                array( 'active' => 0 ),
                                array( 'blog_id' => $blog_id ),
                                array( '%d' ),
                                array( '%d' )
                            );
                        }

                        $success = $wpdb->update(
                            $this->tables['domains'],
                            $update_data,
                            array( 'domain' => $orig_domain ),
                            $update_format,
                            array( '%s' )
                        );

                        if ( $success !== false ) {
                            // Log the action and invalidate targeted domain cache
                            dm_log_action( 'edit', $domain, $blog_id, $current_user_id );
                            dm_clear_domain_cache( $blog_id, array( $orig_domain, $domain ) );

                            $wpdb->query( 'COMMIT' );
                            wp_send_json_success( __( 'Domain updated successfully.', 'wp-domain-mapping' ) );
                        } else {
                            $wpdb->query( 'ROLLBACK' );
                            wp_send_json_error( __( 'No changes were made or update failed.', 'wp-domain-mapping' ) );
                        }
                    }
                } catch ( Exception $e ) {
                    $wpdb->query( 'ROLLBACK' );
                    error_log( 'Domain mapping error: ' . $e->getMessage() );
                    wp_send_json_error( __( 'An error occurred while saving domain.', 'wp-domain-mapping' ) );
                }
                break;

            case 'delete':
                $domains = isset( $_POST['domains'] ) ? array_map( 'sanitize_text_field', (array) $_POST['domains'] ) : array( $domain );

                // Validate domains array
                $domains = array_filter( $domains, function( $d ) {
                    return ! empty( $d ) && dm_validate_domain( $d );
                });

                if ( empty( $domains ) ) {
                    wp_send_json_error( __( 'No valid domains provided for deletion.', 'wp-domain-mapping' ) );
                }

                $wpdb->query( 'START TRANSACTION' );
                $deleted = 0;

                try {
                    foreach ( $domains as $del_domain ) {
                        // Get domain info before deletion for logging and validation
                        $domain_info = dm_get_domain_by_name( $del_domain );

                        if ( ! $domain_info ) {
                            continue; // Skip non-existent domains
                        }

                        // Check if user has permission to delete this domain
                        if ( ! current_user_can( 'manage_network' ) ) {
                            continue; // Skip if no permission
                        }

                        // Delete the domain
                        $result = $wpdb->delete(
                            $this->tables['domains'],
                            array( 'domain' => $del_domain ),
                            array( '%s' )
                        );

                        if ( $result ) {
                            $deleted++;
                            // Log the action and invalidate targeted domain cache
                            dm_log_action( 'delete', $del_domain, $domain_info->blog_id, $current_user_id );
                            dm_clear_domain_cache( (int) $domain_info->blog_id, array( $del_domain ) );
                        }
                    }

                    if ( $deleted > 0 ) {
                        $wpdb->query( 'COMMIT' );
                        $message = sprintf(
                            _n(
                                'Domain deleted successfully.',
                                '%d domains deleted successfully.',
                                $deleted,
                                'wp-domain-mapping'
                            ),
                            $deleted
                        );
                        wp_send_json_success( $message );
                    } else {
                        $wpdb->query( 'ROLLBACK' );
                        wp_send_json_error( __( 'No domains were deleted.', 'wp-domain-mapping' ) );
                    }
                } catch ( Exception $e ) {
                    $wpdb->query( 'ROLLBACK' );
                    error_log( 'Domain mapping deletion error: ' . $e->getMessage() );
                    wp_send_json_error( __( 'An error occurred while deleting domains.', 'wp-domain-mapping' ) );
                }
                break;

            default:
                wp_send_json_error( __( 'Invalid action.', 'wp-domain-mapping' ) );
        }
    }

    /**
     * Checks whether the current user is allowed to manage domains on this subsite.
     *
     * @return bool
     */
    public function can_manage_user_domains() {
        return current_user_can( 'manage_options' ) && (bool) get_site_option( 'dm_user_settings' );
    }

    /**
     * Handle user domain mapping actions on subsite Tools -> Domain Mapping.
     *
     * Enforces manage_options capability + dm_user_settings toggle, verifies
     * nonces prior to input processing, and validates domains via
     * WP_Domain_Mapping_Checker::validate_bindable_host().
     */
    public function handle_user_domain_actions() {
        global $wpdb, $parent_file;

        $has_post_action = ! empty( $_POST['action'] );
        $has_get_action  = isset( $_GET['action'] );

        if ( ! $this->can_manage_user_domains() ) {
            if ( $has_post_action || $has_get_action ) {
                wp_die(
                    esc_html__( 'You do not have sufficient permissions to manage domains on this site.', 'wp-domain-mapping' ),
                    '',
                    array( 'response' => 403 )
                );
            }
            return;
        }

        if ( ! $has_post_action && ! $has_get_action ) {
            return;
        }

        $url = add_query_arg( array( 'page' => 'domainmapping' ), admin_url( $parent_file ) );

        // Handle POST actions (add domain).
        if ( $has_post_action ) {
            check_admin_referer( 'domain_mapping' );

            $action     = sanitize_key( wp_unslash( $_POST['action'] ) );
            $raw_domain = isset( $_POST['domain'] ) ? sanitize_text_field( wp_unslash( $_POST['domain'] ) ) : '';
            $validation = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_domain );

            if ( ! $validation['valid'] ) {
                wp_die( esc_html( implode( ' ', $validation['errors'] ) ) );
            }

            $domain = $validation['domain'];
            do_action( 'dm_handle_actions_init', $domain );

            if ( 'add' === $action ) {
                do_action( 'dm_handle_actions_add', $domain );

                $domain_exists = dm_get_domain_by_name( $domain );
                $blog_exists   = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT blog_id FROM {$wpdb->blogs} WHERE domain = %s",
                        $domain
                    )
                );

                if ( $domain_exists || $blog_exists ) {
                    if ( $domain_exists && (int) $domain_exists->blog_id === (int) $wpdb->blogid ) {
                        wp_redirect( add_query_arg( array( 'updated' => 'exists' ), $url ) );
                        exit;
                    }
                    wp_die(
                        sprintf(
                            esc_html__( "Domain '%s' is already mapped to another site.", 'wp-domain-mapping' ),
                            esc_html( $domain )
                        )
                    );
                }

                if ( ! empty( $_POST['primary'] ) ) {
                    $wpdb->update(
                        $this->tables['domains'],
                        array( 'active' => 0 ),
                        array( 'blog_id' => (int) $wpdb->blogid ),
                        array( '%d' ),
                        array( '%d' )
                    );
                }

                $wpdb->insert(
                    $this->tables['domains'],
                    array(
                        'blog_id' => (int) $wpdb->blogid,
                        'domain'  => $domain,
                        'active'  => ! empty( $_POST['primary'] ) ? 1 : 0,
                    ),
                    array( '%d', '%s', '%d' )
                );

                dm_log_action( 'add', $domain, (int) $wpdb->blogid );
                dm_clear_domain_cache( (int) $wpdb->blogid, array( $domain ) );

                wp_redirect( add_query_arg( array( 'updated' => 'add' ), $url ) );
                exit;
            }
            return;
        }

        // Handle GET actions (set primary / delete).
        $action     = sanitize_key( wp_unslash( $_GET['action'] ) );
        $raw_domain = isset( $_GET['domain'] ) ? sanitize_text_field( wp_unslash( $_GET['domain'] ) ) : '';

        if ( 'primary' === $action ) {
            check_admin_referer( 'domain_mapping' );

            $validation = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_domain );
            if ( ! $validation['valid'] ) {
                wp_die( esc_html( implode( ' ', $validation['errors'] ) ) );
            }
            $domain = $validation['domain'];

            do_action( 'dm_handle_actions_primary', $domain );

            $domain_info = dm_get_domain_by_name( $domain );
            if ( ! $domain_info || (int) $domain_info->blog_id !== (int) $wpdb->blogid ) {
                wp_die( esc_html__( 'Domain not found or does not belong to this site.', 'wp-domain-mapping' ) );
            }

            $wpdb->update(
                $this->tables['domains'],
                array( 'active' => 0 ),
                array( 'blog_id' => (int) $wpdb->blogid ),
                array( '%d' ),
                array( '%d' )
            );

            $core     = WP_Domain_Mapping_Core::get_instance();
            $orig_url = wp_parse_url( $core->get_original_url( 'siteurl' ) );
            $orig_host = isset( $orig_url['host'] ) ? strtolower( (string) $orig_url['host'] ) : '';

            if ( $domain !== $orig_host ) {
                $wpdb->update(
                    $this->tables['domains'],
                    array( 'active' => 1 ),
                    array(
                        'domain'  => $domain,
                        'blog_id' => (int) $wpdb->blogid,
                    ),
                    array( '%d' ),
                    array( '%s', '%d' )
                );
            }

            dm_log_action( 'edit', $domain, (int) $wpdb->blogid );
            dm_clear_domain_cache( (int) $wpdb->blogid, array( $domain ) );

            wp_redirect( add_query_arg( array( 'updated' => 'primary' ), $url ) );
            exit;
        } elseif ( 'delete' === $action ) {
            check_admin_referer( 'delete' . $raw_domain );

            $validation = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_domain );
            if ( ! $validation['valid'] ) {
                wp_die( esc_html( implode( ' ', $validation['errors'] ) ) );
            }
            $domain = $validation['domain'];

            do_action( 'dm_handle_actions_del', $domain );

            $domain_info = dm_get_domain_by_name( $domain );
            if ( ! $domain_info || (int) $domain_info->blog_id !== (int) $wpdb->blogid ) {
                wp_die( esc_html__( 'Domain not found or does not belong to this site.', 'wp-domain-mapping' ) );
            }

            if ( 1 === (int) $domain_info->active ) {
                wp_die( esc_html__( 'Cannot delete the primary domain. Please set another domain as primary first.', 'wp-domain-mapping' ) );
            }

            $wpdb->delete(
                $this->tables['domains'],
                array(
                    'domain'  => $domain,
                    'blog_id' => (int) $wpdb->blogid,
                ),
                array( '%s', '%d' )
            );

            dm_log_action( 'delete', $domain, (int) $wpdb->blogid );
            dm_clear_domain_cache( (int) $wpdb->blogid, array( $domain ) );

            wp_redirect( add_query_arg( array( 'updated' => 'del' ), $url ) );
            exit;
        }
    }
}
