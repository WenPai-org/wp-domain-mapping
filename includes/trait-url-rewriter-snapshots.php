<?php
/**
 * Snapshot storage, rollback, and site inventory helpers for WP_Domain_Mapping_URL_Rewriter.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_URL_Rewriter_Snapshots_Trait {

	/**
	 * Lists stored batch URL rewrite snapshots (newest first).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_snapshots() {
		$all = function_exists( 'get_site_option' ) ? get_site_option( self::SNAPSHOTS_OPTION, array() ) : array();
		return is_array( $all ) ? array_values( $all ) : array();
	}

	/**
	 * Retrieves a single stored snapshot by ID.
	 *
	 * @param string $snapshot_id Snapshot identifier.
	 * @return array<string, mixed>|null
	 */
	public static function get_snapshot( $snapshot_id ) {
		foreach ( self::get_snapshots() as $snap ) {
			if ( is_array( $snap ) && ( $snap['snapshot_id'] ?? '' ) === (string) $snapshot_id ) {
				return $snap;
			}
		}
		return null;
	}

	/**
	 * Restores affected blogs and mapped domains back to a saved snapshot state.
	 *
	 * @param string $snapshot_id Snapshot identifier.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function restore_snapshot( $snapshot_id ) {
		global $wpdb;

		$snapshot = self::get_snapshot( $snapshot_id );
		if ( null === $snapshot || empty( $snapshot['items'] ) || ! is_array( $snapshot['items'] ) ) {
			return new WP_Error( 'dm_snapshot_not_found', __( '找不到指定的回滚快照。', 'wp-domain-mapping' ), array( 'status' => 404 ) );
		}

		$tables   = dm_get_table_names();
		$restored = 0;

		foreach ( $snapshot['items'] as $item ) {
			$blog_id = (int) ( $item['blog_id'] ?? 0 );
			if ( $blog_id <= 0 ) {
				continue;
			}

			if ( is_object( $wpdb ) && ! empty( $wpdb->blogs ) ) {
				$wpdb->update(
					$wpdb->blogs,
					array(
						'domain'       => (string) $item['domain'],
						'path'         => (string) $item['path'],
						'last_updated' => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
					),
					array( 'blog_id' => $blog_id ),
					array( '%s', '%s', '%s' ),
					array( '%d' )
				);
			}

			self::write_blog_url_options( $blog_id, (string) $item['home'], (string) $item['siteurl'] );

			$stale_domains = array( (string) $item['domain'] );
			if ( isset( $item['mapped_domains'] ) && is_array( $item['mapped_domains'] ) && is_object( $wpdb ) && ( ! function_exists( 'dm_table_exists' ) || dm_table_exists( 'domains' ) ) ) {
				foreach ( (array) dm_get_domains_by_blog_id( $blog_id ) as $cur_row ) {
					if ( is_object( $cur_row ) && ! empty( $cur_row->domain ) ) {
						$stale_domains[] = (string) $cur_row->domain;
					}
				}
				$wpdb->delete( $tables['domains'], array( 'blog_id' => $blog_id ), array( '%d' ) );
				foreach ( $item['mapped_domains'] as $mrow ) {
					if ( ! empty( $mrow['domain'] ) ) {
						$stale_domains[] = (string) $mrow['domain'];
						$wpdb->insert(
							$tables['domains'],
							array(
								'blog_id' => $blog_id,
								'domain'  => (string) $mrow['domain'],
								'active'  => ! empty( $mrow['active'] ) ? 1 : 0,
							),
							array( '%d', '%s', '%d' )
						);
					}
				}
			}

			self::flush_site_caches( $blog_id, $stale_domains );
			dm_log_action( 'rollback_rewrite', (string) $item['domain'], $blog_id );
			$restored++;
		}

		return array(
			'restored'       => true,
			'snapshot_id'    => (string) $snapshot_id,
			'restored_count' => $restored,
		);
	}

	/**
	 * Performs serialization-safe recursive string replacement on PHP values or serialized payloads.
	 *
	 * @param mixed  $data Raw or serialized option/meta value.
	 * @param string $from Substring to replace.
	 * @param string $to   Replacement substring.
	 * @return mixed
	 */
	public static function replace_serialized_safe( $data, $from, $to ) {
		if ( '' === $from || $from === $to ) {
			return $data;
		}
		if ( is_string( $data ) ) {
			if ( function_exists( 'is_serialized' ) && is_serialized( $data ) ) {
				$unserialized = @unserialize( $data, array( 'allowed_classes' => false ) );
				if ( false !== $unserialized || 'b:0;' === $data ) {
					$replaced = self::replace_serialized_safe( $unserialized, $from, $to );
					return serialize( $replaced );
				}
			}
			return str_replace( $from, $to, $data );
		}
		if ( is_array( $data ) ) {
			$out = array();
			foreach ( $data as $k => $v ) {
				$new_k         = is_string( $k ) ? str_replace( $from, $to, $k ) : $k;
				$out[ $new_k ] = self::replace_serialized_safe( $v, $from, $to );
			}
			return $out;
		}
		return $data;
	}

	/**
	 * Returns protected blog IDs from WPBee Connect or wpbee_connect_protected_blogs site option.
	 *
	 * @return int[]
	 */
	public static function get_protected_blogs() {
		if ( class_exists( 'WPBEE_Connect_Multisite' ) && method_exists( 'WPBEE_Connect_Multisite', 'protected_blogs' ) ) {
			return array_map( 'intval', (array) WPBEE_Connect_Multisite::protected_blogs() );
		}
		$raw = function_exists( 'get_site_option' ) ? get_site_option( 'wpbee_connect_protected_blogs', false ) : false;
		if ( false === $raw ) {
			return array();
		}
		return self::sanitize_blog_ids( $raw );
	}

	/**
	 * Persists a pre-write snapshot in wp_sitemeta (capped to MAX_SNAPSHOTS).
	 *
	 * @param array $items  Per-blog snapshot records.
	 * @param array $params Rewrite parameters metadata.
	 * @return array<string, mixed>
	 */
	private static function create_snapshot( array $items, array $params ) {
		$rand        = function_exists( 'wp_generate_password' ) ? strtolower( wp_generate_password( 8, false, false ) ) : substr( md5( uniqid( '', true ) ), 0, 8 );
		$snapshot_id = 'dm_snap_' . gmdate( 'Ymd_His' ) . '_' . preg_replace( '/[^a-z0-9]/', '', $rand );
		$entry       = array(
			'snapshot_id' => $snapshot_id,
			'created_at'  => gmdate( 'c' ),
			'created_by'  => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'params'      => $params,
			'items'       => $items,
		);

		$existing = self::get_snapshots();
		array_unshift( $existing, $entry );
		if ( count( $existing ) > self::MAX_SNAPSHOTS ) {
			$existing = array_slice( $existing, 0, self::MAX_SNAPSHOTS );
		}
		update_site_option( self::SNAPSHOTS_OPTION, $existing );

		return $entry;
	}

	/**
	 * Collects all network sites with their domain, path, home, siteurl, and mapped domains.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function collect_network_sites() {
		global $wpdb;

		$raw_sites = array();
		if ( function_exists( 'get_sites' ) ) {
			$batch_size = 200;
			$offset     = 0;
			do {
				$slice = get_sites( array( 'number' => $batch_size, 'offset' => $offset, 'update_site_cache' => false, 'update_site_meta_cache' => false ) );
				if ( ! is_array( $slice ) || empty( $slice ) ) {
					break;
				}
				$raw_sites = array_merge( $raw_sites, $slice );
				$offset   += $batch_size;
			} while ( count( $slice ) === $batch_size );
		} elseif ( is_object( $wpdb ) && ! empty( $wpdb->blogs ) ) {
			$raw_sites = $wpdb->get_results( "SELECT blog_id, domain, path, archived, deleted, spam FROM {$wpdb->blogs} ORDER BY blog_id ASC" );
		}

		$out = array();
		foreach ( (array) $raw_sites as $site ) {
			if ( ! is_object( $site ) || empty( $site->blog_id ) || ! empty( $site->deleted ) ) {
				continue;
			}
			$bid     = (int) $site->blog_id;
			$domain  = strtolower( (string) $site->domain );
			$path    = isset( $site->path ) && '' !== (string) $site->path ? (string) $site->path : '/';
			$default = 'http://' . $domain . rtrim( $path, '/' );
			$siteurl = function_exists( 'get_blog_option' ) ? (string) get_blog_option( $bid, 'siteurl', $default ) : $default;
			$home    = function_exists( 'get_blog_option' ) ? (string) get_blog_option( $bid, 'home', $siteurl ) : $siteurl;
			$name    = function_exists( 'get_blog_option' ) ? (string) get_blog_option( $bid, 'blogname', 'Site #' . $bid ) : ( 'Site #' . $bid );

			$mapped = array();
			foreach ( (array) dm_get_domains_by_blog_id( $bid ) as $row ) {
				if ( is_object( $row ) && ! empty( $row->domain ) ) {
					$mapped[] = array(
						'domain' => strtolower( (string) $row->domain ),
						'active' => ! empty( $row->active ) ? 1 : 0,
					);
				}
			}

			$out[] = array(
				'blog_id'        => $bid,
				'site_name'      => $name,
				'domain'         => $domain,
				'path'           => $path,
				'siteurl'        => untrailingslashit( '' !== $siteurl ? $siteurl : $default ),
				'home'           => untrailingslashit( '' !== $home ? $home : $default ),
				'mapped_domains' => $mapped,
			);
		}

		return $out;
	}

	/**
	 * Writes home and siteurl options for a target blog safely.
	 *
	 * @param int    $blog_id Blog ID.
	 * @param string $home    New home URL.
	 * @param string $siteurl New siteurl.
	 * @return void
	 */
	private static function write_blog_url_options( $blog_id, $home, $siteurl ) {
		if ( function_exists( 'update_blog_option' ) ) {
			update_blog_option( $blog_id, 'home', $home );
			update_blog_option( $blog_id, 'siteurl', $siteurl );
			return;
		}
		if ( function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
			switch_to_blog( $blog_id );
			try {
				update_option( 'home', $home );
				update_option( 'siteurl', $siteurl );
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Flushes WordPress blog caches and domain mapping caches for a site.
	 *
	 * @param int $blog_id Blog ID.
	 * @return void
	 */
	private static function flush_site_caches( $blog_id, array $extra_domains = array() ) {
		if ( function_exists( 'clean_blog_cache' ) ) {
			clean_blog_cache( $blog_id );
		}
		dm_clear_domain_cache( $blog_id, $extra_domains );
	}

	/**
	 * Sanitizes an array or comma-separated list of positive blog IDs.
	 *
	 * @param mixed $raw Raw blog IDs.
	 * @return int[]
	 */
	private static function sanitize_blog_ids( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,]+/', trim( $raw ) );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $id ) {
			$val = absint( $id );
			if ( $val > 0 ) {
				$out[ $val ] = $val;
			}
		}
		return array_values( $out );
	}
}
