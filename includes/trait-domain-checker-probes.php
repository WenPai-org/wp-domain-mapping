<?php
/**
 * Injectable DNS and HTTPS reachability probe trait for WP_Domain_Mapping_Checker.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Checker_Probes_Trait {

	/**
	 * Optional custom DNS resolver callback for tests: fn(string $domain): array.
	 *
	 * @var callable|null
	 */
	private static $dns_resolver = null;

	/**
	 * Optional custom HTTPS probe callback for tests: fn(string $domain): array.
	 *
	 * @var callable|null
	 */
	private static $https_prober = null;

	/**
	 * Optional custom sunrise status callback for tests: fn(): array.
	 *
	 * @var callable|null
	 */
	private static $sunrise_checker = null;

	/**
	 * Injects custom DNS, HTTPS, and sunrise probes for deterministic unit testing.
	 *
	 * @param callable|null $dns_resolver    DNS probe stub.
	 * @param callable|null $https_prober    HTTPS probe stub.
	 * @param callable|null $sunrise_checker Sunrise status stub.
	 * @return void
	 */
	public static function set_resolvers( ?callable $dns_resolver = null, ?callable $https_prober = null, ?callable $sunrise_checker = null ) {
		self::$dns_resolver    = $dns_resolver;
		self::$https_prober    = $https_prober;
		self::$sunrise_checker = $sunrise_checker;
	}

	/**
	 * Resets all injected test probes back to runtime defaults.
	 *
	 * @return void
	 */
	public static function reset_resolvers() {
		self::$dns_resolver    = null;
		self::$https_prober    = null;
		self::$sunrise_checker = null;
	}

	/**
	 * Checks whether an IP address belongs strictly to public routable space.
	 *
	 * @param string $ip IPv4 or IPv6 literal.
	 * @return bool
	 */
	public static function is_public_ip( $ip ) {
		return false !== filter_var(
			(string) $ip,
			FILTER_VALIDATE_IP,
			FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
		);
	}

	/**
	 * Resolves DNS A/AAAA/CNAME records (via injected stub or PHP dns_get_record).
	 *
	 * @param string $domain Normalized domain.
	 * @return array<string, mixed>
	 */
	public static function probe_dns( $domain ) {
		$expected_ip_raw = function_exists( 'get_site_option' ) ? (string) get_site_option( 'dm_ipaddress', '' ) : '';
		$expected_ips    = array_values( array_filter( array_map( 'trim', explode( ',', $expected_ip_raw ) ) ) );
		$expected_cname  = function_exists( 'get_site_option' ) ? strtolower( trim( (string) get_site_option( 'dm_cname', '' ), '. ' ) ) : '';

		if ( is_callable( self::$dns_resolver ) ) {
			$raw     = (array) call_user_func( self::$dns_resolver, $domain );
			$a_recs  = isset( $raw['a_records'] ) && is_array( $raw['a_records'] ) ? array_values( $raw['a_records'] ) : array();
			$cnames  = isset( $raw['cname_records'] ) && is_array( $raw['cname_records'] )
				? array_map( static function ( $c ) { return strtolower( trim( (string) $c, '. ' ) ); }, $raw['cname_records'] )
				: array();
			$priv_ip = ! empty( $raw['has_private_ip'] );
			foreach ( $a_recs as $ip ) {
				if ( ! self::is_public_ip( (string) $ip ) ) {
					$priv_ip = true;
				}
			}
			$resolved = isset( $raw['resolved'] ) ? (bool) $raw['resolved'] : ( ! empty( $a_recs ) || ! empty( $cnames ) );

			return array(
				'checked'        => true,
				'resolved'       => $resolved,
				'a_records'      => $a_recs,
				'cname_records'  => $cnames,
				'has_private_ip' => $priv_ip,
				'matches_target' => self::matches_expected_dns( $a_recs, $cnames, $expected_ips, $expected_cname ),
				'expected_ips'   => $expected_ips,
				'expected_cname' => $expected_cname,
				'status'         => $priv_ip ? 'private_ip_blocked' : ( $resolved ? 'resolved' : 'unresolved' ),
			);
		}

		$a_recs  = array();
		$cnames  = array();
		$priv_ip = false;
		$records = function_exists( 'dns_get_record' ) ? @dns_get_record( $domain, DNS_A + DNS_AAAA + DNS_CNAME ) : array();
		if ( is_array( $records ) ) {
			foreach ( $records as $rec ) {
				$type = strtoupper( (string) ( $rec['type'] ?? '' ) );
				if ( 'A' === $type && ! empty( $rec['ip'] ) ) {
					$a_recs[] = (string) $rec['ip'];
					if ( ! self::is_public_ip( (string) $rec['ip'] ) ) {
						$priv_ip = true;
					}
				} elseif ( 'AAAA' === $type && ! empty( $rec['ipv6'] ) ) {
					$a_recs[] = (string) $rec['ipv6'];
					if ( ! self::is_public_ip( (string) $rec['ipv6'] ) ) {
						$priv_ip = true;
					}
				} elseif ( 'CNAME' === $type && ! empty( $rec['target'] ) ) {
					$cnames[] = strtolower( trim( (string) $rec['target'], '. ' ) );
				}
			}
		}

		$resolved = ! empty( $a_recs ) || ! empty( $cnames );

		return array(
			'checked'        => true,
			'resolved'       => $resolved,
			'a_records'      => $a_recs,
			'cname_records'  => $cnames,
			'has_private_ip' => $priv_ip,
			'matches_target' => self::matches_expected_dns( $a_recs, $cnames, $expected_ips, $expected_cname ),
			'expected_ips'   => $expected_ips,
			'expected_cname' => $expected_cname,
			'status'         => $priv_ip ? 'private_ip_blocked' : ( $resolved ? 'resolved' : 'unresolved' ),
		);
	}

	/**
	 * Probes HTTPS/TLS reachability (via injected stub or safe wp_remote_head).
	 *
	 * @param string     $domain     Normalized domain.
	 * @param array|null $dns_result Optional prior DNS check result.
	 * @return array<string, mixed>
	 */
	public static function probe_https( $domain, $dns_result = null ) {
		$validation = WP_Domain_Mapping_Checker::validate_bindable_host( $domain );
		if ( ! $validation['valid'] ) {
			return array(
				'checked'     => true,
				'reachable'   => false,
				'ssl_valid'   => false,
				'status_code' => null,
				'error'       => (string) ( $validation['error_code'] ?? 'invalid_domain' ),
			);
		}
		$domain = $validation['domain'];

		if ( null === $dns_result ) {
			$dns_result = self::probe_dns( $domain );
		}

		if ( is_array( $dns_result ) && ! empty( $dns_result['has_private_ip'] ) ) {
			return array(
				'checked'     => true,
				'reachable'   => false,
				'ssl_valid'   => false,
				'status_code' => null,
				'error'       => 'private_ip_blocked',
			);
		}

		if ( is_callable( self::$https_prober ) ) {
			$raw = (array) call_user_func( self::$https_prober, $domain );
			return array(
				'checked'     => true,
				'reachable'   => ! empty( $raw['reachable'] ),
				'ssl_valid'   => ! empty( $raw['ssl_valid'] ),
				'status_code' => isset( $raw['status_code'] ) ? (int) $raw['status_code'] : null,
				'error'       => isset( $raw['error'] ) ? (string) $raw['error'] : null,
			);
		}

		if ( ! function_exists( 'wp_safe_remote_head' ) ) {
			return array(
				'checked'     => false,
				'reachable'   => false,
				'ssl_valid'   => false,
				'status_code' => null,
				'error'       => 'http_client_unavailable',
			);
		}

		$response = wp_safe_remote_head(
			'https://' . $domain . '/',
			array(
				'timeout'            => 5,
				'redirection'        => 0,
				'sslverify'          => true,
				'reject_unsafe_urls' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'checked'     => true,
				'reachable'   => false,
				'ssl_valid'   => false,
				'status_code' => null,
				'error'       => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		return array(
			'checked'     => true,
			'reachable'   => ( $code >= 200 && $code < 500 ),
			'ssl_valid'   => ( $code > 0 ),
			'status_code' => $code,
			'error'       => null,
		);
	}

	/**
	 * Compares resolved A/CNAME records against configured network IP/CNAME targets.
	 *
	 * @param string[] $a_records      Resolved A/AAAA IPs.
	 * @param string[] $cname_records  Resolved CNAME targets.
	 * @param string[] $expected_ips   Configured server IPs.
	 * @param string   $expected_cname Configured server CNAME.
	 * @return bool|null Null when network target is not configured.
	 */
	private static function matches_expected_dns( array $a_records, array $cname_records, array $expected_ips, $expected_cname ) {
		if ( '' !== $expected_cname ) {
			return in_array( $expected_cname, $cname_records, true );
		}
		if ( ! empty( $expected_ips ) ) {
			return ! empty( array_intersect( $expected_ips, $a_records ) );
		}
		return null;
	}
}
