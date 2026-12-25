<?php
/**
 * Multisite Dashboard widget integration for WP Domain Mapping.
 *
 * Contributes a calm Network Admin domain & SSL monitoring card and a
 * Subsite mapped-domain status card via `wpmu_dashboard_register_widgets`.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_Domain_Mapping_Dashboard_Widgets {

	public static function register_hooks(): void {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'wpmu_dashboard_register_widgets', array( __CLASS__, 'register_widgets' ) );
		}
	}

	public static function register_widgets(): void {
		$registry_class = '\\WPMU_Dashboard\\Widgets\\WidgetRegistry';
		if ( ! class_exists( $registry_class ) || ! is_callable( array( $registry_class, 'register_external_widget' ) ) ) {
			return;
		}

		call_user_func(
			array( $registry_class, 'register_external_widget' ),
			array(
				'id'              => 'wpmu_domain_mapping_overview',
				'scope'           => 'network',
				'title'           => __( '独立域名映射', 'wp-domain-mapping' ),
				'description'     => __( '查看全网独立域名解析健康、SSL 证书到期与绑定列表。', 'wp-domain-mapping' ),
				'plugin'          => 'wp-domain-mapping',
				'icon'            => 'globe',
				'column'          => 'side',
				'default_enabled' => true,
				'callback'        => array( __CLASS__, 'render_network_widget' ),
			)
		);

		call_user_func(
			array( $registry_class, 'register_external_widget' ),
			array(
				'id'              => 'wpmu_domain_mapping_subsite',
				'scope'           => 'subsite',
				'title'           => __( '当前站点域名绑定', 'wp-domain-mapping' ),
				'description'     => __( '查看本站点已绑定的主域名与附加访问域名。', 'wp-domain-mapping' ),
				'plugin'          => 'wp-domain-mapping',
				'icon'            => 'globe',
				'column'          => 'normal',
				'default_enabled' => true,
				'callback'        => array( __CLASS__, 'render_subsite_widget' ),
			)
		);
	}

	public static function render_network_widget(): void {
		global $wpdb;

		$all_rows = array();
		if ( isset( $wpdb ) && is_object( $wpdb ) && defined( 'WP_DOMAIN_MAPPING_TABLE_DOMAINS' ) ) {
			$table = $wpdb->base_prefix . WP_DOMAIN_MAPPING_TABLE_DOMAINS;
			$has   = function_exists( 'dm_table_exists' ) ? dm_table_exists( 'domains' ) : true;
			if ( $has ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = $wpdb->get_results( "SELECT blog_id, domain, active FROM `{$table}` ORDER BY active DESC, id DESC LIMIT 50" );
				if ( is_array( $rows ) ) {
					$all_rows = $rows;
				}
			}
		}

		$domains_url = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
			? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->page_url( array( 'tab' => 'domains' ) )
			: ( function_exists( 'network_admin_url' ) ? add_query_arg( array( 'page' => 'domain-mapping', 'tab' => 'domains' ), network_admin_url( 'settings.php' ) ) : '' );
		$health_url  = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
			? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->page_url( array( 'tab' => 'dns-health', 'section' => 'health' ) )
			: ( '' !== $domains_url ? add_query_arg( array( 'tab' => 'dns-health', 'section' => 'health' ), $domains_url ) : '' );

		$total = count( $all_rows );
		echo '<div class="wpmud-w-body">';

		if ( 0 === $total ) {
			echo '<div class="wpmud-w-empty">';
			echo '<span>' . esc_html__( '尚未为子站绑定独立域名，绑定后自动监测解析与证书到期。', 'wp-domain-mapping' ) . '</span>';
			if ( '' !== $domains_url ) {
				echo '<a class="wpmud-text-link" href="' . esc_url( $domains_url ) . '">' . esc_html__( '添加域名', 'wp-domain-mapping' ) . ' &rsaquo;</a>';
			}
			echo '</div>';
			echo '</div>';
			return;
		}

		$healthy_n   = 0;
		$expiring_n  = 0;
		$error_n     = 0;
		$unchecked_n = 0;
		$enriched    = array();

		foreach ( $all_rows as $row ) {
			$dom   = (string) ( $row->domain ?? '' );
			$bid   = (int) ( $row->blog_id ?? 0 );
			$prim  = 1 === (int) ( $row->active ?? 0 );
			$state = self::evaluate_domain_state( $dom );
			if ( 'ok' === $state['bucket'] ) {
				++$healthy_n;
			} elseif ( 'warn' === $state['bucket'] ) {
				++$expiring_n;
			} elseif ( 'bad' === $state['bucket'] ) {
				++$error_n;
			} else {
				++$unchecked_n;
			}
			$enriched[] = array( 'domain' => $dom, 'blog_id' => $bid, 'primary' => $prim, 'state' => $state );
		}

		usort(
			$enriched,
			static function ( array $a, array $b ): int {
				$rank = array( 'bad' => 0, 'warn' => 1, 'ok' => 2, 'mute' => 3 );
				$ra   = $rank[ $a['state']['bucket'] ] ?? 4;
				$rb   = $rank[ $b['state']['bucket'] ] ?? 4;
				return $ra !== $rb ? ( $ra <=> $rb ) : ( (int) $b['primary'] <=> (int) $a['primary'] );
			}
		);

		$parts = array();
		if ( $healthy_n > 0 ) {
			$parts[] = sprintf( __( '正常 %d', 'wp-domain-mapping' ), $healthy_n );
		}
		if ( $expiring_n > 0 ) {
			$parts[] = sprintf( __( '临期 %d', 'wp-domain-mapping' ), $expiring_n );
		}
		if ( $error_n > 0 ) {
			$parts[] = sprintf( __( '异常 %d', 'wp-domain-mapping' ), $error_n );
		}
		if ( $unchecked_n > 0 ) {
			$parts[] = sprintf( __( '待检 %d', 'wp-domain-mapping' ), $unchecked_n );
		}

		// Quiet slim 4px segmented bar + single-line count caption.
		echo '<div class="wpmud-w-segwrap">';
		echo '<div class="wpmud-w-seghead"><span>' . esc_html( implode( ' · ', $parts ) ) . '</span><span>' . esc_html( sprintf( __( '共 %d 个域名', 'wp-domain-mapping' ), $total ) ) . '</span></div>';
		echo '<div class="wpmud-w-segbar" role="img" aria-label="' . esc_attr( __( '域名健康状态分布', 'wp-domain-mapping' ) ) . '">';
		foreach ( array( array( $healthy_n, 'is-ok' ), array( $expiring_n, 'is-warn' ), array( $error_n, 'is-bad' ), array( $unchecked_n, 'is-mute' ) ) as $seg ) {
			if ( $seg[0] > 0 ) {
				$pct = round( ( $seg[0] / $total ) * 100, 1 );
				echo '<span class="wpmud-w-seg ' . esc_attr( $seg[1] ) . '" style="width:' . esc_attr( (string) $pct ) . '%"></span>';
			}
		}
		echo '</div>';
		echo '</div>';

		// Live domain rows: healthy rows use calm plain text; ONLY warning/error rows light up with an alert badge!
		echo '<ul class="wpmud-w-list">';
		foreach ( array_slice( $enriched, 0, 4 ) as $item ) {
			$bid   = (int) $item['blog_id'];
			$sname = function_exists( 'get_blog_option' ) ? trim( (string) get_blog_option( $bid, 'blogname', '' ) ) : '';
			$sub   = '' !== $sname ? $sname : sprintf( '#%d', $bid );
			if ( ! empty( $item['primary'] ) ) {
				$sub .= ' · ' . __( '主域', 'wp-domain-mapping' );
			}
			$bkt = (string) $item['state']['bucket'];
			echo '<li class="wpmud-w-row">';
			echo '<div class="wpmud-w-row-main"><span class="wpmud-w-row-title">' . esc_html( (string) $item['domain'] ) . '</span><span class="wpmud-w-row-sub">' . esc_html( $sub ) . '</span></div>';
			if ( 'warn' === $bkt || 'bad' === $bkt ) {
				$acls = 'bad' === $bkt ? ' is-bad' : '';
				echo '<span class="wpmud-w-alert' . $acls . '">' . esc_html( (string) $item['state']['label'] ) . '</span>';
			} else {
				echo '<span class="wpmud-w-row-end">' . esc_html( (string) $item['state']['label'] ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';

		if ( '' !== $domains_url ) {
			echo '<div class="wpmud-w-foot">';
			echo '<a class="wpmud-w-foot-sub" href="' . esc_url( $health_url ) . '">' . esc_html__( '健康检查', 'wp-domain-mapping' ) . '</a>';
			echo '<a class="wpmud-text-link" href="' . esc_url( $domains_url ) . '">' . esc_html__( '域名管理', 'wp-domain-mapping' ) . ' &rsaquo;</a>';
			echo '</div>';
		}
		echo '</div>';
	}

	public static function render_subsite_widget(): void {
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$rows    = ( $blog_id > 0 && function_exists( 'dm_get_domains_by_blog_id' ) ) ? dm_get_domains_by_blog_id( $blog_id ) : array();

		echo '<div class="wpmud-w-body">';
		if ( empty( $rows ) ) {
			echo '<div class="wpmud-w-empty"><span>' . esc_html__( '当前站点尚未绑定独立域名，如需启用请联系网络管理员配置。', 'wp-domain-mapping' ) . '</span></div>';
			echo '</div>';
			return;
		}

		echo '<ul class="wpmud-w-list">';
		foreach ( array_slice( (array) $rows, 0, 5 ) as $item ) {
			$dom   = (string) ( $item->domain ?? '' );
			$is_p  = 1 === (int) ( $item->active ?? 0 );
			$state = self::evaluate_domain_state( $dom );
			$badge = $is_p ? __( '主域名', 'wp-domain-mapping' ) : __( '附加域名', 'wp-domain-mapping' );
			echo '<li class="wpmud-w-row"><div class="wpmud-w-row-main"><span class="wpmud-w-row-title">' . esc_html( $dom ) . '</span><span class="wpmud-w-row-sub">' . esc_html( $badge ) . '</span></div>';
			if ( 'warn' === $state['bucket'] || 'bad' === $state['bucket'] ) {
				echo '<span class="wpmud-w-alert' . ( 'bad' === $state['bucket'] ? ' is-bad' : '' ) . '">' . esc_html( $state['label'] ) . '</span>';
			} else {
				echo '<span class="wpmud-w-row-end">' . esc_html( $state['label'] ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';
		echo '</div>';
	}

	private static function evaluate_domain_state( string $domain ): array {
		$res = function_exists( 'dm_get_health_result' ) ? dm_get_health_result( $domain ) : null;
		if ( ! is_array( $res ) ) {
			return array( 'bucket' => 'mute', 'label' => __( '待检测', 'wp-domain-mapping' ) );
		}

		$dns_ok = isset( $res['dns_status'] ) && 'success' === $res['dns_status'];
		$ssl_ok = ! empty( $res['ssl_valid'] );
		$acc_ok = ! empty( $res['accessible'] );

		if ( ! $dns_ok ) {
			return array( 'bucket' => 'bad', 'label' => __( '解析异常', 'wp-domain-mapping' ) );
		}
		if ( ! $ssl_ok ) {
			return array( 'bucket' => 'bad', 'label' => __( '证书异常', 'wp-domain-mapping' ) );
		}
		if ( ! $acc_ok ) {
			return array( 'bucket' => 'bad', 'label' => __( '访问异常', 'wp-domain-mapping' ) );
		}

		$exp_raw = isset( $res['ssl_expiry'] ) ? trim( (string) $res['ssl_expiry'] ) : '';
		if ( '' !== $exp_raw ) {
			$exp_ts = strtotime( $exp_raw );
			if ( false !== $exp_ts ) {
				$days = (int) floor( ( $exp_ts - time() ) / 86400 );
				if ( $days <= 0 ) {
					return array( 'bucket' => 'bad', 'label' => __( '证书过期', 'wp-domain-mapping' ) );
				}
				if ( $days <= 30 ) {
					return array( 'bucket' => 'warn', 'label' => sprintf( __( '证书剩 %d 天', 'wp-domain-mapping' ), $days ) );
				}
				return array( 'bucket' => 'ok', 'label' => sprintf( __( 'SSL %d 天', 'wp-domain-mapping' ), $days ) );
			}
		}

		return array( 'bucket' => 'ok', 'label' => __( '正常', 'wp-domain-mapping' ) );
	}
}
