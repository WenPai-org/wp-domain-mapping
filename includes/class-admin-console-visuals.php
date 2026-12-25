<?php
/**
 * Bespoke native SVG visual craft components for WP Domain Mapping 4.0 Console.
 *
 * Renders zero-dependency, data-bound SVG visuals for:
 * - Tab 1 (`domains`): compact domain topology & primary/alias ratio strip.
 * - Tab 2 (`dns-health`): 76px gapped radial SSL/DNS health ring, horizon bar,
 *   and inline 56px table SSL expiry runway capsules.
 * - Tab 3 (`dual-host`): minimalist dual-host traffic architecture diagram.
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
			return array( 'bucket' => 'unchecked', 'horizon' => 'unchecked', 'days' => null, 'exp_date' => '', 'ssl_ok' => false, 'dns_ok' => false, 'acc_ok' => false );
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
			return array( 'bucket' => 'error', 'horizon' => 'error', 'days' => $days, 'exp_date' => $exp_date, 'ssl_ok' => $ssl_live, 'dns_ok' => $dns_ok, 'acc_ok' => $acc_ok );
		}
		if ( null !== $days && $days <= 30 ) {
			return array( 'bucket' => 'expiring', 'horizon' => 'expiring', 'days' => $days, 'exp_date' => $exp_date, 'ssl_ok' => true, 'dns_ok' => true, 'acc_ok' => true );
		}
		$horizon = ( null !== $days && $days <= 90 ) ? 'mid' : 'long';
		return array( 'bucket' => 'ok', 'horizon' => $horizon, 'days' => $days, 'exp_date' => $exp_date, 'ssl_ok' => true, 'dns_ok' => true, 'acc_ok' => true );
	}

	/**
	 * Aggregates health metrics across all mapped domains.
	 *
	 * @param array<int, object> $all_domains Domain rows with ->domain property.
	 * @return array<string, int>
	 */
	public static function summarize_domains_health( array $all_domains ): array {
		$s = array( 'total' => count( $all_domains ), 'checked' => 0, 'ok' => 0, 'expiring' => 0, 'error' => 0, 'unchecked' => 0, 'gt90' => 0, 'd31_90' => 0 );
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

	/** Renders the Visual SSL/DNS Health Banner inside a kit card (Tab 2). */
	public static function render_health_banner_card( array $s ): void {
		$total     = max( 0, (int) ( $s['total'] ?? 0 ) );
		$checked   = max( 0, (int) ( $s['checked'] ?? 0 ) );
		$ok        = max( 0, (int) ( $s['ok'] ?? 0 ) );
		$expiring  = max( 0, (int) ( $s['expiring'] ?? 0 ) );
		$error     = max( 0, (int) ( $s['error'] ?? 0 ) );
		$unchecked = max( 0, (int) ( $s['unchecked'] ?? 0 ) );
		$gt90      = max( 0, (int) ( $s['gt90'] ?? 0 ) );
		$d31_90    = max( 0, (int) ( $s['d31_90'] ?? 0 ) );

		$headline = self::build_health_headline( $total, $checked, $ok, $expiring, $error, $unchecked );
		$ring_svg = self::radial_health_ring_svg( $ok, $expiring, $error, $unchecked, $total );
		$bar_svg  = self::horizon_stacked_bar_svg( $gt90, $d31_90, $expiring, $error );

		Wenpai_Admin_UI::card_open( array( 'tile' => false, 'class' => 'wenpai-stat-hub dm-vc-health-card' ) );
		echo '<div class="dm-vc-health-banner">';
		echo '<div class="dm-vc-health-gauge">' . $ring_svg . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<div class="dm-vc-health-summary">';
		echo '<p class="dm-vc-health-headline">' . esc_html( $headline ) . '</p>';
		echo '<div class="dm-vc-metric-strip">';
		echo self::metric_item_html( __( '已检测', 'wp-domain-mapping' ), $checked, 'neutral', $total > 0 ? '/' . $total : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::metric_item_html( __( '证书充裕', 'wp-domain-mapping' ), $ok, 'ok' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::metric_item_html( __( '证书临期', 'wp-domain-mapping' ), $expiring, 'warn' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::metric_item_html( __( '异常待查', 'wp-domain-mapping' ), $error, 'bad' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div></div>';

		echo '<div class="dm-vc-horizon">';
		echo '<div class="dm-vc-horizon-head">';
		echo '<span class="dm-vc-horizon-title">' . esc_html__( 'SSL 有效期分布', 'wp-domain-mapping' ) . '</span>';
		echo '<span class="dm-vc-horizon-meta">' . esc_html( sprintf( __( '已检 %1$d/%2$d', 'wp-domain-mapping' ), $checked, $total ) ) . '</span>';
		echo '</div>' . $bar_svg . '<div class="dm-vc-legend">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::legend_item_html( __( '>90 天', 'wp-domain-mapping' ), $gt90, 'ok' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::legend_item_html( __( '31–90 天', 'wp-domain-mapping' ), $d31_90, 'mid' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::legend_item_html( __( '≤30 天临期', 'wp-domain-mapping' ), $expiring, 'warn' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::legend_item_html( __( '异常', 'wp-domain-mapping' ), $error, 'bad' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div></div></div>';
		Wenpai_Admin_UI::card_close();
	}

	/** Builds a calm single-line health summary sentence from real metrics. */
	private static function build_health_headline( int $total, int $checked, int $ok, int $expiring, int $error, int $unchecked ): string {
		if ( 0 === $total ) {
			return __( '尚未绑定独立域名，添加后将自动汇总解析与证书健康状态', 'wp-domain-mapping' );
		}
		if ( 0 === $checked ) {
			return sprintf( __( '共 %d 个映射域名尚未检测，点击下方「批量检测」获取解析与证书状态', 'wp-domain-mapping' ), $total );
		}
		if ( $error > 0 && $expiring > 0 ) {
			return sprintf( __( '%1$d 个域名异常待排查 · %2$d 个证书需在 30 天内续签', 'wp-domain-mapping' ), $error, $expiring );
		}
		if ( $error > 0 ) {
			return $ok > 0
				? sprintf( __( '%1$d 个独立域名解析正常 · %2$d 个域名存在解析或证书异常', 'wp-domain-mapping' ), $ok, $error )
				: sprintf( __( '%d 个已检域名存在解析或证书异常，建议尽快排查', 'wp-domain-mapping' ), $error );
		}
		if ( $expiring > 0 ) {
			return sprintf( __( '%1$d 个独立域名解析正常 · %2$d 个证书需在 30 天内续签', 'wp-domain-mapping' ), $ok, $expiring );
		}
		if ( $unchecked > 0 ) {
			return sprintf( __( '%1$d 个独立域名解析正常 · %2$d 个尚未检测', 'wp-domain-mapping' ), $ok, $unchecked );
		}
		return sprintf( __( '全部 %d 个独立域名解析正常，SSL 证书有效期充裕', 'wp-domain-mapping' ), $ok );
	}

	/** Renders a 76px slender gapped radial SSL/DNS health ring SVG. */
	public static function radial_health_ring_svg( int $ok, int $expiring, int $error, int $unchecked, int $total ): string {
		$r    = 30.5;
		$circ = 2.0 * M_PI * $r;
		$den  = max( 1, $total );
		$segs = array();
		if ( $ok > 0 ) { $segs[] = array( 'cnt' => $ok, 'stroke' => 'var(--dm-vc-ok)', 'opacity' => '0.88' ); }
		if ( $expiring > 0 ) { $segs[] = array( 'cnt' => $expiring, 'stroke' => 'var(--dm-vc-warn)', 'opacity' => '0.92' ); }
		if ( $error > 0 ) { $segs[] = array( 'cnt' => $error, 'stroke' => 'var(--dm-vc-bad)', 'opacity' => '0.9' ); }
		if ( $unchecked > 0 && ( $ok + $expiring + $error ) > 0 ) {
			$segs[] = array( 'cnt' => $unchecked, 'stroke' => 'var(--dm-vc-track-strong)', 'opacity' => '0.65' );
		}

		$gap  = count( $segs ) > 1 ? 8.0 : 0.0;
		$aria = sprintf( __( '健康域名 %1$d / %2$d', 'wp-domain-mapping' ), $ok, $total );
		$svg  = '<svg data-wenpai-art="1" class="dm-vc-radial" width="76" height="76" viewBox="0 0 76 76" role="img" aria-label="' . esc_attr( $aria ) . '">'
			. '<circle cx="38" cy="38" r="30.5" fill="none" stroke="var(--dm-vc-track)" stroke-width="5.5"/>';

		$offset = 0.0;
		foreach ( $segs as $seg ) {
			$raw_len = ( $seg['cnt'] / $den ) * $circ;
			$len     = max( 2.0, $raw_len - $gap );
			$svg    .= sprintf(
				'<circle cx="38" cy="38" r="30.5" fill="none" stroke="%s" stroke-opacity="%s" stroke-width="5.5" stroke-linecap="round" stroke-dasharray="%.2f %.2f" stroke-dashoffset="%.2f" transform="rotate(-90 38 38)"/>',
				$seg['stroke'], $seg['opacity'], $len, $circ, -$offset
			);
			$offset += $raw_len;
		}

		$frac_fill = $total > 0 ? 'var(--wenpai-ink)' : 'var(--wenpai-ink-3)';
		$sub_label = $total > 0 ? __( '正常', 'wp-domain-mapping' ) : __( '待绑', 'wp-domain-mapping' );
		$svg      .= '<text x="38" y="36" text-anchor="middle" font-size="14" fill="' . $frac_fill . '">' . esc_html( sprintf( '%d/%d', $ok, $total ) ) . '</text>'
			. '<text x="38" y="50" text-anchor="middle" font-size="10" fill="var(--wenpai-ink-3)">' . esc_html( $sub_label ) . '</text></svg>';
		return $svg;
	}

	/** Renders a native SVG horizontal stacked SSL expiry horizon bar. */
	private static function horizon_stacked_bar_svg( int $gt90, int $d31_90, int $expiring, int $error ): string {
		$sum  = $gt90 + $d31_90 + $expiring + $error;
		$w    = 220.0;
		$svg  = '<svg data-wenpai-art="1" class="dm-vc-horizon-bar" viewBox="0 0 220 8" preserveAspectRatio="none" aria-hidden="true">'
			. '<rect x="0" y="0" width="220" height="8" rx="4" fill="var(--dm-vc-track)"/>';

		if ( $sum > 0 ) {
			$parts = array();
			if ( $gt90 > 0 ) { $parts[] = array( 'cnt' => $gt90, 'fill' => 'var(--dm-vc-ok)' ); }
			if ( $d31_90 > 0 ) { $parts[] = array( 'cnt' => $d31_90, 'fill' => 'var(--dm-vc-accent)' ); }
			if ( $expiring > 0 ) { $parts[] = array( 'cnt' => $expiring, 'fill' => 'var(--dm-vc-warn)' ); }
			if ( $error > 0 ) { $parts[] = array( 'cnt' => $error, 'fill' => 'var(--dm-vc-bad)' ); }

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

	/** Renders a single inline metric item with muted-zero discipline. */
	private static function metric_item_html( string $label, int $value, string $tone = 'neutral', string $suffix = '' ): string {
		$val_cls     = 'dm-vc-metric__val' . ( 0 === $value ? ' is-zero' : ( 'neutral' !== $tone ? ' is-' . $tone : '' ) );
		$suffix_html = '' !== $suffix ? '<span class="dm-vc-metric__sub">' . esc_html( $suffix ) . '</span>' : '';
		return '<div class="dm-vc-metric"><span class="dm-vc-metric__label">' . esc_html( $label ) . '</span>'
			. '<span class="' . esc_attr( $val_cls ) . '">' . esc_html( (string) $value ) . $suffix_html . '</span></div>';
	}

	/** Renders a single dot-legend item for the SSL expiry horizon mini-chart. */
	private static function legend_item_html( string $label, int $count, string $tone ): string {
		$cls = 'dm-vc-legend-item' . ( 0 === $count ? ' is-zero' : '' );
		return '<span class="' . esc_attr( $cls ) . '"><i class="dm-vc-dot dm-vc-dot--' . esc_attr( $tone ) . '" aria-hidden="true"></i>'
			. '<span class="dm-vc-legend-lbl">' . esc_html( $label ) . '</span>'
			. '<span class="dm-vc-legend-num">' . esc_html( (string) $count ) . '</span></span>';
	}

	/** Renders the upgraded SSL column cell with an inline 56px runway capsule bar. */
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
		$fill_var  = 'warn' === $tone ? 'var(--dm-vc-warn)' : ( 'bad' === $tone ? 'var(--dm-vc-bad)' : 'var(--dm-vc-ok)' );
		$bar_svg   = '<svg data-wenpai-art="1" class="dm-vc-runway-svg" width="56" height="6" viewBox="0 0 56 6" aria-hidden="true">'
			. '<rect x="0" y="0" width="56" height="6" rx="3" fill="var(--dm-vc-track)"/>'
			. sprintf( '<rect x="0" y="0" width="%.1f" height="6" rx="3" fill="%s"/>', $fill_w, $fill_var ) . '</svg>';
		$date_html = '' !== $exp_date ? '<span class="dm-vc-ssl-date">' . esc_html( $exp_date ) . '</span>' : '';
		return '<div class="dm-vc-ssl-runway">' . $bar_svg . '<span class="dm-vc-ssl-text is-' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>' . $date_html . '</div>';
	}

	/**
	 * Renders the compact Domain Topology & Primary Ratio Strip for Tab 1 (`domains`).
	 * Returns empty string when 0 domains are mapped so the empty state stays progressive.
	 */
	public static function domains_topology_strip_html( $wpdb_handle ): string {
		if ( ! function_exists( 'dm_table_exists' ) || ! dm_table_exists( 'domains' ) || ! is_object( $wpdb_handle ) ) {
			return '';
		}
		$tables   = dm_get_table_names();
		$all_rows = (array) $wpdb_handle->get_results( "SELECT blog_id, domain, active FROM {$tables['domains']} ORDER BY blog_id ASC, active DESC" );
		$total    = count( $all_rows );
		if ( $total < 1 ) {
			return '';
		}

		$sites   = array();
		$primary = 0;
		foreach ( $all_rows as $row ) {
			$sites[ (int) ( $row->blog_id ?? 0 ) ] = true;
			if ( ! empty( $row->active ) ) {
				++$primary;
			}
		}
		$alias   = max( 0, $total - $primary );
		$gap     = ( $primary > 0 && $alias > 0 ) ? 3.0 : 0.0;
		$prim_w  = $primary > 0 ? max( 6.0, round( ( $primary / $total ) * ( 144.0 - $gap ), 2 ) ) : 0.0;
		$alias_w = $alias > 0 ? max( 6.0, 144.0 - $prim_w - $gap ) : 0.0;

		$emblem = '<svg data-wenpai-art="1" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--wenpai-accent, #3858e9)" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
			. '<circle cx="12" cy="12" r="9"/><path d="M3.6 9h16.8M3.6 15h16.8"/><path d="M12 3a13.5 13.5 0 0 1 0 18M12 3a13.5 13.5 0 0 0 0 18"/></svg>';

		$ratio_svg = '<svg data-wenpai-art="1" class="dm-vc-ratio-bar" width="144" height="6" viewBox="0 0 144 6" aria-hidden="true"><rect x="0" y="0" width="144" height="6" rx="3" fill="var(--dm-vc-track)"/>';
		if ( $primary > 0 ) {
			$ratio_svg .= sprintf( '<rect x="0" y="0" width="%.2f" height="6" rx="3" fill="var(--dm-vc-accent)"/>', $prim_w );
		}
		if ( $alias > 0 ) {
			$ratio_svg .= sprintf( '<rect x="%.2f" y="0" width="%.2f" height="6" rx="3" fill="var(--dm-vc-track-strong)"/>', $primary > 0 ? $prim_w + $gap : 0.0, $alias_w );
		}
		$ratio_svg .= '</svg>';

		$summary = sprintf( __( '共 %1$d 条映射 · 覆盖 %2$d 个站点 · 主域 %3$d 个', 'wp-domain-mapping' ), $total, count( $sites ), $primary );
		$ratio   = sprintf( __( '主域 %1$d · 别名 %2$d', 'wp-domain-mapping' ), $primary, $alias );
		return '<div class="dm-vc-topology"><div class="dm-vc-topology-lead"><span class="dm-vc-emblem" aria-hidden="true">' . $emblem . '</span>'
			. '<span class="dm-vc-topology-text">' . esc_html( $summary ) . '</span></div>'
			. '<div class="dm-vc-topology-ratio">' . $ratio_svg . '<span class="dm-vc-ratio-meta">' . esc_html( $ratio ) . '</span></div></div>';
	}

	/** Renders the minimalist native SVG Dual-Host Architecture Diagram card (Tab 3). */
	public static function render_dual_host_diagram_card( array $policy, array $site_map, $wpdb_handle = null ): void {
		if ( null === $wpdb_handle && isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
			$wpdb_handle = $GLOBALS['wpdb'];
		}
		$enabled        = ! empty( $policy['enabled'] );
		$block_login    = ! empty( $policy['block_public_login'] );
		$force_https    = ! empty( $policy['force_admin_https'] );
		$net_admin_host = trim( (string) ( $policy['network_admin_host'] ?? '' ) );
		$public_sample  = 'shop.wenpai.org';
		if ( is_object( $wpdb_handle ) && function_exists( 'dm_table_exists' ) && dm_table_exists( 'domains' ) ) {
			$tables = dm_get_table_names();
			$rows   = (array) $wpdb_handle->get_results( "SELECT domain FROM {$tables['domains']} ORDER BY active DESC, blog_id ASC LIMIT 1" );
			if ( ! empty( $rows ) && ! empty( $rows[0]->domain ) ) {
				$public_sample = (string) $rows[0]->domain;
			}
		}
		$admin_sample = 'admin.wenpai.org';
		if ( '' !== $net_admin_host && 'original' !== $net_admin_host ) {
			$admin_sample = $net_admin_host;
		} elseif ( ! empty( $site_map ) ) {
			$first = reset( $site_map );
			if ( is_string( $first ) && '' !== trim( $first ) ) {
				$admin_sample = trim( $first );
			}
		}
		$public_sample = strlen( $public_sample ) > 28 ? substr( $public_sample, 0, 25 ) . '...' : $public_sample;
		$admin_sample  = strlen( $admin_sample ) > 28 ? substr( $admin_sample, 0, 25 ) . '...' : $admin_sample;

		$pill_html = Wenpai_Admin_UI::pill_html( array(
			'text'  => $enabled ? __( '双域隔离生效中', 'wp-domain-mapping' ) : __( '当前为默认单域路由', 'wp-domain-mapping' ),
			'state' => $enabled ? 'ok' : '',
		) );
		Wenpai_Admin_UI::card_open( array(
			'title'             => __( '双域流量路由拓扑', 'wp-domain-mapping' ),
			'tile'              => false,
			'class'             => 'dm-vc-dh-card',
			'head_actions_html' => $pill_html,
		) );

		$pub_stroke   = $enabled ? 'var(--dm-vc-ok)' : 'var(--wenpai-line-strong)';
		$pub_fill     = $enabled ? 'var(--dm-vc-ok-soft)' : 'var(--dm-vc-surface)';
		$adm_stroke   = $enabled ? 'var(--wenpai-accent, #3858e9)' : 'var(--wenpai-line-strong)';
		$adm_fill     = $enabled ? 'var(--dm-vc-accent-soft)' : 'var(--dm-vc-surface)';
		$guard_stroke = ( $block_login && $enabled ) ? 'var(--dm-vc-warn)' : 'var(--wenpai-line-strong)';
		$guard_label  = $block_login ? __( '拦截前台登录 → 跳转后台主机', 'wp-domain-mapping' ) : __( '未开启前台登录拦截', 'wp-domain-mapping' );
		$admin_proto  = $force_https ? __( '强制 HTTPS', 'wp-domain-mapping' ) : 'HTTPS';

		echo '<div class="dm-vc-dh-diagram"><svg data-wenpai-art="1" class="dm-vc-dh-svg" viewBox="0 0 780 212" role="img" aria-label="' . esc_attr( __( '前后台双域流量路由架构示意图', 'wp-domain-mapping' ) ) . '">';
		echo '<rect x="12" y="18" width="166" height="64" rx="10" fill="var(--wenpai-card)" stroke="var(--wenpai-line-card)" stroke-width="1"/>'
			. '<circle cx="36" cy="50" r="11" fill="var(--dm-vc-surface)"/><circle cx="36" cy="50" r="6" fill="none" stroke="var(--wenpai-ink-2)" stroke-width="1.4"/>'
			. '<line x1="30" y1="50" x2="42" y2="50" stroke="var(--wenpai-ink-2)" stroke-width="1.2"/>'
			. '<text x="56" y="45" font-size="13" fill="var(--wenpai-ink)">' . esc_html__( '访客浏览器', 'wp-domain-mapping' ) . '</text>'
			. '<text x="56" y="63" font-size="11" fill="var(--wenpai-ink-3)">' . esc_html__( '公开内容请求', 'wp-domain-mapping' ) . '</text>';
		echo '<line x1="178" y1="50" x2="244" y2="50" stroke="' . $pub_stroke . '" stroke-width="1.5"/>'
			. '<polyline points="239,45 245,50 239,55" fill="none" stroke="' . $pub_stroke . '" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>'
			. '<text x="211" y="42" text-anchor="middle" font-size="10.5" fill="var(--wenpai-ink-3)">HTTPS</text>';
		echo '<rect x="248" y="12" width="248" height="76" rx="10" fill="' . $pub_fill . '" stroke="' . $pub_stroke . '" stroke-width="1.2"/>'
			. '<text x="266" y="35" font-size="12" fill="var(--wenpai-ink-2)">' . esc_html__( '公开映射域名', 'wp-domain-mapping' ) . '</text>'
			. '<rect x="412" y="21" width="70" height="20" rx="10" fill="var(--wenpai-card)"/>'
			. '<text x="447" y="34.5" text-anchor="middle" font-size="10.5" fill="var(--dm-vc-ok-ink)">' . esc_html__( 'HTTPS 前台', 'wp-domain-mapping' ) . '</text>'
			. '<text x="266" y="60" font-size="13.5" font-family="var(--wenpai-font-mono)" fill="var(--wenpai-ink)">' . esc_html( $public_sample ) . '</text>'
			. '<text x="266" y="77" font-size="11" fill="var(--wenpai-ink-3)">' . esc_html__( '独立品牌展示 · 不暴露管理入口', 'wp-domain-mapping' ) . '</text>';
		echo '<line x1="496" y1="50" x2="564" y2="50" stroke="' . $pub_stroke . '" stroke-width="1.5"/>'
			. '<polyline points="559,45 565,50 559,55" fill="none" stroke="' . $pub_stroke . '" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>'
			. '<rect x="568" y="18" width="200" height="64" rx="10" fill="var(--wenpai-card)" stroke="var(--wenpai-line-card)" stroke-width="1"/>'
			. '<text x="586" y="45" font-size="13" fill="var(--wenpai-ink)">' . esc_html__( '子站公开前台', 'wp-domain-mapping' ) . '</text>'
			. '<text x="586" y="63" font-size="11" fill="var(--wenpai-ink-3)">' . esc_html__( '对外页面渲染与独立 SEO', 'wp-domain-mapping' ) . '</text>';

		echo '<line x1="372" y1="88" x2="372" y2="122" stroke="' . $guard_stroke . '" stroke-width="1.3" stroke-dasharray="3 3"/>'
			. '<polyline points="368,117 372,123 376,117" fill="none" stroke="' . $guard_stroke . '" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/>'
			. '<rect x="384" y="95" width="186" height="22" rx="11" fill="var(--dm-vc-surface)" stroke="var(--wenpai-line-soft)" stroke-width="1"/>'
			. '<text x="477" y="109.5" text-anchor="middle" font-size="10.5" fill="var(--wenpai-ink-2)">' . esc_html( $guard_label ) . '</text>';

		echo '<rect x="12" y="130" width="166" height="64" rx="10" fill="var(--wenpai-card)" stroke="var(--wenpai-line-card)" stroke-width="1"/>'
			. '<circle cx="36" cy="162" r="11" fill="var(--dm-vc-accent-soft)"/>'
			. '<path d="M36 156l5 2.4v3.4c0 3-2.1 5.4-5 6.2-2.9-.8-5-3.2-5-6.2v-3.4L36 156z" fill="none" stroke="var(--wenpai-accent, #3858e9)" stroke-width="1.4" stroke-linejoin="round"/>'
			. '<text x="56" y="157" font-size="13" fill="var(--wenpai-ink)">' . esc_html__( '站点管理员', 'wp-domain-mapping' ) . '</text>'
			. '<text x="56" y="175" font-size="11" fill="var(--wenpai-ink-3)">' . esc_html__( '登录与后台运维', 'wp-domain-mapping' ) . '</text>';
		echo '<line x1="178" y1="162" x2="244" y2="162" stroke="' . $adm_stroke . '" stroke-width="1.5"/>'
			. '<polyline points="239,157 245,162 239,167" fill="none" stroke="' . $adm_stroke . '" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>'
			. '<text x="211" y="154" text-anchor="middle" font-size="10.5" fill="var(--wenpai-ink-3)">' . esc_html( $admin_proto ) . '</text>';
		echo '<rect x="248" y="124" width="248" height="76" rx="10" fill="' . $adm_fill . '" stroke="' . $adm_stroke . '" stroke-width="1.2"/>'
			. '<text x="266" y="147" font-size="12" fill="var(--wenpai-ink-2)">' . esc_html__( '独立后台主机', 'wp-domain-mapping' ) . '</text>'
			. '<rect x="404" y="133" width="78" height="20" rx="10" fill="var(--wenpai-card)"/>'
			. '<text x="443" y="146.5" text-anchor="middle" font-size="10.5" fill="var(--wenpai-accent, #3858e9)">' . esc_html__( '隔离 wp-admin', 'wp-domain-mapping' ) . '</text>'
			. '<text x="266" y="172" font-size="13.5" font-family="var(--wenpai-font-mono)" fill="var(--wenpai-ink)">' . esc_html( $admin_sample ) . '</text>'
			. '<text x="266" y="189" font-size="11" fill="var(--wenpai-ink-3)">' . esc_html__( '受控管理入口 · 避免跨域会话冲突', 'wp-domain-mapping' ) . '</text>';
		echo '<line x1="496" y1="162" x2="564" y2="162" stroke="' . $adm_stroke . '" stroke-width="1.5"/>'
			. '<polyline points="559,157 565,162 559,167" fill="none" stroke="' . $adm_stroke . '" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>'
			. '<rect x="568" y="130" width="200" height="64" rx="10" fill="var(--wenpai-card)" stroke="var(--wenpai-line-card)" stroke-width="1"/>'
			. '<text x="586" y="157" font-size="13" fill="var(--wenpai-ink)">' . esc_html__( '受控管理后台', 'wp-domain-mapping' ) . '</text>'
			. '<text x="586" y="175" font-size="11" fill="var(--wenpai-ink-3)">' . esc_html__( 'wp-admin 与登录会话隔离', 'wp-domain-mapping' ) . '</text>';
		echo '</svg></div>';

		echo '<div class="dm-vc-dh-meta">'
			. '<span>' . esc_html__( '前台登录拦截：', 'wp-domain-mapping' ) . esc_html( $block_login ? __( '已开启', 'wp-domain-mapping' ) : __( '未开启', 'wp-domain-mapping' ) ) . '</span>'
			. '<span>' . esc_html__( '后台强制 HTTPS：', 'wp-domain-mapping' ) . esc_html( $force_https ? __( '已开启', 'wp-domain-mapping' ) : __( '未开启', 'wp-domain-mapping' ) ) . '</span>'
			. '<span>' . esc_html( sprintf( __( '单站主机覆盖：%d 个站点', 'wp-domain-mapping' ), count( $site_map ) ) ) . '</span></div>';
		Wenpai_Admin_UI::card_close();
	}
}
