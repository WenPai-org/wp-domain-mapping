<?php
/**
 * Multisite Dashboard widget integration for WP Domain Mapping.
 *
 * Contributes both a Network Admin domain mapping overview card and a
 * Subsite mapped-domain status card via `wpmu_dashboard_register_widgets`.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_Domain_Mapping_Dashboard_Widgets {

	/**
	 * Registers widget contribution hooks.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'wpmu_dashboard_register_widgets', array( __CLASS__, 'register_widgets' ) );
		}
	}

	/**
	 * Registers network and subsite cards in WP Multisite Dashboard.
	 *
	 * @return void
	 */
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
				'description'     => __( '查看全网已绑定独立域名、主域数量与近期映射列表。', 'wp-domain-mapping' ),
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

	/**
	 * Renders the Network Admin domain mapping overview widget.
	 *
	 * @return void
	 */
	public static function render_network_widget(): void {
		global $wpdb;

		$total     = 0;
		$primaries = 0;
		$sites     = 0;
		$recent    = array();

		if ( isset( $wpdb ) && is_object( $wpdb ) && defined( 'WP_DOMAIN_MAPPING_TABLE_DOMAINS' ) ) {
			$table = $wpdb->base_prefix . WP_DOMAIN_MAPPING_TABLE_DOMAINS;
			$has   = function_exists( 'dm_table_exists' ) ? dm_table_exists( 'domains' ) : true;
			if ( $has ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$stats = $wpdb->get_row( "SELECT COUNT(*) AS total, SUM(CASE WHEN active = 1 THEN 1 ELSE 0 END) AS primaries, COUNT(DISTINCT blog_id) AS sites FROM `{$table}`" );
				if ( $stats ) {
					$total     = (int) ( $stats->total ?? 0 );
					$primaries = (int) ( $stats->primaries ?? 0 );
					$sites     = (int) ( $stats->sites ?? 0 );
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = $wpdb->get_results( "SELECT blog_id, domain, active FROM `{$table}` ORDER BY id DESC LIMIT 4" );
				if ( is_array( $rows ) ) {
					$recent = $rows;
				}
			}
		}

		$url = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
			? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->page_url( array( 'tab' => 'domains' ) )
			: ( function_exists( 'network_admin_url' ) ? add_query_arg( array( 'page' => 'domain-mapping', 'tab' => 'domains' ), network_admin_url( 'settings.php' ) ) : '' );

		echo '<dl class="wpmud-env-grid is-three">';
		echo '<div class="wpmud-env-cell"><dt>' . esc_html__( '已映射域名', 'wp-domain-mapping' ) . '</dt><dd' . ( 0 === $total ? ' class="is-zero"' : '' ) . '>' . esc_html( (string) $total ) . '</dd></div>';
		echo '<div class="wpmud-env-cell"><dt>' . esc_html__( '主域名数', 'wp-domain-mapping' ) . '</dt><dd' . ( 0 === $primaries ? ' class="is-zero"' : '' ) . '>' . esc_html( (string) $primaries ) . '</dd></div>';
		echo '<div class="wpmud-env-cell"><dt>' . esc_html__( '覆盖站点数', 'wp-domain-mapping' ) . '</dt><dd' . ( 0 === $sites ? ' class="is-zero"' : '' ) . '>' . esc_html( (string) $sites ) . '</dd></div>';
		echo '</dl>';

		if ( empty( $recent ) ) {
			echo '<p class="wpmud-todo-empty">' . esc_html__( '尚未为子站绑定独立域名，可在域名管理中添加映射记录。', 'wp-domain-mapping' ) . '</p>';
		} else {
			echo '<ul class="wpmud-activity-list">';
			foreach ( $recent as $row ) {
				$badge_class = ! empty( $row->active ) ? 'wpmud-pill is-ok' : 'wpmud-pill is-mute';
				$badge_text  = ! empty( $row->active ) ? __( '主域', 'wp-domain-mapping' ) : __( '别名', 'wp-domain-mapping' );
				echo '<li class="wpmud-activity-row">';
				echo '<span class="wpmud-activity-main"><span>' . esc_html( (string) $row->domain ) . '</span><span class="wpmud-todo-empty">#' . esc_html( (string) (int) $row->blog_id ) . '</span></span>';
				echo '<span class="' . esc_attr( $badge_class ) . '">' . esc_html( $badge_text ) . '</span>';
				echo '</li>';
			}
			echo '</ul>';
		}

		if ( '' !== $url ) {
			$display = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
				? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->resolve_display()
				: array( 'name' => __( '文派多站点域名绑定', 'wp-domain-mapping' ), 'hide_vendor_links' => false );
			$foot_note = ! empty( $display['hide_vendor_links'] )
				? ''
				: sprintf( __( '由%s提供', 'wp-domain-mapping' ), (string) $display['name'] );
			echo '<div class="wpmud-box-foot-row"><span class="wpmud-todo-empty">' . esc_html( $foot_note ) . '</span>';
			echo '<a class="wpmud-text-link" href="' . esc_url( $url ) . '">' . esc_html__( '管理独立域名', 'wp-domain-mapping' ) . ' &rsaquo;</a></div>';
		}
	}

	/**
	 * Renders the Subsite dashboard domain mapping card.
	 *
	 * @return void
	 */
	public static function render_subsite_widget(): void {
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$domains = function_exists( 'dm_get_domains_by_blog_id' ) ? dm_get_domains_by_blog_id( $blog_id ) : array();
		if ( ! is_array( $domains ) ) {
			$domains = array();
		}

		$primary = '';
		$aliases = array();
		foreach ( $domains as $row ) {
			$host = is_object( $row ) ? (string) ( $row->domain ?? '' ) : '';
			if ( '' === $host ) {
				continue;
			}
			if ( ! empty( $row->active ) && '' === $primary ) {
				$primary = $host;
			} else {
				$aliases[] = $host;
			}
		}

		$manage_url = function_exists( 'admin_url' ) && function_exists( 'get_site_option' ) && get_site_option( 'dm_user_settings' )
			? admin_url( 'tools.php?page=domainmapping' )
			: '';

		if ( '' === $primary && empty( $aliases ) ) {
			echo '<p class="wpmud-todo-empty">' . esc_html__( '当前站点使用默认网络地址，尚未绑定独立域名。', 'wp-domain-mapping' ) . '</p>';
		} else {
			$alias_count = count( $aliases );
			echo '<dl class="wpmud-env-grid">';
			echo '<div class="wpmud-env-cell"><dt>' . esc_html__( '当前主域名', 'wp-domain-mapping' ) . '</dt><dd>' . esc_html( '' !== $primary ? $primary : '—' ) . '</dd></div>';
			echo '<div class="wpmud-env-cell"><dt>' . esc_html__( '附加别名域', 'wp-domain-mapping' ) . '</dt><dd' . ( 0 === $alias_count ? ' class="is-zero"' : '' ) . '>' . esc_html( (string) $alias_count ) . '</dd></div>';
			echo '</dl>';
		}

		if ( '' !== $manage_url ) {
			echo '<div class="wpmud-box-foot-row"><span class="wpmud-todo-empty">' . esc_html__( '域名解析生效后自动同步', 'wp-domain-mapping' ) . '</span>';
			echo '<a class="wpmud-text-link" href="' . esc_url( $manage_url ) . '">' . esc_html__( '域名绑定设置', 'wp-domain-mapping' ) . ' &rsaquo;</a></div>';
		}
	}
}
