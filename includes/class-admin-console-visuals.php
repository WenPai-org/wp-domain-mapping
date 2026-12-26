<?php
/**
 * First-screen Overview (`概览`) native SVG visual components for WP Domain Mapping 4.0 Console.
 *
 * Strictly scoped to Tab 1 (`overview`):
 * - Card 1 (`render_overview_hero_card`): 72px gapped radial SSL/DNS health ring,
 *   domain/site summary, and SSL expiry horizon bar.
 * - Card 2 (`render_overview_domains_card`): priority-sorted mapped domains table
 *   with inline 56px SSL expiry runway capsules (or native empty state).
 *
 * All secondary tabs (`domains`, `dns-health`, `dual-host`, `tools`, `settings`)
 * stay pure, quiet native `wenpai-admin-ui` 4.0 forms and tables.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_Domain_Mapping_Admin_Console_Visuals {

	/**
	 * Classifies a domain health result into normalized visual buckets.
	 *
	 * @param array<string, mixed>|null $res Health result array from dm_get_health_result().
	 * @return array{bucket:string,horizon:string,days:int|null,exp_date:string,ssl_ok:bool,dns_ok:bool,acc_ok:bool}
	 */
	public static function classify_health_result( $res ): array {
		if ( ! is_array( $res ) ) {
			return array(
				'bucket'   => 'unchecked',
				'horizon'  => 'unchecked',
				'days'     => null,
				'exp_date' => '',
				'ssl_ok'   => false,
				'dns_ok'   => false,
				'acc_ok'   => false,
			);
		}

		$dns_ok   = isset( $res['dns_status'] ) && 'success' === $res['dns_status'];
		$ssl_ok   = ! empty( $res['ssl_valid'] );
		$acc_ok   = ! empty( $res['accessible'] );
		$exp_raw  = isset( $res['ssl_expiry'] ) ? trim( (string) $res['ssl_expiry'] ) : '';
		$exp_ts   = '' !== $exp_raw ? strtotime( $exp_raw ) : false;
		$exp_date = false !== $exp_ts ? ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', $exp_ts ) : date( 'Y-m-d', $exp_ts ) ) : '';
		$days     = false !== $exp_ts ? (int) floor( ( $exp_ts - time() ) / 86400 ) : null;
		$ssl_live = $ssl_ok && ( null === $days || $days > 0 );

		if ( ! $dns_ok || ! $ssl_live || ! $acc_ok ) {
			return array(
				'bucket'   => 'error',
				'horizon'  => 'error',
				'days'     => $days,
				'exp_date' => $exp_date,
				'ssl_ok'   => $ssl_live,
				'dns_ok'   => $dns_ok,
				'acc_ok'   => $acc_ok,
			);
		}
		if ( null !== $days && $days <= 30 ) {
			return array(
				'bucket'   => 'expiring',
				'horizon'  => 'expiring',
				'days'     => $days,
				'exp_date' => $exp_date,
				'ssl_ok'   => true,
				'dns_ok'   => true,
				'acc_ok'   => true,
			);
		}

		$horizon = ( null !== $days && $days <= 90 ) ? 'mid' : 'long';
		return array(
			'bucket'   => 'ok',
			'horizon'  => $horizon,
			'days'     => $days,
			'exp_date' => $exp_date,
			'ssl_ok'   => true,
			'dns_ok'   => true,
			'acc_ok'   => true,
		);
	}

	/**
	 * Aggregates health metrics across all mapped domains.
	 *
	 * @param array<int, object> $all_domains Domain rows with ->domain property.
	 * @return array<string, int>
	 */
	public static function summarize_domains_health( array $all_domains ): array {
		$s = array(
			'total'     => count( $all_domains ),
			'checked'   => 0,
			'ok'        => 0,
			'expiring'  => 0,
			'error'     => 0,
			'unchecked' => 0,
			'gt90'      => 0,
			'd31_90'    => 0,
		);
		foreach ( $all_domains as $item ) {
			$dom = (string) ( $item->domain ?? '' );
			$res = function_exists( 'dm_get_health_result' ) ? dm_get_health_result( $dom ) : null;
			$cls = self::classify_health_result( $res );
			if ( 'unchecked' === $cls['bucket'] ) {
				++$s['unchecked'];
				continue;
			}
			++$s['checked'];
			if ( 'error' === $cls['bucket'] ) {
				++$s['error'];
			} elseif ( 'expiring' === $cls['bucket'] ) {
				++$s['expiring'];
			} else {
				++$s['ok'];
				'mid' === $cls['horizon'] ? ++$s['d31_90'] : ++$s['gt90'];
			}
		}
		return $s;
	}

	/**
	 * Renders Overview Card 1: Domain Mapping & SSL Health Posture Card.
	 *
	 * Uses `card_open() + echo + card_close()` so `wp_kses` never strips inline SVGs.
	 *
	 * @param array<string, int>   $s           Aggregated health metrics.
	 * @param array<int, object>   $all_domains All mapped domain rows.
	 * @param array<string, mixed> $policy      Dual-host network policy.
	 * @param string               $health_url  Link to `dns-health` tab.
	 */
	public static function render_overview_hero_card( array $s, array $all_domains, array $policy, string $health_url ): void {
		$total     = max( 0, (int) ( $s['total'] ?? 0 ) );
		$ok        = max( 0, (int) ( $s['ok'] ?? 0 ) );
		$expiring  = max( 0, (int) ( $s['expiring'] ?? 0 ) );
		$error     = max( 0, (int) ( $s['error'] ?? 0 ) );
		$unchecked = max( 0, (int) ( $s['unchecked'] ?? 0 ) );

		$primary_count = 0;
		$sites_seen    = array();
		foreach ( $all_domains as $row ) {
			$bid = (int) ( $row->blog_id ?? 0 );
			if ( $bid > 0 ) {
				$sites_seen[ $bid ] = true;
			}
			if ( ! empty( $row->active ) ) {
				++$primary_count;
			}
		}
		$site_count = count( $sites_seen );
		$dh_status  = ! empty( $policy['enabled'] )
			? __( '双域路由已启用', 'wp-domain-mapping' )
			: __( '双域路由未启用', 'wp-domain-mapping' );

		$headline = self::build_overview_headline( $total, $expiring, $error );
		$meta     = $total > 0
			? sprintf( __( '%1$d 个主域 · 覆盖 %2$d 站 · %3$s', 'wp-domain-mapping' ), $primary_count, $site_count, $dh_status )
			: sprintf( __( '支持子站独立域名绑定与 SSL 证书到期监测 · %s', 'wp-domain-mapping' ), $dh_status );

		$ring_svg = self::radial_health_ring_svg( $ok, $expiring, $error, $unchecked, $total );
		$bar_svg  = self::horizon_stacked_bar_svg( $ok, $expiring, $error );

		Wenpai_Admin_UI::card_open( array(
			'tile'  => false,
			'class' => 'wenpai-stat-hub dm-vc-overview-card',
		) );
		echo '<div class="dm-vc-overview-hero">';

		echo '<div class="dm-vc-overview-lead">';
		echo '<div class="dm-vc-health-gauge">' . $ring_svg . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="dm-vc-overview-copy">';
		echo '<p class="dm-vc-health-headline">' . esc_html( $headline ) . '</p>';
		echo '<p class="dm-vc-overview-meta">' . esc_html( $meta ) . '</p>';
		echo '</div></div>';

		echo '<div class="dm-vc-horizon">';
		echo '<div class="dm-vc-horizon-head">';
		echo '<span class="dm-vc-horizon-title">' . esc_html__( 'SSL 有效期分布', 'wp-domain-mapping' ) . '</span>';
		echo '<a class="dm-vc-quiet-link" href="' . esc_url( $health_url ) . '">' . esc_html__( '运行健康检查', 'wp-domain-mapping' ) . '</a>';
		echo '</div>' . $bar_svg . '<div class="dm-vc-legend">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::legend_item_html( __( '30 天+', 'wp-domain-mapping' ), $ok, 'ok' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::legend_item_html( __( '临期', 'wp-domain-mapping' ), $expiring, 'warn' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::legend_item_html( __( '异常', 'wp-domain-mapping' ), $error, 'bad' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div></div>';

		echo '</div>';
		Wenpai_Admin_UI::card_close();
	}

	/**
	 * Renders Overview Card 2: Priority Attention & Recent Domain Mappings.
	 *
	 * Sorts error and expiring domains first; displays clean empty state when 0 mapped.
	 *
	 * @param array<int, object> $all_domains All mapped domain rows.
	 * @param string             $domains_url Link to `domains` tab.
	 */
	public static function render_overview_domains_card( array $all_domains, string $domains_url, array $site_names = array() ): void {
		if ( empty( $all_domains ) ) {
			Wenpai_Admin_UI::card_open( array(
				'title' => __( '重点关注与近期映射', 'wp-domain-mapping' ),
				'tile'  => false,
			) );
			Wenpai_Admin_UI::empty_state( array(
				'icon'   => 'link',
				'text'   => __( '尚未绑定独立域名', 'wp-domain-mapping' ),
				'meta'   => __( '为网络子站绑定独立域名后，将在此集中展示 SSL 到期状态与异常提醒。', 'wp-domain-mapping' ),
				'action' => array(
					'label'   => __( '新增域名映射', 'wp-domain-mapping' ),
					'variant' => 'primary',
					'href'    => $domains_url,
				),
			) );
			Wenpai_Admin_UI::card_close();
			return;
		}

		$priority_map = array(
			'error'     => 0,
			'expiring'  => 1,
			'unchecked' => 2,
			'ok'        => 3,
		);
		$enriched     = array();
		$issue_count  = 0;

		foreach ( $all_domains as $item ) {
			$dom = (string) ( $item->domain ?? '' );
			$res = function_exists( 'dm_get_health_result' ) ? dm_get_health_result( $dom ) : null;
			$cls = self::classify_health_result( $res );
			if ( 'error' === $cls['bucket'] || 'expiring' === $cls['bucket'] ) {
				++$issue_count;
			}
			$enriched[] = array(
				'item'     => $item,
				'res'      => $res,
				'cls'      => $cls,
				'priority' => $priority_map[ $cls['bucket'] ] ?? 4,
				'days'     => null !== $cls['days'] ? $cls['days'] : PHP_INT_MAX,
			);
		}

		usort(
			$enriched,
			static function ( array $a, array $b ): int {
				if ( $a['priority'] !== $b['priority'] ) {
					return $a['priority'] <=> $b['priority'];
				}
				if ( $a['days'] !== $b['days'] ) {
					return $a['days'] <=> $b['days'];
				}
				$a_prim = ! empty( $a['item']->active ) ? 0 : 1;
				$b_prim = ! empty( $b['item']->active ) ? 0 : 1;
				if ( $a_prim !== $b_prim ) {
					return $a_prim <=> $b_prim;
				}
				return strcmp( (string) ( $a['item']->domain ?? '' ), (string) ( $b['item']->domain ?? '' ) );
			}
		);

		$total_count = count( $enriched );
		$visible     = array_slice( $enriched, 0, 8 );
		$table_rows  = array();

		foreach ( $visible as $entry ) {
			$item       = $entry['item'];
			$bid        = (int) ( $item->blog_id ?? 0 );
			$dom        = (string) ( $item->domain ?? '' );
			$is_primary = ! empty( $item->active );
			$sname      = array_key_exists( $bid, $site_names ) ? (string) $site_names[ $bid ] : ( function_exists( 'get_blog_option' ) ? (string) get_blog_option( $bid, 'blogname', '' ) : '' );
			$site_cell  = '' !== $sname ? '#' . $bid . ' ' . $sname : '#' . $bid;
			$dom_html   = method_exists( 'Wenpai_Admin_UI', 'external_link_html' )
				? Wenpai_Admin_UI::external_link_html( dm_ensure_protocol( $dom ), $dom )
				: '<a href="' . esc_url( dm_ensure_protocol( $dom ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $dom ) . ' ↗</a>';

			$ssl_cell = self::ssl_runway_cell_html( $entry['res'] );
			if ( is_array( $entry['res'] ) && $entry['cls']['ssl_ok'] ) {
				if ( ! $entry['cls']['dns_ok'] ) {
					$ssl_cell .= ' <span class="dm-status-bad">' . esc_html__( 'DNS 异常', 'wp-domain-mapping' ) . '</span>';
				} elseif ( ! $entry['cls']['acc_ok'] ) {
					$ssl_cell .= ' <span class="dm-status-bad">' . esc_html__( '访问异常', 'wp-domain-mapping' ) . '</span>';
				}
			}

			$table_rows[] = array(
				'domain'  => array( 'html' => $dom_html ),
				'site'    => $site_cell,
				'primary' => array(
					'html' => Wenpai_Admin_UI::pill_html( array(
						'text'  => $is_primary ? __( '主域', 'wp-domain-mapping' ) : __( '别名', 'wp-domain-mapping' ),
						'state' => $is_primary ? 'ok' : '',
					) ),
				),
				'ssl'     => array( 'html' => $ssl_cell ),
			);
		}

		$manage_btn = Wenpai_Admin_UI::button_html( array(
			'href'    => $domains_url,
			'variant' => 'ghost',
			'size'    => 'sm',
			'label'   => __( '管理全部域名', 'wp-domain-mapping' ),
		) );

		Wenpai_Admin_UI::card_open( array(
			'title'             => __( '重点关注与近期映射', 'wp-domain-mapping' ),
			'tile'              => false,
			'head_actions_html' => $manage_btn,
		) );
		echo '<div class="wenpai-table-wrap">';
		Wenpai_Admin_UI::table( array(
			'columns' => array(
				'domain'  => __( '绑定域名', 'wp-domain-mapping' ),
				'site'    => __( '所属站点', 'wp-domain-mapping' ),
				'primary' => __( '角色', 'wp-domain-mapping' ),
				'ssl'     => __( 'SSL 有效期与状态', 'wp-domain-mapping' ),
			),
			'rows'    => $table_rows,
		) );
		echo '</div>';

		$foot_meta = $issue_count > 0
			? sprintf( __( '已将 %1$d 个异常或临期域名置顶展示（共 %2$d 条映射）', 'wp-domain-mapping' ), $issue_count, $total_count )
			: ( $total_count > 8
				? sprintf( __( '当前展示前 8 条，共 %d 条绑定域名', 'wp-domain-mapping' ), $total_count )
				: sprintf( __( '共 %d 条绑定域名，当前状态平稳', 'wp-domain-mapping' ), $total_count ) );

		Wenpai_Admin_UI::card_foot( array(
			'start'   => true,
			'meta'    => $foot_meta,
			'actions' => array(
				array(
					'href'    => $domains_url,
					'variant' => 'primary',
					'label'   => __( '新增域名映射', 'wp-domain-mapping' ),
				),
			),
		) );
		Wenpai_Admin_UI::card_close();
	}

	/** Builds a calm single-line overview headline from real domain counts. */
	private static function build_overview_headline( int $total, int $expiring, int $error ): string {
		if ( 0 === $total ) {
			return __( '尚未绑定独立域名', 'wp-domain-mapping' );
		}
		if ( $error > 0 && $expiring > 0 ) {
			return sprintf( __( '共 %1$d 个绑定域名运行中 · %2$d 个异常 · %3$d 个证书临期', 'wp-domain-mapping' ), $total, $error, $expiring );
		}
		if ( $error > 0 ) {
			return sprintf( __( '共 %1$d 个绑定域名运行中 · %2$d 个异常待排查', 'wp-domain-mapping' ), $total, $error );
		}
		if ( $expiring > 0 ) {
			return sprintf( __( '共 %1$d 个绑定域名运行中 · %2$d 个证书临期', 'wp-domain-mapping' ), $total, $expiring );
		}
		return sprintf( __( '共 %d 个绑定域名运行中', 'wp-domain-mapping' ), $total );
	}

	/** Renders a 72px slender gapped radial SSL/DNS health ring SVG. */
	public static function radial_health_ring_svg( int $ok, int $expiring, int $error, int $unchecked, int $total ): string {
		$r    = 29.0;
		$circ = 2.0 * M_PI * $r;
		$den  = max( 1, $total );
		$segs = array();
		if ( $ok > 0 ) {
			$segs[] = array( 'cnt' => $ok, 'stroke' => 'var(--dm-vc-ok)', 'opacity' => '0.88' );
		}
		if ( $expiring > 0 ) {
			$segs[] = array( 'cnt' => $expiring, 'stroke' => 'var(--dm-vc-warn)', 'opacity' => '0.92' );
		}
		if ( $error > 0 ) {
			$segs[] = array( 'cnt' => $error, 'stroke' => 'var(--dm-vc-bad)', 'opacity' => '0.9' );
		}
		if ( $unchecked > 0 && ( $ok + $expiring + $error ) > 0 ) {
			$segs[] = array( 'cnt' => $unchecked, 'stroke' => 'var(--dm-vc-track-strong)', 'opacity' => '0.65' );
		}

		$gap  = count( $segs ) > 1 ? 8.0 : 0.0;
		$aria = sprintf( __( '健康域名 %1$d / %2$d', 'wp-domain-mapping' ), $ok, $total );
		$svg  = '<svg data-wenpai-art="1" class="dm-vc-radial" width="72" height="72" viewBox="0 0 72 72" role="img" aria-label="' . esc_attr( $aria ) . '">'
			. '<circle cx="36" cy="36" r="29" fill="none" stroke="var(--dm-vc-track)" stroke-width="5.5"/>';

		$offset = 0.0;
		foreach ( $segs as $seg ) {
			$raw_len = ( $seg['cnt'] / $den ) * $circ;
			$len     = max( 2.0, $raw_len - $gap );
			$svg    .= sprintf(
				'<circle cx="36" cy="36" r="29" fill="none" stroke="%s" stroke-opacity="%s" stroke-width="5.5" stroke-linecap="round" stroke-dasharray="%.2f %.2f" stroke-dashoffset="%.2f" transform="rotate(-90 36 36)"/>',
				$seg['stroke'],
				$seg['opacity'],
				$len,
				$circ,
				-$offset
			);
			$offset += $raw_len;
		}

		$frac_fill = $total > 0 ? 'var(--wenpai-ink)' : 'var(--wenpai-ink-3)';
		$sub_label = $total > 0 ? __( '正常', 'wp-domain-mapping' ) : __( '待绑', 'wp-domain-mapping' );
		$svg      .= '<text x="36" y="34" text-anchor="middle" font-size="13.5" fill="' . $frac_fill . '">' . esc_html( sprintf( '%d/%d', $ok, $total ) ) . '</text>'
			. '<text x="36" y="47" text-anchor="middle" font-size="10" fill="var(--wenpai-ink-3)">' . esc_html( $sub_label ) . '</text></svg>';
		return $svg;
	}

	/** Renders a native SVG horizontal gapped proportional SSL expiry horizon bar. */
	private static function horizon_stacked_bar_svg( int $ok30, int $expiring, int $error ): string {
		$sum = $ok30 + $expiring + $error;
		$w   = 220.0;
		$svg = '<svg data-wenpai-art="1" class="dm-vc-horizon-bar" viewBox="0 0 220 8" preserveAspectRatio="none" aria-hidden="true">'
			. '<rect x="0" y="0" width="220" height="8" rx="4" fill="var(--dm-vc-track)"/>';

		if ( $sum > 0 ) {
			$parts = array();
			if ( $ok30 > 0 ) {
				$parts[] = array( 'cnt' => $ok30, 'fill' => 'var(--dm-vc-ok)' );
			}
			if ( $expiring > 0 ) {
				$parts[] = array( 'cnt' => $expiring, 'fill' => 'var(--dm-vc-warn)' );
			}
			if ( $error > 0 ) {
				$parts[] = array( 'cnt' => $error, 'fill' => 'var(--dm-vc-bad)' );
			}

			$gap    = count( $parts ) > 1 ? 3.0 : 0.0;
			$avail  = max( 10.0, $w - $gap * ( count( $parts ) - 1 ) );
			$cursor = 0.0;
			$last   = count( $parts ) - 1;
			foreach ( $parts as $idx => $part ) {
				$seg_w   = ( $idx === $last ) ? max( 4.0, $w - $cursor ) : max( 6.0, round( ( $part['cnt'] / $sum ) * $avail, 2 ) );
				$seg_w   = ( $cursor + $seg_w > $w ) ? max( 2.0, $w - $cursor ) : $seg_w;
				$svg    .= sprintf( '<rect x="%.2f" y="0" width="%.2f" height="8" rx="4" fill="%s"/>', $cursor, $seg_w, $part['fill'] );
				$cursor += $seg_w + $gap;
			}
		}
		return $svg . '</svg>';
	}

	/** Renders a single dot-legend item for the SSL expiry horizon mini-chart. */
	private static function legend_item_html( string $label, int $count, string $tone ): string {
		$cls = 'dm-vc-legend-item' . ( 0 === $count ? ' is-zero' : '' );
		return '<span class="' . esc_attr( $cls ) . '"><i class="dm-vc-dot dm-vc-dot--' . esc_attr( $tone ) . '" aria-hidden="true"></i>'
			. '<span class="dm-vc-legend-lbl">' . esc_html( $label ) . '</span>'
			. '<span class="dm-vc-legend-num">' . esc_html( (string) $count ) . '</span></span>';
	}

	/** Renders the SSL column cell with an inline 56px runway capsule bar. */
	public static function ssl_runway_cell_html( $res ): string {
		if ( ! is_array( $res ) ) {
			return '<span class="dm-status-muted">' . esc_html__( '未检测', 'wp-domain-mapping' ) . '</span>';
		}
		$cls      = self::classify_health_result( $res );
		$days     = $cls['days'];
		$exp_date = $cls['exp_date'];
		if ( ! $cls['ssl_ok'] ) {
			$label = ( null !== $days && $days <= 0 ) ? __( '已过期', 'wp-domain-mapping' ) : __( '证书异常', 'wp-domain-mapping' );
			return self::build_ssl_runway_markup( 8.0, 'bad', $label, $exp_date );
		}
		if ( null === $days ) {
			return self::build_ssl_runway_markup( 48.0, 'ok', __( '有效', 'wp-domain-mapping' ), $exp_date );
		}
		$fill_w = max( 8.0, min( 56.0, round( ( min( 180, $days ) / 180.0 ) * 56.0, 1 ) ) );
		return self::build_ssl_runway_markup( $fill_w, $days <= 30 ? 'warn' : 'ok', sprintf( __( '剩 %d 天', 'wp-domain-mapping' ), $days ), $exp_date );
	}

	/** Builds the inline 56px SVG capsule bar + remaining days/expiry text. */
	private static function build_ssl_runway_markup( float $fill_w, string $tone, string $label, string $exp_date ): string {
		$pct       = max( 14, min( 100, (int) round( ( $fill_w / 56.0 ) * 100 ) ) );
		$bar_html  = '<span class="dm-vc-runway-track" aria-hidden="true">'
			. '<span class="dm-vc-runway-fill is-' . esc_attr( $tone ) . '" style="width:' . $pct . '%"></span></span>';
		$date_html = '' !== $exp_date ? '<span class="dm-vc-ssl-date">' . esc_html( $exp_date ) . '</span>' : '';
		return '<div class="dm-vc-ssl-runway">' . $bar_html . '<span class="dm-vc-ssl-text is-' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>' . $date_html . '</div>';
	}
}
