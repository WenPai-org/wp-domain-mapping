<?php
/**
 * Remote login and logout helpers for WP_Domain_Mapping_Core.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Remote login / logout flow methods extracted from WP_Domain_Mapping_Core.
 */
trait WP_Domain_Mapping_Core_Remote_Login_Trait {

	/**
	 * Redirect login to original domain.
	 *
	 * @return void
	 */
	public function redirect_login_to_orig() {
		if ( ! get_site_option( 'dm_remote_login' ) ||
			( isset( $_GET['action'] ) && 'logout' == $_GET['action'] ) ||
			isset( $_GET['loggedout'] ) ) {
			return;
		}

		$url = $this->get_original_url( 'siteurl' );

		if ( $url != site_url() ) {
			$url .= '/wp-login.php';
			echo "<script type='text/javascript'>\nwindow.location = '" . esc_url( $url ) . "'</script>";
		}
	}

	/**
	 * Handle logout across domains.
	 *
	 * @return void
	 */
	public function remote_logout_loader() {
		global $current_site, $current_blog, $wpdb;

		if ( ! dm_table_exists( 'logins' ) ) {
			return;
		}

		$protocol = is_ssl() ? 'https://' : 'http://';
		$hash     = $this->get_hash();
		$key      = wp_generate_password( 32, true, true );

		$wpdb->insert(
			$this->tables['logins'],
			array(
				'id'      => $key,
				'user_id' => 0,
				'blog_id' => $current_blog->blog_id,
				't'       => current_time( 'mysql' ),
			),
			array( '%s', '%d', '%d', '%s' )
		);

		if ( get_site_option( 'dm_redirect_admin' ) ) {
			wp_redirect(
				$protocol . $current_site->domain . $current_site->path .
				"?dm={$hash}&action=logout&blogid={$current_blog->blog_id}&k={$key}&t=" . mt_rand()
			);
			exit;
		}
	}

	/**
	 * Handle remote login JS.
	 *
	 * @return void
	 */
	public function remote_login_js() {
		global $current_blog, $current_user, $wpdb;

		if ( 0 == get_site_option( 'dm_remote_login' ) || ! dm_table_exists( 'logins' ) ) {
			return;
		}

		$hash     = $this->get_hash();
		$protocol = is_ssl() ? 'https://' : 'http://';

		if ( $_GET['dm'] == $hash ) {
			if ( 'load' == $_GET['action'] ) {
				if ( ! is_user_logged_in() ) {
					exit;
				}

				$key = md5( time() . mt_rand() );

				$wpdb->insert(
					$this->tables['logins'],
					array(
						'id'      => $key,
						'user_id' => $current_user->ID,
						'blog_id' => $_GET['blogid'],
						't'       => current_time( 'mysql' ),
					),
					array( '%s', '%d', '%d', '%s' )
				);

				$url = add_query_arg(
					array(
						'action' => 'login',
						'dm'     => $hash,
						'k'      => $key,
						't'      => mt_rand(),
					),
					$_GET['back']
				);

				echo "window.location = '" . esc_url( $url ) . "'";
				exit;

			} elseif ( 'login' == $_GET['action'] ) {
				$details = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM {$this->tables['logins']} WHERE id = %s AND blog_id = %d",
						$_GET['k'],
						$wpdb->blogid
					)
				);

				if ( $details ) {
					if ( strtotime( $details->t ) < ( time() - 300 ) ) {
						wp_die( __( 'Login key expired', 'wp-domain-mapping' ) );
					}

					if ( $details->blog_id == $wpdb->blogid ) {
						$wpdb->delete(
							$this->tables['logins'],
							array( 'id' => $_GET['k'] ),
							array( '%s' )
						);

						$wpdb->query(
							$wpdb->prepare(
								"DELETE FROM {$this->tables['logins']} WHERE t < %s",
								date( 'Y-m-d H:i:s', time() - 120 )
							)
						);

						wp_set_auth_cookie( $details->user_id );

						wp_redirect(
							remove_query_arg(
								array( 'dm', 'action', 'k', 't' ),
								$protocol . $current_blog->domain . $_SERVER['REQUEST_URI']
							)
						);
						exit;

					} else {
						wp_die( esc_html__( 'Incorrect or out of date login key', 'wp-domain-mapping' ) );
					}
				} else {
					wp_die( esc_html__( 'Unknown login key', 'wp-domain-mapping' ) );
				}
			} elseif ( 'logout' == $_GET['action'] ) {
				$details = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM {$this->tables['logins']} WHERE id = %s AND blog_id = %d",
						$_GET['k'],
						$_GET['blogid']
					)
				);

				if ( $details ) {
					if ( strtotime( $details->t ) < ( time() - 300 ) ) {
						wp_die( __( 'Logout key expired', 'wp-domain-mapping' ) );
					}

					$wpdb->delete(
						$this->tables['logins'],
						array( 'id' => $_GET['k'] ),
						array( '%s' )
					);

					$blog = get_blog_details( $_GET['blogid'] );
					wp_clear_auth_cookie();
					wp_redirect( trailingslashit( $blog->siteurl ) . 'wp-login.php?loggedout=true' );
					exit;
				} else {
					wp_die( esc_html__( 'Unknown logout key', 'wp-domain-mapping' ) );
				}
			}
		}
	}

	/**
	 * Add JS loader for remote login.
	 *
	 * @return void
	 */
	public function remote_login_js_loader() {
		global $current_site, $current_blog;

		if ( 0 == get_site_option( 'dm_remote_login' ) || is_user_logged_in() ) {
			return;
		}

		$protocol = is_ssl() ? 'https://' : 'http://';
		$hash     = $this->get_hash();

		echo "<script src='" . esc_url(
			$protocol . $current_site->domain . $current_site->path .
			"?dm={$hash}&action=load&blogid={$current_blog->blog_id}&siteid={$current_blog->site_id}&t=" .
			mt_rand() . '&back=' . urlencode( $protocol . $current_blog->domain . $_SERVER['REQUEST_URI'] )
		) . "' type='text/javascript'></script>";
	}
}
