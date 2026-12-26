<?php
/**
 * Multisite Dashboard widget integration for WP Domain Mapping.
 *
 * Contributes a visual SSL radial gauge & certificate runway horizon widget via
 * `wpmu_dashboard_register_widgets`.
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
				'description'     => __( '查看独立域名证书健康环与各域名 SSL 剩余有效期跑道。', 'wp-domain-mapping' ),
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

		$all_rows    = array();
		$total_count = 0;
		if ( isset( $wpdb ) && is_object( $wpdb ) && defined( 'WP_DOMAIN_MAPPING_TABLE_DOMAINS' ) ) {
			$table = $wpdb->base_prefix . WP_DOMAIN_MAPPING_TABLE_DOMAINS;
			$has   = function_exists( 'dm_table_exists' ) ? dm_table_exists( 'domains' ) : true;
			if ( $has ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = $wpdb->get_results( "SELECT blog_id, domain, active FROM `{$table}` ORDER BY active DESC, id DESC LIMIT 50" );
				if ( is_array( $rows ) ) {
					$all_rows    = $rows;
					$total_count = count( $rows );
					if ( $total_count >= 50 ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$db_total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
						$total_count = max( $total_count, $db_total );
					}
				}
			}
		}

		$domains_url = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
			? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->page_url( array( 'tab' => 'domains' ) )
			: ( function_exists( 'network_admin_url' ) ? add_query_arg( array( 'page' => 'domain-mapping', 'tab' => 'domains' ), network_admin_url( 'settings.php' ) ) : '' );
		$health_url  = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
			? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->page_url( array( 'tab' => 'dns-health', 'section' => 'health' ) )
			: ( '' !== $domains_url ? add_query_arg( array( 'tab' => 'dns-health', 'section' => 'health' ), $domains_url ) : '' );

		$total = $total_count;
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

		$healthy_n  = 0;
		$expiring_n = 0;
		$error_n    = 0;
		$enriched   = array();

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

		// Top Visual Centerpiece: 58px slender SVG radial SSL arc gauge + calm conclusion.
		$unchecked_n = max( 0, count( $all_rows ) - $healthy_n - $expiring_n - $error_n );
		if ( $error_n > 0 && $expiring_n > 0 ) {
			$summary_line = sprintf( __( '%1$d 个异常 · %2$d 个证书临期', 'wp-domain-mapping' ), $error_n, $expiring_n );
		} elseif ( $error_n > 0 ) {
			$summary_line = sprintf( __( '%1$d 个正常 · %2$d 个解析或证书异常', 'wp-domain-mapping' ), $healthy_n, $error_n );
		} elseif ( $expiring_n > 0 ) {
			$summary_line = sprintf( __( '%1$d 个证书充裕 · %2$d 个临期需续签', 'wp-domain-mapping' ), $healthy_n, $expiring_n );
		} elseif ( $unchecked_n > 0 && 0 === $healthy_n ) {
			$summary_line = sprintf( __( '%d 个域名待执行首次健康检查', 'wp-domain-mapping' ), $total );
		} elseif ( $unchecked_n > 0 ) {
			$summary_line = sprintf( __( '%1$d 个正常 · %2$d 个待检测', 'wp-domain-mapping' ), $healthy_n, $unchecked_n );
		} else {
			$summary_line = sprintf( __( '全部 %d 个域名解析与证书稳定', 'wp-domain-mapping' ), $total );
		}

		echo '<div class="wpmud-w-gauge-wrap">';
		echo self::render_radial_gauge_svg( $healthy_n, $expiring_n, $error_n, $total ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Numeric SVG.
		echo '<div class="wpmud-w-visual-left">';
		echo '<div class="wpmud-w-gauge-title">' . esc_html( sprintf( __( '共 %d 个域名运行中', 'wp-domain-mapping' ), $total ) ) . '</div>';
		echo '<span class="wpmud-w-sub-meta">' . esc_html( $summary_line ) . '</span>';
		echo '</div>';
		echo '</div>';

		// Bottom Visual Centerpiece: 4 SSL Horizon Runway Bars (visual length tells expiry at a glance).
		echo '<ul class="wpmud-w-runway-list">';
		foreach ( array_slice( $enriched, 0, 4 ) as $item ) {
			$bid   = (int) $item['blog_id'];
			$sname = function_exists( 'get_blog_option' ) ? trim( (string) get_blog_option( $bid, 'blogname', '' ) ) : '';
			$sub   = '' !== $sname ? $sname : sprintf( '#%d', $bid );
			if ( ! empty( $item['primary'] ) ) {
				$sub .= ' · ' . __( '主域', 'wp-domain-mapping' );
			}
			$st    = $item['state'];
			$bkt   = (string) $st['bucket'];
			$pct   = (int) $st['runway_pct'];
			$icls  = 'warn' === $bkt ? ' is-warn' : ( 'bad' === $bkt ? ' is-bad' : '' );
			$ico   = 'warn' === $bkt || 'bad' === $bkt
				? '<svg data-wenpai-art="1" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/></svg>'
				: '<svg data-wenpai-art="1" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>';

			echo '<li class="wpmud-w-runway-row">';
			echo '<div class="wpmud-w-runway-info">';
			echo '<span class="wpmud-w-runway-ico' . $icls . '">' . $ico . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG.
			echo '<div class="wpmud-w-runway-text"><span class="wpmud-w-runway-dom">' . esc_html( (string) $item['domain'] ) . '</span><span class="wpmud-w-runway-site">' . esc_html( $sub ) . '</span></div>';
			echo '</div>';
			echo '<div class="wpmud-w-runway-meter">';
			echo '<div class="wpmud-w-runway-track"><span class="wpmud-w-runway-fill' . $icls . '" style="width:' . esc_attr( (string) $pct ) . '%"></span></div>';
			echo '<span class="wpmud-w-runway-days' . $icls . '">' . esc_html( (string) $st['short_label'] ) . '</span>';
			echo '</div>';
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

	private static function render_radial_gauge_svg( int $ok, int $warn, int $bad, int $total ): string {
		$r    = 23.0;
		$circ = 2.0 * M_PI * $r;
		$den  = max( 1, $total );
		$ok_l = round( ( $ok / $den ) * $circ, 2 );
		$wn_l = round( ( $warn / $den ) * $circ, 2 );
		$bd_l = round( ( $bad / $den ) * $circ, 2 );
		$gap  = ( $ok > 0 && ( $warn > 0 || $bad > 0 ) ) ? 4.0 : 0.0;

		$svg  = '<svg data-wenpai-art="1" class="wpmud-w-gauge" viewBox="0 0 58 58" aria-hidden="true">';
		$svg .= '<circle cx="29" cy="29" r="23" fill="none" stroke="var(--wenpai-line-soft)" stroke-width="4.5"/>';
		$off  = 0.0;
		if ( $ok > 0 ) {
			$seg  = max( 2.0, $ok_l - $gap );
			$svg .= sprintf( '<circle cx="29" cy="29" r="23" fill="none" stroke="var(--wenpai-ok)" stroke-opacity="0.82" stroke-width="4.5" stroke-linecap="round" stroke-dasharray="%.2f %.2f" stroke-dashoffset="%.2f" transform="rotate(-90 29 29)"/>', $seg, $circ, -$off );
			$off += $ok_l;
		}
		if ( $warn > 0 ) {
			$seg  = max( 2.0, $wn_l - $gap );
			$svg .= sprintf( '<circle cx="29" cy="29" r="23" fill="none" stroke="var(--wenpai-warn)" stroke-opacity="0.86" stroke-width="4.5" stroke-linecap="round" stroke-dasharray="%.2f %.2f" stroke-dashoffset="%.2f" transform="rotate(-90 29 29)"/>', $seg, $circ, -$off );
			$off += $wn_l;
		}
		if ( $bad > 0 ) {
			$seg  = max( 2.0, $bd_l - $gap );
			$svg .= sprintf( '<circle cx="29" cy="29" r="23" fill="none" stroke="var(--wenpai-bad)" stroke-width="4.5" stroke-linecap="round" stroke-dasharray="%.2f %.2f" stroke-dashoffset="%.2f" transform="rotate(-90 29 29)"/>', $seg, $circ, -$off );
		}
		$svg .= '<text x="29" y="33" text-anchor="middle" font-size="13" fill="var(--wenpai-ink)">' . esc_html( sprintf( '%d/%d', $ok, $total ) ) . '</text>';
		$svg .= '</svg>';
		return $svg;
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

		echo '<ul class="wpmud-w-runway-list">';
		foreach ( array_slice( (array) $rows, 0, 5 ) as $item ) {
			$dom   = (string) ( $item->domain ?? '' );
			$is_p  = 1 === (int) ( $item->active ?? 0 );
			$st    = self::evaluate_domain_state( $dom );
			$bkt   = (string) $st['bucket'];
			$icls  = 'warn' === $bkt ? ' is-warn' : ( 'bad' === $bkt ? ' is-bad' : '' );
			$badge = $is_p ? __( '主域名', 'wp-domain-mapping' ) : __( '附加域名', 'wp-domain-mapping' );
			echo '<li class="wpmud-w-runway-row"><div class="wpmud-w-runway-text"><span class="wpmud-w-runway-dom">' . esc_html( $dom ) . '</span><span class="wpmud-w-runway-site">' . esc_html( $badge ) . '</span></div><div class="wpmud-w-runway-meter"><div class="wpmud-w-runway-track"><span class="wpmud-w-runway-fill' . $icls . '" style="width:' . esc_attr( (string) $st['runway_pct'] ) . '%"></span></div><span class="wpmud-w-runway-days' . $icls . '">' . esc_html( (string) $st['short_label'] ) . '</span></div></li>';
		}
		echo '</ul>';
		echo '</div>';
	}

	private static function evaluate_domain_state( string $domain ): array {
		$res = function_exists( 'dm_get_health_result' ) ? dm_get_health_result( $domain ) : null;
		if ( ! is_array( $res ) ) {
			return array( 'bucket' => 'mute', 'short_label' => __( '待检', 'wp-domain-mapping' ), 'runway_pct' => 12 );
		}
		$dns_ok = isset( $res['dns_status'] ) && 'success' === $res['dns_status'];
		$ssl_ok = ! empty( $res['ssl_valid'] );
		$acc_ok = ! empty( $res['accessible'] );
		if ( ! $dns_ok || ! $ssl_ok || ! $acc_ok ) {
			return array( 'bucket' => 'bad', 'short_label' => __( '异常', 'wp-domain-mapping' ), 'runway_pct' => 14 );
		}
		$exp_raw = isset( $res['ssl_expiry'] ) ? trim( (string) $res['ssl_expiry'] ) : '';
		if ( '' !== $exp_raw ) {
			$exp_ts = strtotime( $exp_raw );
			if ( false !== $exp_ts ) {
				$days = (int) floor( ( $exp_ts - time() ) / 86400 );
				if ( $days <= 0 ) {
					return array( 'bucket' => 'bad', 'short_label' => __( '过期', 'wp-domain-mapping' ), 'runway_pct' => 8 );
				}
				$pct = max( 10, min( 100, (int) round( ( $days / 180.0 ) * 100 ) ) );
				if ( $days <= 30 ) {
					return array( 'bucket' => 'warn', 'short_label' => sprintf( __( '剩 %d 天', 'wp-domain-mapping' ), $days ), 'runway_pct' => max( 12, $pct ) );
				}
				return array( 'bucket' => 'ok', 'short_label' => sprintf( __( '%d 天', 'wp-domain-mapping' ), $days ), 'runway_pct' => $pct );
			}
		}
		return array( 'bucket' => 'ok', 'short_label' => __( '正常', 'wp-domain-mapping' ), 'runway_pct' => 85 );
	}
}
