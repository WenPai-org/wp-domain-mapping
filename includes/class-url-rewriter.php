<?php
/**
 * Pure batch multisite domain suffix and protocol URL rewriter with mandatory
 * dry-run previews and restorable pre-write snapshots.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-url-rewriter-snapshots.php';

/**
 * Multisite batch URL rewriter and snapshot rollback service.
 */
class WP_Domain_Mapping_URL_Rewriter {

	use WP_Domain_Mapping_URL_Rewriter_Snapshots_Trait;

	/** Site option storing restorable batch rewrite snapshots (ring buffer). */
	const SNAPSHOTS_OPTION = 'dm_url_rewrite_snapshots';

	/** Maximum snapshots retained in wp_sitemeta. */
	const MAX_SNAPSHOTS = 20;

	/** Allowed protocol migration strategies. */
	const ALLOWED_SCHEMES = array( 'preserve', 'https', 'http' );

	/**
	 * Evaluates dot-boundary suffix match and computes the replacement domain.
	 *
	 * @param string $domain             Existing lowercase domain.
	 * @param string $old_suffix         Old domain suffix (empty when protocol-only).
	 * @param string $new_suffix         New domain suffix.
	 * @param bool   $include_subdomains Whether to match subdomains like sub.old.com.
	 * @return array{matched:bool,new_domain:string}
	 */
	public static function match_and_replace_domain( $domain, $old_suffix, $new_suffix, $include_subdomains = true ) {
		$domain     = strtolower( trim( (string) $domain ) );
		$old_suffix = strtolower( trim( (string) $old_suffix, '. ' ) );
		$new_suffix = strtolower( trim( (string) $new_suffix, '. ' ) );

		if ( '' === $old_suffix || '' === $new_suffix ) {
			return array(
				'matched'    => false,
				'new_domain' => $domain,
			);
		}

		if ( $domain === $old_suffix ) {
			return array(
				'matched'    => true,
				'new_domain' => $new_suffix,
			);
		}

		if ( $include_subdomains && strlen( $domain ) > strlen( $old_suffix ) ) {
			$tail = substr( $domain, -strlen( $old_suffix ) );
			$head = substr( $domain, 0, -strlen( $old_suffix ) );
			if ( $tail === $old_suffix && '.' === substr( $head, -1 ) ) {
				return array(
					'matched'    => true,
					'new_domain' => $head . $new_suffix,
				);
			}
		}

		return array(
			'matched'    => false,
			'new_domain' => $domain,
		);
	}

	/**
	 * Previews (dry_run: true, default) or executes (dry_run: false) a batch URL rewrite.
	 *
	 * When dry_run === false, records a restorable snapshot before saving any
	 * changes to wp_blogs, site options, or wp_domain_mapping.
	 *
	 * @param array $args Rewrite parameters.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function rewrite( array $args ) {
		$dry_run                = ! array_key_exists( 'dry_run', $args ) || false !== $args['dry_run'];
		$old_suffix             = isset( $args['old_suffix'] ) ? strtolower( trim( (string) $args['old_suffix'], '. ' ) ) : '';
		$new_suffix             = isset( $args['new_suffix'] ) ? strtolower( trim( (string) $args['new_suffix'], '. ' ) ) : '';
		$target_scheme          = isset( $args['target_scheme'] ) ? strtolower( trim( (string) $args['target_scheme'] ) ) : 'preserve';
		$include_subdomains     = array_key_exists( 'include_subdomains', $args ) ? (bool) $args['include_subdomains'] : true;
		$include_main_site      = ! empty( $args['include_main_site'] );
		$rewrite_mapped_domains = array_key_exists( 'rewrite_mapped_domains', $args ) ? (bool) $args['rewrite_mapped_domains'] : true;
		$rewrite_content        = ! empty( $args['rewrite_content'] );
		$filter_blog_ids        = self::sanitize_blog_ids( $args['blog_ids'] ?? array() );

		if ( ! in_array( $target_scheme, self::ALLOWED_SCHEMES, true ) ) {
			return new WP_Error( 'dm_invalid_target_scheme', __( '目标协议仅支持保持原协议、HTTPS 或 HTTP。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
		}

		$has_suffix_change = ( '' !== $old_suffix || '' !== $new_suffix );
		if ( $has_suffix_change ) {
			if ( '' === $old_suffix || '' === $new_suffix ) {
				return new WP_Error( 'dm_incomplete_suffix', __( '替换域名后缀时请同时填写原域名后缀和目标域名后缀。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
			}
			$old_check = WP_Domain_Mapping_Checker::validate_bindable_host( $old_suffix );
			$new_check = WP_Domain_Mapping_Checker::validate_bindable_host( $new_suffix );
			if ( ! $old_check['valid'] || ! $new_check['valid'] ) {
				$errs = array_merge( $old_check['errors'], $new_check['errors'] );
				return new WP_Error( 'dm_invalid_suffix', implode( ' ', $errs ), array( 'status' => 400 ) );
			}
			$old_suffix = $old_check['domain'];
			$new_suffix = $new_check['domain'];
		}

		if ( ( ! $has_suffix_change || $old_suffix === $new_suffix ) && 'preserve' === $target_scheme ) {
			return new WP_Error( 'dm_noop_rewrite', __( '未指定有效的域名后缀变更或协议变更。', 'wp-domain-mapping' ), array( 'status' => 400 ) );
		}

		$main_site_id    = function_exists( 'get_main_site_id' ) ? max( 1, (int) get_main_site_id() ) : 1;
		$protected_blogs = self::get_protected_blogs();

		if ( $include_main_site && in_array( $main_site_id, $protected_blogs, true ) ) {
			return new WP_Error(
				'wpbee_connect_protected_blog',
				sprintf( __( '主站点 #%d 处于受保护锁定状态，禁止批量改写 URL。', 'wp-domain-mapping' ), $main_site_id ),
				array( 'status' => 403, 'blog_id' => $main_site_id )
			);
		}
		foreach ( $filter_blog_ids as $fid ) {
			if ( in_array( $fid, $protected_blogs, true ) ) {
				return new WP_Error(
					'wpbee_connect_protected_blog',
					sprintf( __( '站点 #%d 处于受保护锁定状态，禁止批量改写 URL。', 'wp-domain-mapping' ), $fid ),
					array( 'status' => 403, 'blog_id' => $fid )
				);
			}
		}

		$sites = self::collect_network_sites();
		$plan  = self::build_rewrite_plan(
			$sites,
			array(
				'old_suffix'             => $old_suffix,
				'new_suffix'             => $new_suffix,
				'has_suffix_change'      => $has_suffix_change && ( $old_suffix !== $new_suffix ),
				'target_scheme'          => $target_scheme,
				'include_subdomains'     => $include_subdomains,
				'include_main_site'      => $include_main_site,
				'main_site_id'           => $main_site_id,
				'protected_blogs'        => $protected_blogs,
				'filter_blog_ids'        => $filter_blog_ids,
				'rewrite_mapped_domains' => $rewrite_mapped_domains,
			)
		);

		if ( $dry_run || empty( $plan['diffs'] ) ) {
			return array(
				'dry_run'        => $dry_run,
				'executed'       => false,
				'snapshot_id'    => null,
				'total_scanned'  => count( $sites ),
				'matched_count'  => count( $plan['diffs'] ),
				'updated_count'  => 0,
				'conflict_count' => count( $plan['conflicts'] ),
				'diffs'          => $plan['diffs'],
				'conflicts'      => $plan['conflicts'],
			);
		}

		$snapshot = self::create_snapshot(
			$plan['snapshots'],
			array(
				'old_suffix'             => $old_suffix,
				'new_suffix'             => $new_suffix,
				'target_scheme'          => $target_scheme,
				'include_subdomains'     => $include_subdomains,
				'include_main_site'      => $include_main_site,
				'rewrite_mapped_domains' => $rewrite_mapped_domains,
				'rewrite_content'        => $rewrite_content,
			)
		);

		$updated_count = 0;
		$errors        = array();
		foreach ( $plan['diffs'] as $diff ) {
			$applied = self::apply_site_diff( $diff, $rewrite_mapped_domains, $rewrite_content );
			if ( is_wp_error( $applied ) ) {
				$errors[] = array(
					'blog_id' => $diff['blog_id'],
					'error'   => $applied->get_error_message(),
				);
				continue;
			}
			$updated_count++;
		}

		return array(
			'dry_run'        => false,
			'executed'       => true,
			'snapshot_id'    => $snapshot['snapshot_id'],
			'snapshot'       => array(
				'snapshot_id' => $snapshot['snapshot_id'],
				'created_at'  => $snapshot['created_at'],
				'site_count'  => count( $snapshot['items'] ),
			),
			'total_scanned'  => count( $sites ),
			'matched_count'  => count( $plan['diffs'] ),
			'updated_count'  => $updated_count,
			'conflict_count' => count( $plan['conflicts'] ),
			'diffs'          => $plan['diffs'],
			'conflicts'      => $plan['conflicts'],
			'errors'         => $errors,
		);
	}

	/**
	 * Builds per-site diffs, conflict checks, and pre-write snapshot records.
	 *
	 * @param array $sites All network site records.
	 * @param array $cfg   Normalized rewrite options.
	 * @return array{diffs:array,conflicts:array,snapshots:array}
	 */
	private static function build_rewrite_plan( array $sites, array $cfg ) {
		$diffs         = array();
		$conflicts     = array();
		$snapshots     = array();
		$existing_keys  = array();
		$planned_keys   = array();
		$planned_mapped = array();

		foreach ( $sites as $s ) {
			$existing_keys[ strtolower( $s['domain'] ) . '|' . $s['path'] ] = (int) $s['blog_id'];
		}

		foreach ( $sites as $site ) {
			$blog_id = (int) $site['blog_id'];
			$is_main = ( $blog_id === $cfg['main_site_id'] );

			if ( ( $is_main && ! $cfg['include_main_site'] ) || in_array( $blog_id, $cfg['protected_blogs'], true ) ) {
				continue;
			}
			if ( ! empty( $cfg['filter_blog_ids'] ) && ! in_array( $blog_id, $cfg['filter_blog_ids'], true ) ) {
				continue;
			}

			$new_domain     = $site['domain'];
			$domain_matched = false;
			if ( $cfg['has_suffix_change'] ) {
				$match = self::match_and_replace_domain( $site['domain'], $cfg['old_suffix'], $cfg['new_suffix'], $cfg['include_subdomains'] );
				if ( $match['matched'] ) {
					$new_domain     = $match['new_domain'];
					$domain_matched = true;
				}
			}

			$mapped_diff = array();
			if ( $cfg['rewrite_mapped_domains'] && $cfg['has_suffix_change'] ) {
				foreach ( $site['mapped_domains'] as $mrow ) {
					$mm = self::match_and_replace_domain( $mrow['domain'], $cfg['old_suffix'], $cfg['new_suffix'], $cfg['include_subdomains'] );
					if ( $mm['matched'] && $mm['new_domain'] !== $mrow['domain'] ) {
						$mapped_diff[] = array(
							'old_domain' => $mrow['domain'],
							'new_domain' => $mm['new_domain'],
							'active'     => $mrow['active'],
						);
					}
				}
			}

			if ( $cfg['has_suffix_change'] && ! $domain_matched && empty( $mapped_diff ) ) {
				continue;
			}

			$effective_scheme = ( ! $cfg['has_suffix_change'] || $domain_matched ) ? $cfg['target_scheme'] : 'preserve';
			$new_siteurl      = self::rewrite_single_url( $site['siteurl'], $site['domain'], $new_domain, $effective_scheme );
			$new_home         = self::rewrite_single_url( $site['home'], $site['domain'], $new_domain, $effective_scheme );

			if ( $new_domain === $site['domain'] && $new_siteurl === $site['siteurl'] && $new_home === $site['home'] && empty( $mapped_diff ) ) {
				continue;
			}

			$host_valid = WP_Domain_Mapping_Checker::validate_bindable_host( $new_domain );
			if ( ! $host_valid['valid'] ) {
				$conflicts[] = array(
					'blog_id'       => $blog_id,
					'site_name'     => $site['site_name'],
					'target_domain' => $new_domain,
					'reason'        => 'invalid_target_domain',
				);
				continue;
			}

			$target_key = $new_domain . '|' . $site['path'];
			$owner_id   = $existing_keys[ $target_key ] ?? ( $planned_keys[ $target_key ] ?? 0 );
			if ( $owner_id > 0 && $owner_id !== $blog_id ) {
				$conflicts[] = array(
					'blog_id'       => $blog_id,
					'site_name'     => $site['site_name'],
					'target_domain' => $new_domain,
					'conflict_with' => $owner_id,
					'reason'        => 'blog_domain_path_conflict',
				);
				continue;
			}

			$mapped_conflict = false;
			foreach ( $mapped_diff as $md ) {
				$mc           = WP_Domain_Mapping_Checker::check_conflict( $md['new_domain'], $blog_id );
				$batch_owner  = $planned_mapped[ $md['new_domain'] ] ?? 0;
				if ( $mc['has_conflict'] || ( $batch_owner > 0 && $batch_owner !== $blog_id ) ) {
					$conflicts[]     = array(
						'blog_id'       => $blog_id,
						'site_name'     => $site['site_name'],
						'target_domain' => $md['new_domain'],
						'conflict_with' => $mc['has_conflict'] ? $mc['owner_blog_id'] : $batch_owner,
						'reason'        => 'mapped_domain_conflict',
					);
					$mapped_conflict = true;
					break;
				}
			}
			if ( $mapped_conflict ) {
				continue;
			}

			$planned_keys[ $target_key ] = $blog_id;
			foreach ( $mapped_diff as $md ) {
				$planned_mapped[ $md['new_domain'] ] = $blog_id;
			}

			$diffs[] = array(
				'blog_id'             => $blog_id,
				'site_name'           => $site['site_name'],
				'is_main_site'        => $is_main,
				'path'                => $site['path'],
				'old_domain'          => $site['domain'],
				'new_domain'          => $new_domain,
				'old_siteurl'         => $site['siteurl'],
				'new_siteurl'         => $new_siteurl,
				'old_home'            => $site['home'],
				'new_home'            => $new_home,
				'mapped_domains_diff' => $mapped_diff,
			);

			$snapshots[] = array(
				'blog_id'        => $blog_id,
				'domain'         => $site['domain'],
				'path'           => $site['path'],
				'siteurl'        => $site['siteurl'],
				'home'           => $site['home'],
				'mapped_domains' => $site['mapped_domains'],
			);
		}

		return array(
			'diffs'     => $diffs,
			'conflicts' => $conflicts,
			'snapshots' => $snapshots,
		);
	}

	/**
	 * Applies a single planned site diff to wp_blogs, options, and mapped domains.
	 *
	 * @param array $diff                   Planned site diff entry.
	 * @param bool  $rewrite_mapped_domains Whether to update wp_domain_mapping rows.
	 * @param bool  $rewrite_content        Whether to run post/option content replacement.
	 * @return true|WP_Error
	 */
	private static function apply_site_diff( array $diff, $rewrite_mapped_domains, $rewrite_content ) {
		global $wpdb;

		$blog_id = (int) $diff['blog_id'];
		if ( is_object( $wpdb ) && ! empty( $wpdb->blogs ) && $diff['new_domain'] !== $diff['old_domain'] ) {
			$ok = $wpdb->update(
				$wpdb->blogs,
				array(
					'domain'       => $diff['new_domain'],
					'path'         => $diff['path'],
					'last_updated' => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'blog_id' => $blog_id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
			if ( false === $ok ) {
				return new WP_Error( 'dm_blog_update_failed', sprintf( __( '更新站点 #%d 的数据库记录失败。', 'wp-domain-mapping' ), $blog_id ) );
			}
		}

		self::write_blog_url_options( $blog_id, $diff['new_home'], $diff['new_siteurl'] );

		$stale_domains = array( $diff['old_domain'], $diff['new_domain'] );
		if ( $rewrite_mapped_domains && ! empty( $diff['mapped_domains_diff'] ) && is_object( $wpdb ) && ( ! function_exists( 'dm_table_exists' ) || dm_table_exists( 'domains' ) ) ) {
			$tables = dm_get_table_names();
			foreach ( $diff['mapped_domains_diff'] as $md ) {
				$stale_domains[] = (string) $md['old_domain'];
				$stale_domains[] = (string) $md['new_domain'];
				$wpdb->update(
					$tables['domains'],
					array( 'domain' => $md['new_domain'] ),
					array( 'blog_id' => $blog_id, 'domain' => $md['old_domain'] ),
					array( '%s' ),
					array( '%d', '%s' )
				);
			}
		}

		if ( $rewrite_content && $diff['old_home'] !== $diff['new_home'] && is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ) {
			$prefix = $wpdb->get_blog_prefix( $blog_id );
			$like   = '%' . ( method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $diff['old_home'] ) : addcslashes( $diff['old_home'], '_%\\' ) ) . '%';
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$prefix}posts SET post_content = REPLACE(post_content, %s, %s) WHERE post_content LIKE %s",
					$diff['old_home'],
					$diff['new_home'],
					$like
				)
			);
		}

		self::flush_site_caches( $blog_id, $stale_domains );
		dm_log_action( 'batch_rewrite', $diff['new_domain'], $blog_id );

		return true;
	}

	/**
	 * Rewrites host and scheme inside a single blog option URL.
	 *
	 * @param string $url           Existing option URL.
	 * @param string $old_domain    Blog old domain.
	 * @param string $new_domain    Blog new domain.
	 * @param string $target_scheme Scheme strategy ('preserve', 'https', 'http').
	 * @return string
	 */
	private static function rewrite_single_url( $url, $old_domain, $new_domain, $target_scheme ) {
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			$scheme = ( 'preserve' === $target_scheme ) ? 'https' : $target_scheme;
			return $scheme . '://' . $new_domain;
		}
		$scheme = ( 'preserve' === $target_scheme )
			? ( isset( $parsed['scheme'] ) ? strtolower( $parsed['scheme'] ) : 'http' )
			: $target_scheme;
		$host   = ( strtolower( $parsed['host'] ) === strtolower( $old_domain ) ) ? $new_domain : strtolower( $parsed['host'] );
		$port   = isset( $parsed['port'] ) ? ':' . (int) $parsed['port'] : '';
		$path   = isset( $parsed['path'] ) ? rtrim( $parsed['path'], '/' ) : '';

		return $scheme . '://' . $host . $port . $path;
	}
}
