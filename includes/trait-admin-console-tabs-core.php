<?php
/**
 * Core console tabs (`domains` with list/logs subnav, and `dual-host`) for WP Domain Mapping 4.0 Shell.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Console_Tabs_Core_Trait {

	/** Tab 1: Domains & operation logs (`list` | `logs`). */
	private function render_domains_tab( string $default_section = '' ): void {
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only subnav selector.
		$raw_sec = isset( $_GET['section'] ) ? sanitize_key( (string) wp_unslash( $_GET['section'] ) ) : $default_section;
		$section = in_array( $raw_sec, array( 'list', 'logs' ), true ) ? $raw_sec : 'list';

		Wenpai_Admin_UI::subnav( array(
			'current' => $section,
			'items'   => array(
				array( 'id' => 'list', 'label' => __( '映射列表', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'domains', 'section' => 'list' ) ) ),
				array( 'id' => 'logs', 'label' => __( '操作日志', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'domains', 'section' => 'logs' ) ) ),
			),
		) );

		if ( 'logs' === $section ) {
			$this->render_domains_logs_section();
		} else {
			$this->render_domains_list_section();
		}
	}

	/** Sub-view 1a: Domain mapping list with add form, inline filter bar, pagination, primary toggle & confirm gate. */
	private function render_domains_list_section(): void {
		global $wpdb;
		$this->render_sunrise_banner_if_needed();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search, filter & pagination.
		$search      = isset( $_GET['s'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_blog = isset( $_GET['blog_id'] ) ? absint( $_GET['blog_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_act  = isset( $_GET['active'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['active'] ) ) : '';
		$filter_act  = in_array( $filter_act, array( '0', '1' ), true ) ? $filter_act : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged       = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page    = isset( $_GET['per_page'] ) ? max( 1, min( 200, absint( $_GET['per_page'] ) ) ) : 20;
		$offset      = ( $paged - 1 ) * $per_page;

		$rows_data = array();
		$total     = 0;
		if ( dm_table_exists( 'domains' ) ) {
			$tables = dm_get_table_names();
			$where  = array();
			if ( '' !== $search ) {
				$like    = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $search ) : $search;
				$where[] = $wpdb->prepare( 'domain LIKE %s', '%' . $like . '%' );
			}
			if ( $filter_blog > 0 ) {
				$where[] = $wpdb->prepare( 'blog_id = %d', $filter_blog );
			}
			if ( '' !== $filter_act ) {
				$where[] = $wpdb->prepare( 'active = %d', (int) $filter_act );
			}
			$where_sql = ! empty( $where ) ? ' WHERE ' . implode( ' AND ', $where ) : '';
			$total     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tables['domains']}{$where_sql}" );
			$rows_data = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$tables['domains']}{$where_sql} ORDER BY blog_id ASC, active DESC, domain ASC LIMIT %d OFFSET %d",
					$per_page,
					$offset
				)
			);
		}

		$sites_raw   = function_exists( 'get_sites' ) ? (array) get_sites( array( 'number' => 51, 'orderby' => 'id', 'order' => 'ASC' ) ) : array();
		$many_sites  = count( $sites_raw ) > 50;
		$sites_list  = $many_sites ? array_slice( $sites_raw, 0, 50 ) : $sites_raw;
		$post_url    = $this->page_url( array( 'tab' => 'domains', 'section' => 'list' ) );
		$nonce_add   = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';
		$idn_pattern = '^[a-zA-Z0-9\u00A0-\uFFFF]([a-zA-Z0-9\u00A0-\uFFFF-]*[a-zA-Z0-9\u00A0-\uFFFF])?(\.[a-zA-Z0-9\u00A0-\uFFFF]([a-zA-Z0-9\u00A0-\uFFFF-]*[a-zA-Z0-9\u00A0-\uFFFF])?)+$';
		$no_primary  = 1 === (int) get_site_option( 'dm_no_primary_domain', 0 );

		echo '<div class="wenpai-stack wenpai-measure-wide">';
		Wenpai_Admin_UI::card_open( array( 'title' => __( '新增域名映射', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '" class="dm-inline-form">';
		echo $nonce_add; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="add_domain">';
		echo '<div class="dm-switch-list">';

		$site_sel_name = $many_sites ? 'site_select' : 'blog_id';
		$site_select   = '<select id="dm-add-site" name="' . esc_attr( $site_sel_name ) . '" class="dm-row-input dm-site-select"' . ( $many_sites ? '' : ' required' ) . '>';
		$site_select  .= '<option value="">' . esc_html__( '请选择目标子站', 'wp-domain-mapping' ) . '</option>';
		$main_site_id   = function_exists( 'get_main_site_id' ) ? (int) get_main_site_id() : 1;
		$site_names_map = $this->get_cached_site_names( array_merge( array_map( static fn( $s ) => (int) ( $s->blog_id ?? 0 ), $sites_list ), array_map( static fn( $r ) => (int) ( $r->blog_id ?? 0 ), $rows_data ) ) );
		foreach ( $sites_list as $site_obj ) {
			$sid          = (int) ( $site_obj->blog_id ?? 0 );
			if ( $sid === $main_site_id ) {
				continue;
			}
			$sdom         = (string) ( $site_obj->domain ?? '' );
			$spath        = (string) ( $site_obj->path ?? '/' );
			$sname        = (string) ( $site_names_map[ $sid ] ?? '' );
			$label        = '#' . $sid . ' ' . ( '' !== $sname ? $sname . ' (' . $sdom . $spath . ')' : $sdom . $spath );
			$site_select .= '<option value="' . esc_attr( (string) $sid ) . '"' . selected( $filter_blog, $sid, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$site_select .= '</select>';
		$site_tip     = $many_sites ? __( '下拉展示前 50 个子站；超出数量可在下方直接填写站点 ID。', 'wp-domain-mapping' ) : '';
		echo $this->control_row_html( 'dm-add-site', __( '目标子站', 'wp-domain-mapping' ), $site_select, $site_tip ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		if ( $many_sites ) {
			$bid_input = '<input type="number" id="dm-add-blog-id" name="blog_id" class="dm-row-input dm-blog-id-input" min="1" required value="' . esc_attr( $filter_blog > 0 ? (string) $filter_blog : '' ) . '" placeholder="2">';
			echo $this->control_row_html( 'dm-add-blog-id', __( '站点 ID', 'wp-domain-mapping' ), $bid_input, __( '网络子站超过 50 个时，可直接输入目标站点 ID。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		$dom_input = '<input type="text" id="dm-add-domain" name="domain" class="dm-row-input" required pattern="' . esc_attr( $idn_pattern ) . '" placeholder="shop.wenpai.org">';
		echo $this->control_row_html( 'dm-add-domain', __( '独立域名', 'wp-domain-mapping' ), $dom_input, __( '不含协议头的纯域名，支持多级子域与国际化域名。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo $this->switch_row_html( 'dm-add-active', 'active', __( '设为站点主域名', 'wp-domain-mapping' ), true, __( '开启后将该域名设为主域，其余绑定域作为别名访问。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
		Wenpai_Admin_UI::card_foot( array(
			'start'   => true,
			'meta'    => $no_primary ? __( '当前已开启「禁止自动跳转至主域」，所有绑定域名可并行访问。', 'wp-domain-mapping' ) : __( '绑定后请在 DNS 解析指南中完成 CNAME 或 A 记录指向。', 'wp-domain-mapping' ),
			'actions' => array(
				array( 'type' => 'submit', 'variant' => 'primary', 'label' => __( '添加映射', 'wp-domain-mapping' ) ),
			),
		) );
		echo '</form>';
		Wenpai_Admin_UI::card_close();

		$filter_action = strtok( $post_url, '?' );
		$has_filters   = ( '' !== $search || $filter_blog > 0 || '' !== $filter_act );
		Wenpai_Admin_UI::card_open( array( 'title' => sprintf( __( '已绑定域名（共 %d 条）', 'wp-domain-mapping' ), $total ), 'tile' => false ) );
		if ( $total > 0 || $has_filters ) {
			echo '<form method="get" action="' . esc_url( (string) $filter_action ) . '" class="dm-filter-bar">';
			echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
			echo '<input type="hidden" name="tab" value="domains">';
			echo '<input type="hidden" name="section" value="list">';
			echo '<div class="dm-filter-inline">';
			echo '<label class="dm-field"><span class="dm-field__label">' . esc_html__( '域名关键字', 'wp-domain-mapping' ) . '</span><input type="text" name="s" value="' . esc_attr( $search ) . '" placeholder="wenpai.org"></label>';
			echo '<label class="dm-field"><span class="dm-field__label">' . esc_html__( '按站点 ID 筛选', 'wp-domain-mapping' ) . '</span><input type="number" name="blog_id" min="1" value="' . esc_attr( $filter_blog > 0 ? (string) $filter_blog : '' ) . '" placeholder="全部"></label>';
			echo '<label class="dm-field"><span class="dm-field__label">' . esc_html__( '主域角色', 'wp-domain-mapping' ) . '</span><select name="active">'
				. '<option value="">' . esc_html__( '全部角色', 'wp-domain-mapping' ) . '</option>'
				. '<option value="1"' . selected( $filter_act, '1', false ) . '>' . esc_html__( '仅主域', 'wp-domain-mapping' ) . '</option>'
				. '<option value="0"' . selected( $filter_act, '0', false ) . '>' . esc_html__( '仅别名', 'wp-domain-mapping' ) . '</option>'
				. '</select></label>';
			echo '<div class="dm-filter-actions">';
			echo '<button type="submit" class="btn btn-secondary">' . esc_html__( '搜索', 'wp-domain-mapping' ) . '</button>';
			if ( $has_filters ) {
				echo '<a class="btn btn-ghost" href="' . esc_url( $post_url ) . '">' . esc_html__( '重置筛选', 'wp-domain-mapping' ) . '</a>';
			}
			echo '</div></div></form>';
		}

		$table_rows = array();
		foreach ( $rows_data as $item ) {
			$bid        = (int) $item->blog_id;
			$dom        = (string) $item->domain;
			$is_primary = ! empty( $item->active );
			$sname      = (string) ( $site_names_map[ $bid ] ?? '' );
			$site_cell  = '' !== $sname ? '#' . $bid . ' ' . $sname : '#' . $bid;
			$health     = dm_get_health_result( $dom );
			$h_pill     = is_array( $health )
				? Wenpai_Admin_UI::pill_html( array( 'text' => dm_is_domain_healthy( $dom ) ? __( '正常', 'wp-domain-mapping' ) : __( '异常', 'wp-domain-mapping' ), 'state' => dm_is_domain_healthy( $dom ) ? 'ok' : 'bad' ) )
				: Wenpai_Admin_UI::pill_html( array( 'text' => __( '未检测', 'wp-domain-mapping' ), 'state' => '' ) );

			$actions = '<div class="dm-row-actions">';
			if ( ! $is_primary ) {
				$actions .= '<form method="post" action="' . esc_url( $post_url ) . '">' . $nonce_add
					. '<input type="hidden" name="wpdm_console_action" value="set_primary">'
					. '<input type="hidden" name="blog_id" value="' . esc_attr( (string) $bid ) . '">'
					. '<input type="hidden" name="domain" value="' . esc_attr( $dom ) . '">'
					. '<button type="submit" class="btn btn-ghost">' . esc_html__( '设为主域', 'wp-domain-mapping' ) . '</button></form>';
			}
			$del_confirm = Wenpai_Admin_UI::confirm_attrs(
				sprintf( __( '确认解除站点 #%1$d 的域名映射 %2$s？解除后原访问地址将停止解析到该子站。', 'wp-domain-mapping' ), $bid, $dom ),
				array( 'title' => __( '确认解除映射', 'wp-domain-mapping' ), 'danger' => true, 'ok_label' => __( '确认解除', 'wp-domain-mapping' ) )
			);
			$actions .= '<form method="post" action="' . esc_url( $post_url ) . '">' . $nonce_add
				. '<input type="hidden" name="wpdm_console_action" value="delete_domain">'
				. '<input type="hidden" name="domain" value="' . esc_attr( $dom ) . '">'
				. '<button type="submit" class="btn btn-ghost"' . $del_confirm . '>' . esc_html__( '解除映射', 'wp-domain-mapping' ) . '</button></form>';
			$actions .= '</div>';

			$dom_html = method_exists( 'Wenpai_Admin_UI', 'external_link_html' )
				? Wenpai_Admin_UI::external_link_html( dm_ensure_protocol( $dom ), $dom )
				: '<a href="' . esc_url( dm_ensure_protocol( $dom ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $dom ) . ' ↗</a>';
			$table_rows[] = array(
				'blog_id' => $site_cell,
				'domain'  => array( 'html' => $dom_html ),
				'primary' => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => $is_primary ? __( '主域', 'wp-domain-mapping' ) : __( '别名', 'wp-domain-mapping' ), 'state' => $is_primary ? 'ok' : '' ) ) ),
				'health'  => array( 'html' => $h_pill ),
				'actions' => array( 'html' => $actions ),
			);
		}

		if ( empty( $table_rows ) ) {
			$empty_args = array(
				'icon' => 'link',
				'text' => $has_filters ? __( '未找到符合条件的域名映射', 'wp-domain-mapping' ) : __( '尚未绑定独立域名', 'wp-domain-mapping' ),
				'meta' => $has_filters ? __( '可调整筛选关键字或重置条件后重新查询。', 'wp-domain-mapping' ) : __( '在上方选择目标子站并填写独立域名，提交后即可在此管理。', 'wp-domain-mapping' ),
			);
			if ( $has_filters ) {
				$empty_args['action'] = array( 'label' => __( '重置筛选', 'wp-domain-mapping' ), 'variant' => 'ghost', 'href' => $post_url );
			}
			Wenpai_Admin_UI::empty_state( $empty_args );
		} else {
			echo '<div class="wenpai-table-wrap">' . Wenpai_Admin_UI::table_html( array(
				'columns' => array(
					'blog_id' => __( '站点', 'wp-domain-mapping' ),
					'domain'  => __( '绑定域名', 'wp-domain-mapping' ),
					'primary' => __( '角色', 'wp-domain-mapping' ),
					'health'  => __( '健康状态', 'wp-domain-mapping' ),
					'actions' => __( '操作', 'wp-domain-mapping' ),
				),
				'rows'    => $table_rows,
			) ) . '</div>';
		}

		$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 1;
		if ( $total_pages > 1 ) {
			$base_q = array( 'tab' => 'domains', 'section' => 'list', 'per_page' => $per_page );
			if ( '' !== $search ) { $base_q['s'] = $search; }
			if ( $filter_blog > 0 ) { $base_q['blog_id'] = $filter_blog; }
			if ( '' !== $filter_act ) { $base_q['active'] = $filter_act; }
			echo '<div class="wenpai-row dm-pagination">';
			if ( $paged > 1 ) {
				echo '<a class="btn btn-ghost" href="' . esc_url( $this->page_url( array_merge( $base_q, array( 'paged' => $paged - 1 ) ) ) ) . '">' . esc_html__( '上一页', 'wp-domain-mapping' ) . '</a>';
			}
			echo '<span class="meta">' . esc_html( sprintf( __( '第 %1$d / %2$d 页（共 %3$d 条）', 'wp-domain-mapping' ), $paged, $total_pages, $total ) ) . '</span>';
			if ( $paged < $total_pages ) {
				echo '<a class="btn btn-ghost" href="' . esc_url( $this->page_url( array_merge( $base_q, array( 'paged' => $paged + 1 ) ) ) ) . '">' . esc_html__( '下一页', 'wp-domain-mapping' ) . '</a>';
			}
			echo '</div>';
		}
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}

	/** Sub-view 1b: Domain mapping operation audit logs (`wp_domain_mapping_logs`). */
	private function render_domains_logs_section(): void {
		global $wpdb;
		echo '<div class="wenpai-stack wenpai-measure-wide">';
		if ( ! dm_table_exists( 'logs' ) ) {
			Wenpai_Admin_UI::notice( array(
				'level' => 'warn',
				'text'  => __( '操作日志表尚未创建，请在「设置 → 环境自检」中修复数据表。', 'wp-domain-mapping' ),
			) );
			echo '<div class="wenpai-row"><a class="btn btn-primary" href="' . esc_url( $this->page_url( array( 'tab' => 'settings', 'section' => 'env' ) ) ) . '">' . esc_html__( '初始化表', 'wp-domain-mapping' ) . '</a></div>';
			echo '</div>';
			return;
		}

		$tables = dm_get_table_names();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only log pagination & filter.
		$action_filter = isset( $_GET['log_action'] ) ? sanitize_key( (string) wp_unslash( $_GET['log_action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged         = isset( $_GET['logs_paged'] ) ? max( 1, absint( $_GET['logs_paged'] ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page      = isset( $_GET['logs_per_page'] ) ? max( 1, min( 200, absint( $_GET['logs_per_page'] ) ) ) : 30;
		$offset        = ( $paged - 1 ) * $per_page;

		$where_sql = '' !== $action_filter ? $wpdb->prepare( ' WHERE action = %s', $action_filter ) : '';
		$total     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tables['logs']}{$where_sql}" );
		$logs      = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$tables['logs']}{$where_sql} ORDER BY timestamp DESC LIMIT %d OFFSET %d",
				$per_page,
				$offset
			)
		);
		$actions   = (array) $wpdb->get_col( "SELECT DISTINCT action FROM {$tables['logs']} ORDER BY action ASC" );
		$logs_url  = $this->page_url( array( 'tab' => 'domains', 'section' => 'logs' ) );

		Wenpai_Admin_UI::card_open( array( 'title' => sprintf( __( '域名变更操作日志（共 %d 条）', 'wp-domain-mapping' ), $total ), 'tile' => false ) );
		if ( $total > 0 || '' !== $action_filter ) {
			echo '<form method="get" action="' . esc_url( (string) strtok( $logs_url, '?' ) ) . '" class="dm-filter-bar">';
			echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
			echo '<input type="hidden" name="tab" value="domains">';
			echo '<input type="hidden" name="section" value="logs">';
			echo '<div class="dm-logs-filter-bar">';
			echo '<label for="dm-log-action-filter" class="dm-inline-label">' . esc_html__( '按动作筛选', 'wp-domain-mapping' ) . '</label>';
			echo '<select id="dm-log-action-filter" name="log_action" class="dm-inline-select">';
			echo '<option value="">' . esc_html__( '全部动作', 'wp-domain-mapping' ) . '</option>';
			foreach ( $actions as $act_item ) {
				$act_key = (string) $act_item;
				echo '<option value="' . esc_attr( $act_key ) . '"' . selected( $action_filter, $act_key, false ) . '>' . esc_html( dm_format_action_name( $act_key ) ) . '</option>';
			}
			echo '</select>';
			echo '<button type="submit" class="btn btn-secondary">' . esc_html__( '筛选', 'wp-domain-mapping' ) . '</button>';
			if ( '' !== $action_filter ) {
				echo '<a class="btn btn-ghost" href="' . esc_url( $logs_url ) . '">' . esc_html__( '清除', 'wp-domain-mapping' ) . '</a>';
			}
			echo '</div></form>';
		}

		$log_site_names = $this->get_cached_site_names( array_map( static fn( $e ) => (int) ( $e->blog_id ?? 0 ), $logs ) );
		$log_rows       = array();
		foreach ( $logs as $entry ) {
			$act   = (string) ( $entry->action ?? '' );
			$tone  = 'delete' === $act ? 'bad' : ( 'add' === $act || 'import' === $act ? 'ok' : '' );
			$bid   = (int) ( $entry->blog_id ?? 0 );
			$uid   = (int) ( $entry->user_id ?? 0 );
			$sname = (string) ( $log_site_names[ $bid ] ?? '' );
			$user  = ( $uid > 0 && function_exists( 'get_userdata' ) ) ? get_userdata( $uid ) : false;
			$uname = ( $user && ! empty( $user->user_login ) ) ? (string) $user->user_login : sprintf( __( '用户 #%d', 'wp-domain-mapping' ), $uid );

			$log_rows[] = array(
				'action' => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => dm_format_action_name( $act ), 'state' => $tone ) ) ),
				'site'   => '' !== $sname ? '#' . $bid . ' ' . $sname : '#' . $bid,
				'domain' => (string) ( $entry->domain ?? '' ),
				'user'   => $uname,
				'time'   => '' !== (string) ( $entry->timestamp ?? '' ) ? (string) $entry->timestamp : '—',
			);
		}

		if ( empty( $log_rows ) ) {
			Wenpai_Admin_UI::empty_state( array(
				'icon' => 'inbox',
				'text' => __( '还没有操作日志记录', 'wp-domain-mapping' ),
				'meta' => __( '新增、切换主域、解除映射或批量导入域名后，变更记录会自动归档至此。', 'wp-domain-mapping' ),
			) );
		} else {
			echo '<div class="wenpai-table-wrap">' . Wenpai_Admin_UI::table_html( array(
				'columns' => array(
					'action' => __( '动作', 'wp-domain-mapping' ),
					'site'   => __( '站点', 'wp-domain-mapping' ),
					'domain' => __( '域名', 'wp-domain-mapping' ),
					'user'   => __( '操作人', 'wp-domain-mapping' ),
					'time'   => array( 'label' => __( '操作时间', 'wp-domain-mapping' ), 'num' => true ),
				),
				'rows'    => $log_rows,
			) ) . '</div>';
		}

		$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 1;
		if ( $total_pages > 1 ) {
			$q_base = array( 'tab' => 'domains', 'section' => 'logs', 'logs_per_page' => $per_page );
			if ( '' !== $action_filter ) { $q_base['log_action'] = $action_filter; }
			echo '<div class="wenpai-row dm-pagination">';
			if ( $paged > 1 ) {
				echo '<a class="btn btn-ghost" href="' . esc_url( $this->page_url( array_merge( $q_base, array( 'logs_paged' => $paged - 1 ) ) ) ) . '">' . esc_html__( '上一页', 'wp-domain-mapping' ) . '</a>';
			}
			echo '<span class="meta">' . esc_html( sprintf( __( '第 %1$d / %2$d 页（共 %3$d 条）', 'wp-domain-mapping' ), $paged, $total_pages, $total ) ) . '</span>';
			if ( $paged < $total_pages ) {
				echo '<a class="btn btn-ghost" href="' . esc_url( $this->page_url( array_merge( $q_base, array( 'logs_paged' => $paged + 1 ) ) ) ) . '">' . esc_html__( '下一页', 'wp-domain-mapping' ) . '</a>';
			}
			echo '</div>';
		}
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}

	/** Tab 3: Public/Admin dual-host routing & WPICP isolation collaboration note. */
	private function render_dual_host_tab( bool $hide_wl = false ): void {
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		$policy     = WP_Domain_Mapping_Dual_Host::get_network_policy();
		$enabled    = ! empty( $policy['enabled'] );
		$raw_map    = get_site_option( WP_Domain_Mapping_Dual_Host::SITE_ADMIN_HOSTS_OPTION, array() );
		$site_map   = is_array( $raw_map ) ? $raw_map : array();
		$sites_raw  = function_exists( 'get_sites' ) ? (array) get_sites( array( 'number' => 51, 'orderby' => 'id', 'order' => 'ASC' ) ) : array();
		$many_sites = count( $sites_raw ) > 50;
		$sites_list = $many_sites ? array_slice( $sites_raw, 0, 50 ) : $sites_raw;
		$post_url   = $this->page_url( array( 'tab' => 'dual-host' ) );
		$nonce      = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';
		echo '<div class="wenpai-stack wenpai-measure-wide">';
		Wenpai_Admin_UI::card_open( array( 'title' => __( '全网双域路由策略', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="save_dual_host">';
		echo '<div class="dm-switch-list">';
		echo $this->switch_row_html( 'dm-dh-enabled', 'enabled', __( '启用全网前后台双域分离路由', 'wp-domain-mapping' ), $enabled, __( '开启后，公开访问走独立绑定域，后台管理统一走受信任后台主机。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="dm-when-group" data-wenpai-when="#dm-dh-enabled" data-wenpai-depends-on="enabled" data-wenpai-depends-value="1"' . ( $enabled ? '' : ' hidden inert' ) . '>';
		echo $this->input_row_html( 'dm-dh-host', 'network_admin_host', __( '默认后台主机模板', 'wp-domain-mapping' ), (string) ( $policy['network_admin_host'] ?? 'original' ), 'original', __( '支持填 original 沿用原始网络域、固定管理域名，或使用 {blog_id} / {subdomain} 变量。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-dh-block-login', 'block_public_login', __( '前台域名拦截登录并跳转后台主机', 'wp-domain-mapping' ), ! empty( $policy['block_public_login'] ), __( '访问前台公开域名的登录页或后台路径时自动重定向至后台主机。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-dh-force-https', 'force_admin_https', __( '后台主机强制使用 HTTPS', 'wp-domain-mapping' ), ! empty( $policy['force_admin_https'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-dh-redir-pub', 'redirect_public_from_admin_host', __( '访问后台主机前台路径时跳转公开域名', 'wp-domain-mapping' ), ! empty( $policy['redirect_public_from_admin_host'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$dh_sel_name = $many_sites ? 'site_select' : 'site_blog_id';
		$dh_select   = '<select id="dm-dh-site" name="' . esc_attr( $dh_sel_name ) . '" class="dm-row-input dm-site-select">';
		$dh_select  .= '<option value="">' . esc_html__( '可选：为单个子站指定后台主机', 'wp-domain-mapping' ) . '</option>';
		$dh_site_names = $this->get_cached_site_names( array_map( static fn( $s ) => (int) ( $s->blog_id ?? 0 ), $sites_list ) );
		foreach ( $sites_list as $site_obj ) {
			$sid        = (int) ( $site_obj->blog_id ?? 0 );
			$sname      = (string) ( $dh_site_names[ $sid ] ?? '' );
			$dh_select .= '<option value="' . esc_attr( (string) $sid ) . '">' . esc_html( '#' . $sid . ( '' !== $sname ? ' ' . $sname : '' ) ) . '</option>';
		}
		$dh_select .= '</select>';
		echo $this->control_row_html( 'dm-dh-site', __( '单站覆盖子站', 'wp-domain-mapping' ), $dh_select ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $many_sites ) {
			$dh_bid = '<input type="number" id="dm-dh-site-id" name="site_blog_id" class="dm-row-input dm-blog-id-input" min="1" placeholder="2">';
			echo $this->control_row_html( 'dm-dh-site-id', __( '覆盖站点 ID', 'wp-domain-mapping' ), $dh_bid ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo $this->input_row_html( 'dm-dh-site-host', 'site_admin_host', __( '单站独立后台主机', 'wp-domain-mapping' ), '', 'admin.wenpai.org', __( '为所选子站单独指定管理域名；留空提交或点击下方移除可恢复默认模板。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div></div>';
		Wenpai_Admin_UI::card_foot( array(
			'start'   => true,
			'meta'    => __( '保存后作用于全网子站前后台访问路由', 'wp-domain-mapping' ),
			'actions' => array(
				array( 'type' => 'submit', 'variant' => 'primary', 'label' => __( '保存策略', 'wp-domain-mapping' ) ),
			),
		) );
		echo '</form>';
		Wenpai_Admin_UI::card_close();

		$host_rows = array();
		foreach ( $site_map as $bid => $host ) {
			$bid_int    = (int) $bid;
			$rm_confirm = Wenpai_Admin_UI::confirm_attrs(
				sprintf( __( '确认移除站点 #%1$d 的独立后台主机覆盖（%2$s）？移除后该站点将恢复沿用全网默认模板。', 'wp-domain-mapping' ), $bid_int, (string) $host ),
				array( 'title' => __( '确认移除覆盖', 'wp-domain-mapping' ), 'danger' => true, 'ok_label' => __( '确认移除', 'wp-domain-mapping' ) )
			);
			$rm_form = '<form method="post" action="' . esc_url( $post_url ) . '">' . $nonce
				. '<input type="hidden" name="wpdm_console_action" value="remove_site_admin_host">'
				. '<input type="hidden" name="site_blog_id" value="' . esc_attr( (string) $bid_int ) . '">'
				. '<button type="submit" class="btn btn-ghost"' . $rm_confirm . '>' . esc_html__( '移除', 'wp-domain-mapping' ) . '</button></form>';
			$host_rows[] = array(
				'blog_id' => '#' . $bid_int,
				'host'    => (string) $host,
				'status'  => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => __( '已配置', 'wp-domain-mapping' ), 'state' => 'ok' ) ) ),
				'actions' => array( 'html' => $rm_form ),
			);
		}
		Wenpai_Admin_UI::card_open( array( 'title' => __( '已配置单站后台主机', 'wp-domain-mapping' ), 'tile' => false ) );
		if ( empty( $host_rows ) ) {
			Wenpai_Admin_UI::empty_state( array(
				'icon' => 'server',
				'text' => __( '还没有单站覆盖记录', 'wp-domain-mapping' ),
				'meta' => __( '未单独指定的子站将自动沿用上方全网后台主机模板。', 'wp-domain-mapping' ),
			) );
		} else {
			echo '<div class="wenpai-table-wrap">' . Wenpai_Admin_UI::table_html( array(
				'columns' => array(
					'blog_id' => array( 'label' => __( '站点', 'wp-domain-mapping' ), 'num' => true ),
					'host'    => __( '独立后台主机', 'wp-domain-mapping' ),
					'status'  => __( '状态', 'wp-domain-mapping' ),
					'actions' => __( '操作', 'wp-domain-mapping' ),
				),
				'rows'    => $host_rows,
			) ) . '</div>';
		}
		Wenpai_Admin_UI::card_close();

		$this->render_cross_domain_sso_card( $post_url, $nonce );
		$this->render_wpicp_collab_card( $hide_wl );
		echo '</div>';
	}

	/** Renders WPICP per-site ICP isolation collaboration card (D-51 single-line row + blue ghost action). */
	private function render_wpicp_collab_card( bool $hide_wl ): void {
		$wpicp_file      = 'wpicp/wpicp.php';
		$wpicp_active    = defined( 'WPICP_VERSION' ) || class_exists( 'WPICP', false ) || class_exists( 'WPICP\\Plugin', false );
		$wpicp_installed = $wpicp_active || ( defined( 'WP_PLUGIN_DIR' ) && file_exists( WP_PLUGIN_DIR . '/' . $wpicp_file ) );
		if ( $hide_wl && ! $wpicp_active ) {
			return;
		}
		$status_text  = $wpicp_active ? __( '已启用', 'wp-domain-mapping' ) : ( $wpicp_installed ? __( '已安装', 'wp-domain-mapping' ) : __( '未安装', 'wp-domain-mapping' ) );
		$status_state = $wpicp_active ? 'ok' : ( $wpicp_installed ? 'warn' : 'mute' );
		$right_html   = Wenpai_Admin_UI::pill_html( array( 'text' => $status_text, 'state' => $status_state ) );
		if ( $wpicp_active ) {
			$open_url = class_exists( 'Wenpai_Admin_Menu', false ) && method_exists( 'Wenpai_Admin_Menu', 'plugin_url' )
				? (string) Wenpai_Admin_Menu::plugin_url( 'wpicp' )
				: ( function_exists( 'admin_url' ) ? admin_url( 'options-general.php?page=wpicp' ) : '' );
			if ( '' !== $open_url ) {
				$right_html .= Wenpai_Admin_UI::button_html( array( 'href' => $open_url, 'variant' => 'ghost', 'size' => 'sm', 'label' => __( '打开设置', 'wp-domain-mapping' ) ) );
			}
		} elseif ( $wpicp_installed && function_exists( 'wp_nonce_url' ) && function_exists( 'network_admin_url' ) ) {
			$act_url     = wp_nonce_url( network_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $wpicp_file ) ), 'activate-plugin_' . $wpicp_file );
			$right_html .= Wenpai_Admin_UI::button_html( array( 'href' => $act_url, 'variant' => 'ghost', 'size' => 'sm', 'label' => __( '启用插件', 'wp-domain-mapping' ) ) );
		} elseif ( ! $hide_wl && function_exists( 'network_admin_url' ) ) {
			$right_html .= Wenpai_Admin_UI::button_html( array( 'href' => network_admin_url( 'plugin-install.php?tab=wenpai' ), 'variant' => 'ghost', 'size' => 'sm', 'label' => __( '安装插件', 'wp-domain-mapping' ) ) );
		}

		Wenpai_Admin_UI::card_open( array(
			'title' => __( '分站独立备案', 'wp-domain-mapping' ),
			'tile'  => false,
		) );
		Wenpai_Admin_UI::row( array(
			'icon'       => 'shield-check',
			'title'      => __( '文派备案', 'wp-domain-mapping' ),
			'tip'        => __( '子站绑定不同主体独立域名时，按子站分别配置 ICP 与公安网安备公示；后台管理统一走独立管理域，前后台合规互不干扰。', 'wp-domain-mapping' ),
			'right_html' => $right_html,
		) );
		Wenpai_Admin_UI::card_close();
	}
}
