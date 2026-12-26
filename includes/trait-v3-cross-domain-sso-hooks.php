<?php
/**
 * WordPress runtime hooks (REST API, init query exchange, logout sync, login button)
 * for WPDM_V3_Cross_Domain_SSO.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WPDM_V3_Cross_Domain_SSO_Hooks_Trait {

	/** Registers runtime hooks (all handlers stay inert while disabled). */
	private function register_hooks(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'init', array( $this, 'handle_query_sso' ), 2 );
		add_action( 'wp_logout', array( $this, 'handle_sync_logout' ), 10, 1 );
		add_action( 'login_form', array( $this, 'render_login_button' ) );
	}

	/** Registers wp-domain-mapping/v1 SSO REST endpoints when enabled. */
	public function register_rest_routes(): void {
		if ( ! self::is_enabled() || ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		register_rest_route(
			self::REST_NAMESPACE,
			'/sso/issue',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_issue_token' ),
				'permission_callback' => array( $this, 'rest_permission_issue' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/sso/exchange',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_exchange_token' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/sso/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_get_status' ),
				'permission_callback' => static function (): bool {
					return function_exists( 'current_user_can' ) && current_user_can( 'manage_network_options' );
				},
			)
		);
	}

	/** Permission callback for POST /sso/issue (logged-in user + valid wp_rest nonce). */
	public function rest_permission_issue( $request = null ) {
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid <= 0 || ( function_exists( 'is_user_logged_in' ) && ! is_user_logged_in() ) ) {
			return new WP_Error( 'dm_sso_auth_required', __( '请先登录主站账号。', 'wp-domain-mapping' ), array( 'status' => 401 ) );
		}
		if ( function_exists( 'wp_verify_nonce' ) ) {
			$nonce = '';
			if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
				$nonce = (string) $request->get_header( 'X-WP-Nonce' );
			}
			if ( '' === $nonce && is_object( $request ) && method_exists( $request, 'get_param' ) ) {
				$nonce = (string) $request->get_param( '_wpnonce' );
			}
			if ( '' === $nonce && isset( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
				$nonce = sanitize_text_field( (string) wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) );
			}
			if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				return new WP_Error( 'dm_sso_invalid_nonce', __( '安全校验失败，请刷新页面后重试。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
			}
		}
		return true;
	}

	/** REST handler: POST /sso/issue. */
	public function rest_issue_token( $request ) {
		if ( ! self::is_enabled() ) {
			return new WP_Error( 'dm_sso_disabled', __( '跨站单点登录尚未启用。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}
		self::send_no_cache_headers();
		$rl = self::check_rate_limit( self::get_client_ip(), 'sso_issue' );
		if ( is_wp_error( $rl ) ) {
			return $rl;
		}
		$blog_id     = is_object( $request ) && method_exists( $request, 'get_param' ) ? absint( $request->get_param( 'target_blog_id' ) ) : 0;
		$redirect_to = is_object( $request ) && method_exists( $request, 'get_param' ) ? trim( (string) $request->get_param( 'redirect_to' ) ) : '';
		$token       = self::issue_token( get_current_user_id(), $blog_id, $redirect_to );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$data = array(
			'token'          => $token,
			'sso_url'        => self::build_sso_url( $token, $blog_id, $redirect_to ),
			'target_blog_id' => $blog_id,
			'expires_in'     => (int) self::get_settings()['token_ttl'],
		);
		return function_exists( 'rest_ensure_response' ) ? rest_ensure_response( $data ) : $data;
	}

	/** REST handler: POST /sso/exchange. */
	public function rest_exchange_token( $request ) {
		if ( ! self::is_enabled() ) {
			return new WP_Error( 'dm_sso_disabled', __( '跨站单点登录尚未启用。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}
		self::send_no_cache_headers();
		$rl = self::check_rate_limit( self::get_client_ip(), 'sso_exchange' );
		if ( is_wp_error( $rl ) ) {
			return $rl;
		}
		$token    = is_object( $request ) && method_exists( $request, 'get_param' ) ? (string) $request->get_param( 'token' ) : '';
		$remember = is_object( $request ) && method_exists( $request, 'get_param' ) ? (bool) $request->get_param( 'remember' ) : false;
		$consumed = self::consume_token( $token, get_current_blog_id() );
		if ( is_wp_error( $consumed ) ) {
			return $consumed;
		}
		if ( function_exists( 'wp_set_auth_cookie' ) ) {
			wp_set_auth_cookie( (int) $consumed['user_id'], $remember, function_exists( 'is_ssl' ) && is_ssl() );
		}
		if ( function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( (int) $consumed['user_id'] );
		}
		$data = array(
			'authenticated'  => true,
			'user_id'        => (int) $consumed['user_id'],
			'target_blog_id' => (int) $consumed['target_blog_id'],
			'redirect_to'    => (string) $consumed['redirect_to'],
		);
		return function_exists( 'rest_ensure_response' ) ? rest_ensure_response( $data ) : $data;
	}

	/** REST handler: GET /sso/status (sanitized config only, zero secrets). */
	public function rest_get_status() {
		$settings = self::get_settings();
		return function_exists( 'rest_ensure_response' ) ? rest_ensure_response( $settings ) : $settings;
	}

	/** Handles ?wpdm_sso=<token> consumption and main-site ?wpdm_sso_init=1 initiation on init. */
	public function handle_query_sso(): void {
		if ( ! self::is_enabled() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Protected by signed HMAC one-time token.
		if ( ! empty( $_GET[ self::QUERY_TOKEN ] ) ) {
			self::send_no_cache_headers();
			$rl = self::check_rate_limit( self::get_client_ip(), 'sso_query' );
			if ( is_wp_error( $rl ) ) {
				if ( function_exists( 'wp_die' ) ) {
					wp_die( esc_html__( '单点登录请求过于频繁，请稍后重试。', 'wp-domain-mapping' ), '', array( 'response' => 429 ) );
				}
				return;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw_tok  = sanitize_text_field( (string) wp_unslash( $_GET[ self::QUERY_TOKEN ] ) );
			$consumed = self::consume_token( $raw_tok, get_current_blog_id() );
			if ( is_wp_error( $consumed ) ) {
				return;
			}
			if ( function_exists( 'wp_set_auth_cookie' ) ) {
				wp_set_auth_cookie( (int) $consumed['user_id'], false, function_exists( 'is_ssl' ) && is_ssl() );
			}
			if ( function_exists( 'wp_set_current_user' ) ) {
				wp_set_current_user( (int) $consumed['user_id'] );
			}
			$clean_url = function_exists( 'remove_query_arg' )
				? (string) remove_query_arg( self::QUERY_TOKEN, (string) $consumed['redirect_to'] )
				: preg_replace( '/([?&])' . preg_quote( self::QUERY_TOKEN, '/' ) . '=[^&]*(&?)/', '$1', (string) $consumed['redirect_to'] );
			$clean_url = rtrim( (string) $clean_url, '?&' );
			if ( self::is_allowed_redirect_url( $clean_url, (int) $consumed['target_blog_id'] ) && function_exists( 'wp_redirect' ) ) {
				wp_redirect( function_exists( 'esc_url_raw' ) ? esc_url_raw( $clean_url ) : $clean_url );
				exit;
			}
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Main-site initiator validates allowed blog & redirect_to.
		if ( ! empty( $_GET[ self::QUERY_INIT ] ) && function_exists( 'is_main_site' ) && is_main_site() ) {
			self::send_no_cache_headers();
			$target_blog = isset( $_GET['blog_id'] ) ? absint( $_GET['blog_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$redirect_to = isset( $_GET['redirect_to'] ) ? trim( (string) wp_unslash( $_GET['redirect_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( '' === $redirect_to && $target_blog > 0 ) {
				$redirect_to = self::resolve_default_redirect_url( $target_blog );
			}
			if ( ! self::is_allowed_blog( $target_blog ) || ! self::is_allowed_redirect_url( $redirect_to, $target_blog ) ) {
				return;
			}
			if ( function_exists( 'is_user_logged_in' ) && ! is_user_logged_in() ) {
				if ( function_exists( 'wp_login_url' ) && function_exists( 'wp_safe_redirect' ) ) {
					$self_url = add_query_arg( array( self::QUERY_INIT => '1', 'blog_id' => $target_blog, 'redirect_to' => $redirect_to ), home_url( '/' ) );
					wp_safe_redirect( wp_login_url( $self_url ) );
					exit;
				}
				return;
			}
			$rl = self::check_rate_limit( self::get_client_ip(), 'sso_init' );
			if ( is_wp_error( $rl ) ) {
				if ( function_exists( 'wp_die' ) ) {
					wp_die( esc_html__( '单点登录请求过于频繁，请稍后重试。', 'wp-domain-mapping' ), '', array( 'response' => 429 ) );
				}
				return;
			}
			$tok = self::issue_token( get_current_user_id(), $target_blog, $redirect_to );
			if ( ! is_wp_error( $tok ) && function_exists( 'wp_redirect' ) ) {
				$sso_url = self::build_sso_url( $tok, $target_blog, $redirect_to );
				wp_redirect( function_exists( 'esc_url_raw' ) ? esc_url_raw( $sso_url ) : $sso_url );
				exit;
			}
		}
	}

	/** Revokes all user session tokens across all mapped domains on wp_logout when sync_logout=true. */
	public function handle_sync_logout( $user_id = 0 ): void {
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['sync_logout'] ) ) {
			return;
		}
		$uid = absint( $user_id );
		if ( $uid <= 0 && function_exists( 'get_current_user_id' ) ) {
			$uid = absint( get_current_user_id() );
		}
		if ( $uid > 0 && class_exists( 'WP_Session_Tokens' ) ) {
			WP_Session_Tokens::get_instance( $uid )->destroy_all();
		}
	}

	/** Renders optional clean SSO login button on subsite wp-login.php (zero inline JS). */
	public function render_login_button(): void {
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['show_login_button'] ) ) {
			return;
		}
		if ( function_exists( 'is_main_site' ) && is_main_site() ) {
			return;
		}
		$blog_id = get_current_blog_id();
		if ( ! self::is_allowed_blog( $blog_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Validated against mapped/registered host allowlist.
		$req_redirect = isset( $_GET['redirect_to'] ) ? trim( (string) wp_unslash( $_GET['redirect_to'] ) ) : '';
		$return_url   = ( '' !== $req_redirect && self::is_allowed_redirect_url( $req_redirect, $blog_id ) )
			? $req_redirect
			: self::resolve_default_redirect_url( $blog_id );
		if ( '' === $return_url || ! self::is_allowed_redirect_url( $return_url, $blog_id ) ) {
			return;
		}
		$main_url = function_exists( 'network_home_url' )
			? (string) network_home_url( '/' )
			: ( function_exists( 'get_home_url' ) ? (string) get_home_url( get_main_site_id(), '/' ) : '' );
		if ( '' === $main_url ) {
			return;
		}
		$init_url = function_exists( 'add_query_arg' )
			? (string) add_query_arg( array( self::QUERY_INIT => '1', 'blog_id' => $blog_id, 'redirect_to' => $return_url ), $main_url )
			: $main_url . '?' . http_build_query( array( self::QUERY_INIT => '1', 'blog_id' => $blog_id, 'redirect_to' => $return_url ) );
		printf(
			'<p class="wpdm-sso-login"><a class="button button-large" href="%s">%s</a></p>',
			esc_url( $init_url ),
			esc_html( (string) $settings['button_label'] )
		);
	}

	/** Emits strict no-store and no-referrer headers on SSO token endpoints. */
	private static function send_no_cache_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		header( 'Cache-Control: no-store, no-cache, must-revalidate, private' );
		header( 'Pragma: no-cache' );
		header( 'Referrer-Policy: no-referrer' );
	}

	/** Resolves client IP for rate limiting. */
	private static function get_client_ip(): string {
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return '' !== $raw ? $raw : 'unknown';
	}
}
