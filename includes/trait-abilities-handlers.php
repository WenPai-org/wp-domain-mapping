<?php
/**
 * Execution handlers for the 5 wpmu/* domain abilities in WP_Domain_Mapping_Abilities.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Abilities_Handlers_Trait {

	/**
	 * Executes wpmu/list-domains (read-only).
	 *
	 * @param array $input Optional filters: blog_id, page, per_page, only_mapped.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_list_domains( $input = array() ) {
		global $wpdb;

		$input       = is_array( $input ) ? $input : array();
		$blog_id     = isset( $input['blog_id'] ) ? absint( $input['blog_id'] ) : 0;
		$page        = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
		$per_page    = isset( $input['per_page'] ) ? min( 200, max( 1, (int) $input['per_page'] ) ) : 50;
		$only_mapped = ! empty( $input['only_mapped'] );

		$offset = ( $page - 1 ) * $per_page;
		$paged  = self::query_network_blogs_paged( $blog_id, $page, $per_page, $only_mapped );
		$raw_sites = $paged['sites'];
		$total     = (int) $paged['total'];

		if ( $blog_id > 0 && empty( $raw_sites ) && ! $only_mapped ) {
			return new WP_Error(
				'wpmu_site_not_found',
				sprintf( __( '站点 #%d 不存在。', 'wp-domain-mapping' ), $blog_id ),
				array( 'status' => 404 )
			);
		}

		$main_site_id    = function_exists( 'get_main_site_id' ) ? max( 1, (int) get_main_site_id() ) : 1;
		$protected_blogs = WP_Domain_Mapping_URL_Rewriter::get_protected_blogs();
		$page_ids        = array_map( static fn( $s ) => (int) $s->blog_id, $raw_sites );
		$domains_by_blog = self::prefetch_domains_for_blogs( $page_ids );
		$paged_items     = array();

		foreach ( $raw_sites as $site ) {
			$bid   = (int) $site->blog_id;
			$hosts = WP_Domain_Mapping_Dual_Host::get_site_hosts( $bid );
			$mapped_rows = isset( $domains_by_blog[ $bid ] ) ? $domains_by_blog[ $bid ] : $hosts['mapped_domains'];
			if ( $only_mapped && empty( $mapped_rows ) ) {
				continue;
			}

			$mapped_with_health = array();
			foreach ( $mapped_rows as $m ) {
				$dom                  = (string) $m['domain'];
				$health               = dm_get_health_result( $dom );
				$mapped_with_health[] = array(
					'domain'     => $dom,
					'is_primary' => ! empty( $m['is_primary'] ),
					'active'     => (int) ( $m['active'] ?? 0 ),
					'healthy'    => is_array( $health ) ? dm_is_domain_healthy( $dom ) : null,
				);
			}

			$paged_items[] = array(
				'blog_id'          => $bid,
				'is_main_site'     => ( $bid === $main_site_id ),
				'original_domain'  => $hosts['original_domain'],
				'original_path'    => $hosts['original_path'],
				'public_host'      => $hosts['public_host'],
				'admin_host'       => $hosts['admin_host'],
				'dual_host_active' => $hosts['dual_host_active'],
				'primary_domain'   => $hosts['primary_domain'],
				'mapped_domains'   => $mapped_with_health,
				'status'           => self::resolve_blog_status_label( $site ),
				'flags'            => array(
					'archived' => ! empty( $site->archived ),
					'deleted'  => ! empty( $site->deleted ),
					'spam'     => ! empty( $site->spam ),
				),
				'protected'        => in_array( $bid, $protected_blogs, true ),
			);
		}

		return array(
			'sunrise'          => WP_Domain_Mapping_Checker::check_sunrise_status(),
			'dual_host_policy' => WP_Domain_Mapping_Dual_Host::get_network_policy(),
			'sites'            => $paged_items,
			'total'            => $total,
			'page'             => $page,
			'per_page'         => $per_page,
			'total_pages'      => $total > 0 ? (int) ceil( $total / $per_page ) : 0,
		);
	}

	/**
	 * Executes wpmu/check-domain (read-only).
	 *
	 * @param array $input Required: domain. Optional: blog_id, check_dns, check_https.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_check_domain( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		if ( empty( $input['domain'] ) || ! is_string( $input['domain'] ) ) {
			return new WP_Error( 'wpmu_missing_domain', __( '必须提供待检查的 domain 参数。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
		}

		return WP_Domain_Mapping_Checker::check(
			$input['domain'],
			array(
				'blog_id'     => isset( $input['blog_id'] ) ? absint( $input['blog_id'] ) : 0,
				'check_dns'   => ! empty( $input['check_dns'] ),
				'check_https' => ! empty( $input['check_https'] ),
			)
		);
	}

	/**
	 * Executes wpmu/bind-domain (confirm-gated write, default dry_run: true).
	 *
	 * @param array $input Required: blog_id, domain. Optional: is_primary, admin_host, dry_run, confirm_token.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_bind_domain( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$blog_id = isset( $input['blog_id'] ) ? absint( $input['blog_id'] ) : 0;
		$raw_dom = isset( $input['domain'] ) && is_string( $input['domain'] ) ? trim( $input['domain'] ) : '';

		if ( $blog_id <= 0 || '' === $raw_dom ) {
			return new WP_Error( 'wpmu_invalid_arguments', __( '必须提供有效的 blog_id 与 domain。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
		}

		$protected_err = self::check_protected_blog_write( $blog_id );
		if ( is_wp_error( $protected_err ) ) {
			return $protected_err;
		}

		$main_site_id = function_exists( 'get_main_site_id' ) ? max( 1, (int) get_main_site_id() ) : 1;
		if ( $blog_id === $main_site_id ) {
			return new WP_Error( 'wpmu_main_site_mapping_forbidden', __( '禁止直接为主站点绑定自定义映射域名。', 'wp-domain-mapping' ), array( 'status' => 403 ) );
		}

		$sites = self::query_network_blogs( $blog_id );
		if ( empty( $sites ) || ! empty( $sites[0]->deleted ) ) {
			return new WP_Error( 'wpmu_site_not_found', sprintf( __( '目标子站点 #%d 不存在或已被删除。', 'wp-domain-mapping' ), $blog_id ), array( 'status' => 404 ) );
		}

		$validation = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_dom );
		if ( ! $validation['valid'] ) {
			return new WP_Error(
				'wpmu_invalid_domain',
				implode( ' ', $validation['errors'] ),
				array(
					'status'     => 400,
					'error_code' => $validation['error_code'],
					'domain'     => $raw_dom,
				)
			);
		}

		$domain   = $validation['domain'];
		$conflict = WP_Domain_Mapping_Checker::check_conflict( $domain, $blog_id );
		if ( $conflict['has_conflict'] ) {
			return new WP_Error(
				'wpmu_domain_conflict',
				sprintf( __( '域名 %1$s 已被站点 #%2$d 占用（来源：%3$s）。', 'wp-domain-mapping' ), $domain, (int) $conflict['owner_blog_id'], (string) $conflict['source'] ),
				array(
					'status'   => 409,
					'conflict' => $conflict,
				)
			);
		}

		$has_admin_host_arg = array_key_exists( 'admin_host', $input );
		$clean_admin_host   = '';
		if ( $has_admin_host_arg && '' !== trim( (string) $input['admin_host'] ) ) {
			$ah_val = WP_Domain_Mapping_Checker::validate_bindable_host( (string) $input['admin_host'] );
			if ( ! $ah_val['valid'] ) {
				return new WP_Error( 'wpmu_invalid_admin_host', implode( ' ', $ah_val['errors'] ), array( 'status' => 400 ) );
			}
			$clean_admin_host = $ah_val['domain'];
		}

		$is_primary = array_key_exists( 'is_primary', $input ) ? (bool) $input['is_primary'] : true;
		$before     = WP_Domain_Mapping_Dual_Host::get_site_hosts( $blog_id );
		$operation  = ( $conflict['same_blog'] && 'mapped_domain' === $conflict['source'] ) ? 'update_existing' : 'bind_new';

		$summary = array(
			'action'           => 'bind_domain',
			'operation'        => $operation,
			'blog_id'          => $blog_id,
			'domain'           => $domain,
			'is_primary'       => $is_primary,
			'previous_primary' => $before['primary_domain'],
			'original_domain'  => $before['original_domain'],
			'admin_host_after' => $has_admin_host_arg ? $clean_admin_host : $before['admin_host'],
			'sunrise'          => WP_Domain_Mapping_Checker::check_sunrise_status(),
		);

		$gate = self::confirm_gate( 'wpmu/bind-domain', $input, $summary );
		if ( true !== $gate ) {
			return $gate;
		}

		if ( 'update_existing' === $operation ) {
			$ok = dm_update_domain( $domain, $blog_id, $is_primary ? 1 : 0 );
		} else {
			$ok = ( false !== dm_add_domain( $blog_id, $domain, $is_primary ? 1 : 0 ) );
		}

		if ( ! $ok ) {
			return new WP_Error( 'wpmu_bind_failed', __( '写入域名映射表失败。', 'wp-domain-mapping' ), array( 'status' => 500 ) );
		}

		if ( $has_admin_host_arg ) {
			$ah_res = WP_Domain_Mapping_Dual_Host::set_site_admin_host( $blog_id, $clean_admin_host );
			if ( is_wp_error( $ah_res ) ) {
				return $ah_res;
			}
		}

		$after = WP_Domain_Mapping_Dual_Host::get_site_hosts( $blog_id );

		return array(
			'status'           => 'completed',
			'dry_run'          => false,
			'operation'        => $operation,
			'blog_id'          => $blog_id,
			'domain'           => $domain,
			'is_primary'       => $is_primary,
			'previous_primary' => $before['primary_domain'],
			'public_host'      => $after['public_host'],
			'admin_host'       => $after['admin_host'],
			'mapped_domains'   => $after['mapped_domains'],
		);
	}

	/**
	 * Executes wpmu/unbind-domain (confirm-gated write, default dry_run: true).
	 *
	 * @param array $input Required: domain. Optional: blog_id, promote_fallback_alias, dry_run, confirm_token.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_unbind_domain( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$raw_dom = isset( $input['domain'] ) && is_string( $input['domain'] ) ? trim( $input['domain'] ) : '';
		if ( '' === $raw_dom ) {
			return new WP_Error( 'wpmu_missing_domain', __( '必须提供要解绑的 domain 参数。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
		}

		$domain   = WP_Domain_Mapping_Checker::normalize_domain( $raw_dom );
		$existing = dm_get_domain_by_name( $domain );
		if ( ! is_object( $existing ) || empty( $existing->blog_id ) ) {
			return new WP_Error( 'wpmu_domain_not_found', sprintf( __( '未找到已绑定的映射域名 %s。', 'wp-domain-mapping' ), $domain ), array( 'status' => 404 ) );
		}

		$owner_blog_id = (int) $existing->blog_id;
		if ( ! empty( $input['blog_id'] ) && absint( $input['blog_id'] ) !== $owner_blog_id ) {
			return new WP_Error(
				'wpmu_domain_blog_mismatch',
				sprintf( __( '域名 %1$s 属于站点 #%2$d，与传入的 blog_id #%3$d 不一致。', 'wp-domain-mapping' ), $domain, $owner_blog_id, absint( $input['blog_id'] ) ),
				array( 'status' => 409 )
			);
		}

		$protected_err = self::check_protected_blog_write( $owner_blog_id );
		if ( is_wp_error( $protected_err ) ) {
			return $protected_err;
		}

		$before       = WP_Domain_Mapping_Dual_Host::get_site_hosts( $owner_blog_id );
		$was_primary  = ! empty( $existing->active );
		$promote_next = ! empty( $input['promote_fallback_alias'] );
		$remaining    = array_values(
			array_filter(
				$before['mapped_domains'],
				static function ( $m ) use ( $domain ) {
					return $m['domain'] !== $domain;
				}
			)
		);

		$fallback_host = $before['original_domain'];
		if ( ! $was_primary && null !== $before['primary_domain'] ) {
			$fallback_host = $before['primary_domain'];
		} elseif ( $was_primary && $promote_next && ! empty( $remaining ) ) {
			$fallback_host = $remaining[0]['domain'];
		}

		$fallback_url = 'https://' . $fallback_host . ( '/' !== $before['original_path'] && $fallback_host === $before['original_domain'] ? rtrim( $before['original_path'], '/' ) : '' );

		$summary = array(
			'action'                 => 'unbind_domain',
			'blog_id'                => $owner_blog_id,
			'domain'                 => $domain,
			'was_primary'            => $was_primary,
			'promote_fallback_alias' => $promote_next,
			'fallback_public_host'   => $fallback_host,
			'fallback_url'           => $fallback_url,
			'remaining_aliases'      => count( $remaining ),
		);

		$gate = self::confirm_gate( 'wpmu/unbind-domain', $input, $summary );
		if ( true !== $gate ) {
			return $gate;
		}

		$deleted = dm_delete_domain( $domain );
		if ( ! $deleted ) {
			return new WP_Error( 'wpmu_unbind_failed', __( '删除映射域名记录失败。', 'wp-domain-mapping' ), array( 'status' => 500 ) );
		}

		if ( $was_primary && $promote_next && ! empty( $remaining ) ) {
			dm_update_domain( $remaining[0]['domain'], $owner_blog_id, 1 );
		}

		if ( function_exists( 'clean_blog_cache' ) ) {
			clean_blog_cache( $owner_blog_id );
		}
		dm_clear_domain_cache( $owner_blog_id );

		$after = WP_Domain_Mapping_Dual_Host::get_site_hosts( $owner_blog_id );

		return array(
			'status'             => 'completed',
			'dry_run'            => false,
			'blog_id'            => $owner_blog_id,
			'unbound_domain'     => $domain,
			'was_primary'        => $was_primary,
			'active_public_host' => $after['public_host'],
			'original_domain'    => $after['original_domain'],
			'fallback_url'       => $fallback_url,
			'mapped_domains'     => $after['mapped_domains'],
		);
	}

	/**
	 * Executes wpmu/batch-rewrite-urls (confirm-gated write, default dry_run: true).
	 *
	 * @param array $input Batch rewrite parameters.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_batch_rewrite_urls( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$preview = WP_Domain_Mapping_URL_Rewriter::rewrite( array_merge( $input, array( 'dry_run' => true ) ) );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		$summary = array(
			'action'         => 'batch_rewrite_urls',
			'total_scanned'  => $preview['total_scanned'],
			'matched_count'  => $preview['matched_count'],
			'conflict_count' => $preview['conflict_count'],
			'diffs'          => $preview['diffs'],
			'conflicts'      => $preview['conflicts'],
		);

		$gate = self::confirm_gate( 'wpmu/batch-rewrite-urls', $input, $summary );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		if ( is_array( $gate ) ) {
			$gate['matched_count']  = $preview['matched_count'];
			$gate['conflict_count'] = $preview['conflict_count'];
			$gate['diffs']          = $preview['diffs'];
			$gate['conflicts']      = $preview['conflicts'];
			return $gate;
		}

		$executed = WP_Domain_Mapping_URL_Rewriter::rewrite( array_merge( $input, array( 'dry_run' => false ) ) );
		if ( is_wp_error( $executed ) ) {
			return $executed;
		}

		$executed['status'] = 'completed';

		return $executed;
	}

	/**
	 * Queries network blogs via get_sites() or direct $wpdb->blogs lookup.
	 *
	 * @param int $blog_id Specific blog ID or 0 for all.
	 * @return object[]
	 */
	/** Single-site or bounded lookup helper retained for bind/unbind handlers. */
	private static function query_network_blogs( int $blog_id = 0 ): array {
		return self::query_network_blogs_paged( $blog_id, 1, 200, false )['sites'];
	}

	/** SQL LIMIT/OFFSET paginated blog lookup (never get_sites(['number'=>0])). */
	private static function query_network_blogs_paged( int $blog_id, int $page, int $per_page, bool $only_mapped ): array {
		global $wpdb;

		$offset = ( $page - 1 ) * $per_page;
		if ( $blog_id > 0 ) {
			$site = function_exists( 'get_site' ) ? get_site( $blog_id ) : null;
			if ( ! is_object( $site ) && is_object( $wpdb ) && ! empty( $wpdb->blogs ) ) {
				$site = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->blogs} WHERE blog_id = %d LIMIT 1", $blog_id ) );
			}
			if ( ! is_object( $site ) ) {
				return array( 'sites' => array(), 'total' => 0 );
			}
			if ( $only_mapped && empty( dm_get_domains_by_blog_id( $blog_id ) ) ) {
				return array( 'sites' => array(), 'total' => 0 );
			}
			return array( 'sites' => array( $site ), 'total' => 1 );
		}

		if ( $only_mapped ) {
			if ( ! dm_table_exists( 'domains' ) ) {
				return array( 'sites' => array(), 'total' => 0 );
			}
			$tables = dm_get_table_names();
			$total  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT blog_id) FROM {$tables['domains']}" );
			if ( $total <= 0 ) {
				return array( 'sites' => array(), 'total' => 0 );
			}
			$bids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT blog_id FROM {$tables['domains']} ORDER BY blog_id ASC LIMIT %d OFFSET %d", $per_page, $offset ) );
			$bids = array_values( array_filter( array_map( 'intval', (array) $bids ), static fn( int $id ): bool => $id > 0 ) );
			if ( empty( $bids ) ) {
				return array( 'sites' => array(), 'total' => $total );
			}
			$sites = array();
			foreach ( $bids as $bid ) {
				$s = function_exists( 'get_site' ) ? get_site( $bid ) : null;
				if ( ! is_object( $s ) && is_object( $wpdb ) && ! empty( $wpdb->blogs ) ) {
					$s = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->blogs} WHERE blog_id = %d LIMIT 1", $bid ) );
				}
				if ( is_object( $s ) ) {
					$sites[] = $s;
				}
			}
			return array( 'sites' => $sites, 'total' => $total );
		}

		if ( function_exists( 'get_sites' ) ) {
			$total_raw = get_sites( array( 'count' => true, 'update_site_cache' => false, 'update_site_meta_cache' => false ) );
			$total     = is_numeric( $total_raw ) ? (int) $total_raw : count( (array) $total_raw );
			$sites     = get_sites( array( 'number' => $per_page, 'offset' => $offset, 'update_site_cache' => false, 'update_site_meta_cache' => false ) );
			return array( 'sites' => is_array( $sites ) ? $sites : array(), 'total' => $total );
		}
		if ( is_object( $wpdb ) && ! empty( $wpdb->blogs ) ) {
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->blogs}" );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->blogs} ORDER BY blog_id ASC LIMIT %d OFFSET %d", $per_page, $offset ) );
			return array( 'sites' => is_array( $rows ) ? $rows : array(), 'total' => $total );
		}
		return array( 'sites' => array(), 'total' => 0 );
	}

	/** Batch-loads mapped domains for a bounded page of blog IDs using WHERE blog_id IN (...). */
	private static function prefetch_domains_for_blogs( array $blog_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $blog_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( empty( $ids ) || ! dm_table_exists( 'domains' ) ) {
			return array();
		}
		$tables       = dm_get_table_names();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT blog_id, domain, active FROM {$tables['domains']} WHERE blog_id IN ({$placeholders}) ORDER BY active DESC, domain ASC",
				...$ids
			)
		);
		$map = array();
		foreach ( (array) $rows as $r ) {
			$bid = (int) ( $r->blog_id ?? 0 );
			if ( $bid > 0 ) {
				$map[ $bid ][] = array(
					'domain'     => (string) $r->domain,
					'active'     => (int) $r->active,
					'is_primary' => ! empty( $r->active ),
				);
			}
		}
		return $map;
	}

	/**
	 * Maps blog bitflags into a readable status label.
	 *
	 * @param object $site Blog record.
	 * @return string
	 */
	private static function resolve_blog_status_label( $site ) {
		if ( ! empty( $site->deleted ) ) { return 'deleted'; }
		if ( ! empty( $site->spam ) ) { return 'spam'; }
		return ! empty( $site->archived ) ? 'archived' : 'active';
	}
}
