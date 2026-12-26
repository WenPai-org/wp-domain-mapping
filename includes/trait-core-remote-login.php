<?php
/**
 * Remote login and logout helpers for WP_Domain_Mapping_Core.
 *
 * Legacy cross-domain <script> remote login is disabled by default and only
 * runs when explicitly enabled via site option `dm_remote_login = 1`.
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
	 * Checks whether legacy cross-domain remote login is explicitly enabled.
	 *
	 * Defaults strictly to false (disabled) when unset or non-1.
	 *
	 * @return bool
	 */
	public function is_remote_login_enabled() {
		return 1 === (int) get_site_option( 'dm_remote_login', 0 );
	}

	/**
	 * Generates a cryptographically secure 64-character hex token.
	 *
	 * @return string
	 */
	public function generate_secure_token() {
		try {
			return bin2hex( random_bytes( 32 ) );
		} catch ( Exception $e ) {
			return hash( 'sha256', wp_generate_password( 64, true, true ) . microtime( true ) );
		}
	}

	/**
	 * Evaluates whether a stored UTC MySQL timestamp has exceeded the 300s TTL.
	 *
	 * @param string   $utc_mysql_time UTC timestamp in `Y-m-d H:i:s` format.
	 * @param int|null $now            Optional current UTC Unix timestamp for tests.
	 * @return bool True if expired or unparseable.
	 */
	public function is_login_token_expired( $utc_mysql_time, $now = null ) {
		$now_ts = null !== $now ? (int) $now : time();
		$ts     = strtotime( trim( (string) $utc_mysql_time ) . ' UTC' );
		if ( false === $ts ) {
			return true;
		}
		return $ts < ( $now_ts - 300 );
	}

	/**
	 * Validates that a remote-login `back` URL belongs to the target blog's
	 * registered mapped domains, v3 admin_host, or original blog domain.
	 *
	 * Prevents open redirects and cross-origin token exfiltration.
	 *
	 * @param string $raw_back Raw `back` URL parameter.
	 * @param int    $blog_id  Target blog ID.
	 * @return string|null Validated URL or null when rejected.
	 */
	public function validate_remote_login_back_url( $raw_back, $blog_id ) {
		global $wpdb;

		$blog_id  = absint( $blog_id );
		$raw_back = trim( (string) $raw_back );

		if ( $blog_id <= 0 || '' === $raw_back || false !== strpos( $raw_back, "\r" ) || false !== strpos( $raw_back, "\n" ) ) {
			return null;
		}

		$parts = wp_parse_url( $raw_back );
		if ( ! is_array( $parts ) ) {
			return null;
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( rtrim( (string) $parts['host'], '.' ) ) : '';

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return null;
		}
		if ( ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) ) {
			return null;
		}

		$allowed_hosts = array();

		// 1. Original blog domain from wp_blogs / get_site.
		$site = function_exists( 'get_site' ) ? get_site( $blog_id ) : null;
		if ( is_object( $site ) && ! empty( $site->domain ) ) {
			$allowed_hosts[] = strtolower( rtrim( (string) $site->domain, '.' ) );
		} elseif ( is_object( $wpdb ) && ! empty( $wpdb->blogs ) ) {
			$orig = $wpdb->get_row(
				$wpdb->prepare( "SELECT domain FROM {$wpdb->blogs} WHERE blog_id = %d LIMIT 1", $blog_id )
			);
			if ( is_object( $orig ) && ! empty( $orig->domain ) ) {
				$allowed_hosts[] = strtolower( rtrim( (string) $orig->domain, '.' ) );
			}
		}

		// 2. Registered mapped domains for this blog_id.
		if ( function_exists( 'dm_get_domains_by_blog_id' ) ) {
			$rows = dm_get_domains_by_blog_id( $blog_id );
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					if ( is_object( $row ) && ! empty( $row->domain ) ) {
						$allowed_hosts[] = strtolower( rtrim( (string) $row->domain, '.' ) );
					}
				}
			}
		}

		// 3. Optional v3 dual-host admin_host for this blog_id.
		if ( class_exists( 'WP_Domain_Mapping_Dual_Host' ) ) {
			$hosts = WP_Domain_Mapping_Dual_Host::get_site_hosts( $blog_id );
			if ( ! empty( $hosts['admin_host'] ) ) {
				$allowed_hosts[] = strtolower( rtrim( (string) $hosts['admin_host'], '.' ) );
			}
		}

		$allowed_hosts = array_values( array_unique( array_filter( $allowed_hosts ) ) );
		if ( ! in_array( $host, $allowed_hosts, true ) ) {
			return null;
		}

		return $raw_back;
	}

	/**
	 * Redirect login to original domain.
	 *
	 * @return void
	 */
	public function redirect_login_to_orig() {
		if ( ! $this->is_remote_login_enabled() ||
			( isset( $_GET['action'] ) && 'logout' === $_GET['action'] ) ||
			isset( $_GET['loggedout'] ) ) {
			return;
		}

		$url = $this->get_original_url( 'siteurl' );

		if ( $url != site_url() ) {
			$url .= '/wp-login.php';
			$safe = function_exists( 'esc_url_raw' ) ? esc_url_raw( $url ) : esc_url( $url );
			echo '<script type="text/javascript">' . "\n" . 'window.location = ' . wp_json_encode( $safe ) . ';</script>';
		}
	}

	/**
	 * Handle logout across domains.
	 *
	 * @return void
	 */
	public function remote_logout_loader() {
		global $current_site, $current_blog, $wpdb;

		if ( ! $this->is_remote_login_enabled() || ! dm_table_exists( 'logins' ) ) {
			return;
		}

		$protocol = is_ssl() ? 'https://' : 'http://';
		$hash     = $this->get_hash();
		$key      = $this->generate_secure_token();

		$wpdb->insert(
			$this->tables['logins'],
			array(
				'id'      => $key,
				'user_id' => 0,
				'blog_id' => (int) $current_blog->blog_id,
				't'       => gmdate( 'Y-m-d H:i:s', time() ),
			),
			array( '%s', '%d', '%d', '%s' )
		);

		if ( get_site_option( 'dm_redirect_admin' ) ) {
			$logout_url = add_query_arg(
				array(
					'dm'     => $hash,
					'action' => 'logout',
					'blogid' => (int) $current_blog->blog_id,
					'k'      => $key,
					't'      => substr( $this->generate_secure_token(), 0, 8 ),
				),
				$protocol . $current_site->domain . $current_site->path
			);
			wp_redirect( $logout_url );
			exit;
		}
	}

	/**
	 * Handle remote login JS endpoint (explicit opt-in only).
	 *
	 * @return void
	 */
	public function remote_login_js() {
		global $current_blog, $current_user, $wpdb;

		if ( ! $this->is_remote_login_enabled() || ! dm_table_exists( 'logins' ) ) {
			return;
		}

		if ( ! isset( $_GET['dm'], $_GET['action'] ) ) {
			return;
		}

		$hash       = (string) $this->get_hash();
		$req_dm     = sanitize_text_field( wp_unslash( $_GET['dm'] ) );
		$req_action = sanitize_key( wp_unslash( $_GET['action'] ) );

		if ( '' === $hash || ! hash_equals( $hash, $req_dm ) ) {
			return;
		}

		$protocol = is_ssl() ? 'https://' : 'http://';

		if ( 'load' === $req_action ) {
			if ( ! is_user_logged_in() ) {
				exit;
			}

			$target_blog_id = isset( $_GET['blogid'] ) ? absint( $_GET['blogid'] ) : 0;
			$raw_back       = isset( $_GET['back'] ) ? (string) wp_unslash( $_GET['back'] ) : '';
			$safe_back      = $this->validate_remote_login_back_url( $raw_back, $target_blog_id );

			if ( null === $safe_back ) {
				if ( function_exists( 'status_header' ) ) {
					status_header( 400 );
				}
				exit;
			}

			$key = $this->generate_secure_token();

			$wpdb->insert(
				$this->tables['logins'],
				array(
					'id'      => $key,
					'user_id' => (int) $current_user->ID,
					'blog_id' => $target_blog_id,
					't'       => gmdate( 'Y-m-d H:i:s', time() ),
				),
				array( '%s', '%d', '%d', '%s' )
			);

			$url = add_query_arg(
				array(
					'action' => 'login',
					'dm'     => $hash,
					'k'      => $key,
					't'      => substr( $this->generate_secure_token(), 0, 8 ),
				),
				$safe_back
			);

			if ( ! headers_sent() ) {
				header( 'Content-Type: application/javascript; charset=utf-8' );
			}
			$safe_js_url = function_exists( 'esc_url_raw' ) ? esc_url_raw( $url ) : esc_url( $url );
			echo 'window.location = ' . wp_json_encode( $safe_js_url ) . ';';
			exit;
		} elseif ( 'login' === $req_action ) {
			$req_key = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : '';
			if ( '' === $req_key ) {
				wp_die( esc_html__( 'Unknown login key', 'wp-domain-mapping' ) );
			}

			$details = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$this->tables['logins']} WHERE id = %s AND blog_id = %d",
					$req_key,
					(int) $wpdb->blogid
				)
			);

			if ( $details && hash_equals( (string) $details->id, $req_key ) ) {
				if ( $this->is_login_token_expired( $details->t ) ) {
					$wpdb->delete( $this->tables['logins'], array( 'id' => $details->id ), array( '%s' ) );
					wp_die( esc_html__( 'Login key expired', 'wp-domain-mapping' ) );
				}

				if ( (int) $details->blog_id === (int) $wpdb->blogid ) {
					$deleted = $wpdb->delete(
						$this->tables['logins'],
						array( 'id' => $details->id ),
						array( '%s' )
					);
					if ( ! $deleted ) {
						wp_die( esc_html__( 'Login key already used', 'wp-domain-mapping' ) );
					}

					$wpdb->query(
						$wpdb->prepare(
							"DELETE FROM {$this->tables['logins']} WHERE t < %s",
							gmdate( 'Y-m-d H:i:s', time() - 120 )
						)
					);

					if ( function_exists( 'nocache_headers' ) ) {
						nocache_headers();
					}
					wp_set_auth_cookie( (int) $details->user_id );

					$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
					$request_uri = '/' . ltrim( $request_uri, '/' );
					wp_redirect(
						remove_query_arg(
							array( 'dm', 'action', 'k', 't' ),
							$protocol . $current_blog->domain . $request_uri
						)
					);
					exit;
				} else {
					wp_die( esc_html__( 'Incorrect or out of date login key', 'wp-domain-mapping' ) );
				}
			} else {
				wp_die( esc_html__( 'Unknown login key', 'wp-domain-mapping' ) );
			}
		} elseif ( 'logout' === $req_action ) {
			$req_key        = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : '';
			$target_blog_id = isset( $_GET['blogid'] ) ? absint( $_GET['blogid'] ) : 0;
			if ( '' === $req_key || $target_blog_id <= 0 ) {
				wp_die( esc_html__( 'Unknown logout key', 'wp-domain-mapping' ) );
			}

			$details = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$this->tables['logins']} WHERE id = %s AND blog_id = %d",
					$req_key,
					$target_blog_id
				)
			);

			if ( $details && hash_equals( (string) $details->id, $req_key ) ) {
				if ( $this->is_login_token_expired( $details->t ) ) {
					$wpdb->delete( $this->tables['logins'], array( 'id' => $details->id ), array( '%s' ) );
					wp_die( esc_html__( 'Logout key expired', 'wp-domain-mapping' ) );
				}

				$deleted = $wpdb->delete(
					$this->tables['logins'],
					array( 'id' => $details->id ),
					array( '%s' )
				);
				if ( ! $deleted ) {
					wp_die( esc_html__( 'Logout key already used', 'wp-domain-mapping' ) );
				}

				if ( function_exists( 'nocache_headers' ) ) {
					nocache_headers();
				}
				$blog = get_blog_details( $target_blog_id );
				wp_clear_auth_cookie();
				$target_url = ( is_object( $blog ) && ! empty( $blog->siteurl ) )
					? trailingslashit( $blog->siteurl ) . 'wp-login.php?loggedout=true'
					: wp_login_url() . '?loggedout=true';
				wp_redirect( $target_url );
				exit;
			} else {
				wp_die( esc_html__( 'Unknown logout key', 'wp-domain-mapping' ) );
			}
		}
	}

	/**
	 * Add JS loader for remote login (disabled unless explicitly enabled).
	 *
	 * @return void
	 */
	public function remote_login_js_loader() {
		global $current_site, $current_blog;

		if ( ! $this->is_remote_login_enabled() || is_user_logged_in() ) {
			return;
		}

		$protocol    = is_ssl() ? 'https://' : 'http://';
		$hash        = $this->get_hash();
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
		$request_uri = '/' . ltrim( $request_uri, '/' );
		$back_url    = $protocol . $current_blog->domain . $request_uri;

		$src = add_query_arg(
			array(
				'dm'     => $hash,
				'action' => 'load',
				'blogid' => (int) $current_blog->blog_id,
				'siteid' => (int) $current_blog->site_id,
				't'      => substr( $this->generate_secure_token(), 0, 8 ),
				'back'   => $back_url,
			),
			$protocol . $current_site->domain . $current_site->path
		);

		echo '<script src="' . esc_url( $src ) . '" type="text/javascript"></script>';
	}
}
