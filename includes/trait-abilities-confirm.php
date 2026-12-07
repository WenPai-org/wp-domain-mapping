<?php
/**
 * Two-phase confirmation gate and protected-blog write guard for WP_Domain_Mapping_Abilities.
 *
 * Delegates directly to WPBEE_Connect_Confirm::gate() when wpbee-connect v0.4+ is loaded,
 * avoids double-consuming tokens already verified by WPBEE_Connect_Rest::rest_tool_run(),
 * and provides an identical standalone HMAC-SHA256 single-use token gate otherwise.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Abilities_Confirm_Trait {

	/** Standalone confirmation token TTL in seconds (10 minutes). */
	const CONFIRM_TTL = 600;

	/** Transient prefix for standalone single-use confirmation token nonces. */
	const CONFIRM_TRANSIENT_PREFIX = 'wpdm_confirm_';

	/** Site option storing fallback HMAC secret when WP salts are absent. */
	const CONFIRM_SECRET_OPTION = 'dm_abilities_confirm_secret';

	/**
	 * Optional clock callback for deterministic expiry testing.
	 *
	 * @var callable|null
	 */
	private static $clock = null;

	/**
	 * Sets or resets custom unix timestamp clock for unit tests.
	 *
	 * @param callable|null $clock Callback returning int epoch seconds, or null.
	 * @return void
	 */
	public static function set_clock( ?callable $clock ) {
		self::$clock = $clock;
		if ( class_exists( 'WPBEE_Connect_Confirm' ) && method_exists( 'WPBEE_Connect_Confirm', 'set_clock' ) ) {
			WPBEE_Connect_Confirm::set_clock( $clock );
		}
	}

	/**
	 * Checks whether write operations on a target blog ID are blocked by Protected Blogs Lock.
	 *
	 * @param int $blog_id Target blog ID.
	 * @return WP_Error|null Null when writable, 403 WP_Error when locked.
	 */
	public static function check_protected_blog_write( $blog_id ) {
		$blog_id = (int) $blog_id;
		if ( class_exists( 'WPBEE_Connect_Multisite' ) && method_exists( 'WPBEE_Connect_Multisite', 'check_protected_write' ) ) {
			$res = WPBEE_Connect_Multisite::check_protected_write( $blog_id, false );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}

		$protected = WP_Domain_Mapping_URL_Rewriter::get_protected_blogs();
		if ( $blog_id > 0 && in_array( $blog_id, $protected, true ) ) {
			return new WP_Error(
				'wpbee_connect_protected_blog',
				sprintf( __( '站点 #%d 已启用受保护站点锁，拒绝执行写操作。', 'wp-domain-mapping' ), $blog_id ),
				array(
					'status'  => 403,
					'blog_id' => $blog_id,
				)
			);
		}

		return null;
	}

	/**
	 * Evaluates the two-phase confirmation gate for high-impact domain mutations.
	 *
	 * @param string $tool           Ability name (e.g. 'wpmu/bind-domain').
	 * @param array  $input          Raw input arguments.
	 * @param array  $impact_summary Structured preview/diff summary.
	 * @return true|array<string, mixed>|WP_Error
	 */
	public static function confirm_gate( $tool, array $input, array $impact_summary = array() ) {
		$dry_run = array_key_exists( 'dry_run', $input ) ? $input['dry_run'] : true;
		$token   = isset( $input['confirm_token'] ) && is_string( $input['confirm_token'] ) ? trim( $input['confirm_token'] ) : '';

		if ( false === $dry_run && '' !== $token && self::already_verified_by_wpbee_rest() ) {
			return true;
		}

		if ( class_exists( 'WPBEE_Connect_Confirm' ) && method_exists( 'WPBEE_Connect_Confirm', 'gate' ) ) {
			return WPBEE_Connect_Confirm::gate( (string) $tool, $input, $impact_summary );
		}

		if ( false !== $dry_run || '' === $token ) {
			return self::issue_standalone_plan( (string) $tool, $input, $impact_summary );
		}

		return self::verify_standalone_token( $token, (string) $tool, $input );
	}

	/**
	 * Detects whether WPBEE_Connect_Rest::rest_tool_run() already verified and consumed confirm_token.
	 *
	 * @return bool
	 */
	private static function already_verified_by_wpbee_rest() {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 );
		foreach ( $frames as $frame ) {
			if (
				isset( $frame['class'], $frame['function'] ) &&
				'WPBEE_Connect_Rest' === $frame['class'] &&
				'rest_tool_run' === $frame['function']
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Issues a standalone 10-minute single-use HMAC confirmation plan.
	 *
	 * @param string $tool           Tool name.
	 * @param array  $input          Input arguments.
	 * @param array  $impact_summary Planned impact summary.
	 * @return array<string, mixed>
	 */
	private static function issue_standalone_plan( $tool, array $input, array $impact_summary ) {
		$now     = self::now();
		$exp     = $now + self::CONFIRM_TTL;
		$jti     = bin2hex( random_bytes( 16 ) );
		$blog_id = function_exists( 'get_current_blog_id' ) ? max( 1, (int) get_current_blog_id() ) : 1;
		$claims  = array(
			'v'         => 1,
			'jti'       => $jti,
			'tool'      => $tool,
			'user_id'   => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'blog_id'   => $blog_id,
			'args_hash' => self::hash_confirm_args( $input ),
			'iat'       => $now,
			'exp'       => $exp,
		);

		$payload = self::b64url_encode( (string) wp_json_encode( $claims ) );
		$sig     = self::b64url_encode( hash_hmac( 'sha256', $payload, self::confirm_secret(), true ) );
		$token   = $payload . '.' . $sig;

		self::store_confirm_nonce( $jti, $exp );

		return array(
			'status'        => 'plan_required',
			'tool'          => $tool,
			'dry_run'       => true,
			'summary'       => $impact_summary,
			'confirm_token' => $token,
			'expires_at'    => $exp,
			'expires_in'    => self::CONFIRM_TTL,
			'blog_id'       => $blog_id,
			'instructions'  => __( '请核对上述变更摘要；确认执行时请传入 confirm_token 并将 dry_run 设为 false（10 分钟内单次有效）。', 'wp-domain-mapping' ),
		);
	}

	/**
	 * Verifies and atomically consumes a standalone HMAC confirmation token.
	 *
	 * @param string $token Issued token.
	 * @param string $tool  Tool name.
	 * @param array  $input Input arguments.
	 * @return true|WP_Error
	 */
	private static function verify_standalone_token( $token, $tool, array $input ) {
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return new WP_Error( 'wpbee_confirm_invalid_token', __( '确认令牌格式无效，请重新生成执行计划。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}

		$expected_sig = self::b64url_encode( hash_hmac( 'sha256', $parts[0], self::confirm_secret(), true ) );
		if ( ! hash_equals( $expected_sig, $parts[1] ) ) {
			return new WP_Error( 'wpbee_confirm_invalid_token', __( '确认令牌签名校验失败，请重新生成执行计划。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}

		$claims = json_decode( (string) self::b64url_decode( $parts[0] ), true );
		if ( ! is_array( $claims ) || empty( $claims['jti'] ) || empty( $claims['tool'] ) || ! isset( $claims['exp'], $claims['args_hash'] ) ) {
			return new WP_Error( 'wpbee_confirm_invalid_token', __( '确认令牌载荷损坏，请重新生成执行计划。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}

		$jti = (string) $claims['jti'];
		$now = self::now();
		if ( $now > (int) $claims['exp'] ) {
			self::delete_confirm_nonce( $jti );
			return new WP_Error( 'wpbee_confirm_expired_token', __( '确认令牌已过期，请重新生成执行计划。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}

		$uid  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$bid  = function_exists( 'get_current_blog_id' ) ? max( 1, (int) get_current_blog_id() ) : 1;
		$hash = self::hash_confirm_args( $input );

		if (
			(string) $claims['tool'] !== $tool ||
			(int) ( $claims['user_id'] ?? -1 ) !== $uid ||
			(int) ( $claims['blog_id'] ?? -1 ) !== $bid ||
			! hash_equals( (string) $claims['args_hash'], $hash )
		) {
			return new WP_Error( 'wpbee_confirm_payload_mismatch', __( '确认令牌与当前工具、用户、站点或参数不一致。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}

		$stored = self::read_confirm_nonce( $jti );
		if ( false === $stored || (int) $stored < $now ) {
			return new WP_Error( 'wpbee_confirm_replayed_token', __( '确认令牌已被使用或失效，禁止重复提交。', 'wp-domain-mapping' ), array( 'status' => 409 ) );
		}

		self::delete_confirm_nonce( $jti );

		return true;
	}

	/**
	 * Produces canonical SHA-256 digest of input excluding dry_run and confirm_token.
	 *
	 * @param array $input Raw arguments.
	 * @return string
	 */
	private static function hash_confirm_args( array $input ) {
		unset( $input['dry_run'], $input['confirm_token'] );
		$normalized = self::canonicalize_value( $input );
		return hash( 'sha256', (string) wp_json_encode( $normalized ) );
	}

	/**
	 * Recursively sorts associative keys for deterministic hashing.
	 *
	 * @param mixed $val Value to canonicalize.
	 * @return mixed
	 */
	private static function canonicalize_value( $val ) {
		if ( is_array( $val ) ) {
			$is_list = ( array_keys( $val ) === range( 0, count( $val ) - 1 ) );
			if ( ! $is_list ) {
				ksort( $val );
			}
			foreach ( $val as $k => $v ) {
				$val[ $k ] = self::canonicalize_value( $v );
			}
		}
		return $val;
	}

	/**
	 * Returns current timestamp using injected clock or system time().
	 *
	 * @return int
	 */
	private static function now() {
		return is_callable( self::$clock ) ? (int) call_user_func( self::$clock ) : time();
	}

	/**
	 * Derives HMAC signing secret from WordPress salts or persistent site option.
	 *
	 * @return string
	 */
	private static function confirm_secret() {
		if ( function_exists( 'wp_salt' ) ) {
			$salt = (string) wp_salt( 'auth' );
			if ( strlen( $salt ) >= 16 ) {
				return hash( 'sha256', 'wpdm_confirm_v3|' . $salt, true );
			}
		}
		$secret = (string) get_site_option( self::CONFIRM_SECRET_OPTION, '' );
		if ( strlen( $secret ) < 32 ) {
			$secret = bin2hex( random_bytes( 32 ) );
			update_site_option( self::CONFIRM_SECRET_OPTION, $secret );
		}
		return hash( 'sha256', 'wpdm_confirm_v3|' . $secret, true );
	}

	/**
	 * Stores single-use JTI nonce in site transient.
	 *
	 * @param string $jti Token ID.
	 * @param int    $exp Expiry timestamp.
	 * @return void
	 */
	private static function store_confirm_nonce( $jti, $exp ) {
		$key = self::CONFIRM_TRANSIENT_PREFIX . $jti;
		if ( function_exists( 'set_site_transient' ) ) {
			set_site_transient( $key, $exp, self::CONFIRM_TTL );
		} else {
			update_site_option( $key, $exp );
		}
	}

	/**
	 * Reads single-use JTI nonce from site transient.
	 *
	 * @param string $jti Token ID.
	 * @return int|false
	 */
	private static function read_confirm_nonce( $jti ) {
		$key = self::CONFIRM_TRANSIENT_PREFIX . $jti;
		if ( function_exists( 'get_site_transient' ) ) {
			return get_site_transient( $key );
		}
		return get_site_option( $key, false );
	}

	/**
	 * Deletes single-use JTI nonce from site transient.
	 *
	 * @param string $jti Token ID.
	 * @return void
	 */
	private static function delete_confirm_nonce( $jti ) {
		$key = self::CONFIRM_TRANSIENT_PREFIX . $jti;
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( $key );
		} else {
			delete_site_option( $key );
		}
	}

	/**
	 * URL-safe Base64 encoder.
	 *
	 * @param string $raw Raw bytes.
	 * @return string
	 */
	private static function b64url_encode( $raw ) {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/**
	 * URL-safe Base64 decoder.
	 *
	 * @param string $encoded Encoded token segment.
	 * @return string|false
	 */
	private static function b64url_decode( $encoded ) {
		$pad = strlen( $encoded ) % 4;
		if ( $pad > 0 ) {
			$encoded .= str_repeat( '=', 4 - $pad );
		}
		return base64_decode( strtr( $encoded, '-_', '+/' ), true );
	}
}
