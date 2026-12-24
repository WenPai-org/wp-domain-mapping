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
		$this->page_head( __( '域名映射与操作日志', 'wp-domain-mapping' ), __( '为网络子站绑定独立域名、切换主域、检索映射记录并审计历史变更日志。', 'wp-domain-mapping' ) );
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

	/** Sub-view 1a: Domain mapping list with add form, search/filter, pagination, primary toggle & confirm gate. */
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

		$sites_list  = function_exists( 'get_sites' ) ? (array) get_sites( array( 'number' => 100, 'orderby' => 'id', 'order' => 'ASC' ) ) : array();
		$post_url    = $this->page_url( array( 'tab' => 'domains', 'section' => 'list' ) );
		$nonce_add   = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';
		$idn_pattern = '^[a-zA-Z0-9\u00A0-\uFFFF]([a-zA-Z0-9\u00A0-\uFFFF-]*[a-zA-Z0-9\u00A0-\uFFFF])?(\.[a-zA-Z0-9\u00A0-\uFFFF]([a-zA-Z0-9\u00A0-\uFFFF-]*[a-zA-Z0-9\u00A0-\uFFFF])?)+$';

		echo '<div class="wenpai-stack">';
		Wenpai_Admin_UI::card_open( array( 'title' => __( '新增域名映射', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '" class="dm-inline-form">';
		echo $nonce_add; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="add_domain">';
		echo '<div class="wenpai-grid-3 dm-form-grid">';
		echo '<label class="dm-field"><span>' . esc_html__( '选择网络站点', 'wp-domain-mapping' ) . '</span><select name="site_select" class="dm-site-select">';
		echo '<option value="">' . esc_html__( '选择子站或右侧手填 ID', 'wp-domain-mapping' ) . '</option>';
		foreach ( $sites_list as $site_obj ) {
			$sid   = (int) ( $site_obj->blog_id ?? 0 );
			$sdom  = (string) ( $site_obj->domain ?? '' );
			$spath = (string) ( $site_obj->path ?? '/' );
			$sname = function_exists( 'get_blog_option' ) ? (string) get_blog_option( $sid, 'blogname', '' ) : '';
			$label = '#' . $sid . ' ' . ( '' !== $sname ? $sname . ' (' . $sdom . $spath . ')' : $sdom . $spath );
			echo '<option value="' . esc_attr( (string) $sid ) . '"' . selected( $filter_blog, $sid, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '站点 ID', 'wp-domain-mapping' ) . '</span><input type="number" name="blog_id" class="dm-blog-id-input" min="1" required value="' . esc_attr( $filter_blog > 0 ? (string) $filter_blog : '' ) . '" placeholder="2"></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '独立域名（支持多级子域与 IDN）', 'wp-domain-mapping' ) . '</span><input type="text" name="domain" required pattern="' . esc_attr( $idn_pattern ) . '" placeholder="shop.brand.example.com"></label>';
		echo '</div>';
		echo '<div class="wenpai-row">';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="active" value="1" checked><span>' . esc_html__( '设为站点主域名', 'wp-domain-mapping' ) . '</span></label>';
		echo '<button type="submit" class="btn btn-primary">' . esc_html__( '添加映射', 'wp-domain-mapping' ) . '</button>';
		echo '</div>';
		if ( 1 === (int) get_site_option( 'dm_no_primary_domain', 0 ) ) {
			echo '<p class="dm-hint">' . esc_html__( '提示：网络设置当前已开启「禁止自动跳转至主域」，所有绑定域名均可并行访问。', 'wp-domain-mapping' ) . '</p>';
		}
		echo '</form>';
		Wenpai_Admin_UI::card_close();

		$filter_action = strtok( $post_url, '?' );
		Wenpai_Admin_UI::card_open( array( 'title' => sprintf( __( '已绑定域名（共 %d 条）', 'wp-domain-mapping' ), $total ), 'tile' => false ) );
		echo '<form method="get" action="' . esc_url( (string) $filter_action ) . '" class="dm-filter-bar">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		echo '<input type="hidden" name="tab" value="domains">';
		echo '<input type="hidden" name="section" value="list">';
		echo '<div class="wenpai-grid-3 dm-form-grid">';
		echo '<label class="dm-field"><span>' . esc_html__( '域名关键字', 'wp-domain-mapping' ) . '</span><input type="text" name="s" value="' . esc_attr( $search ) . '" placeholder="example.com"></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '按站点 ID 筛选', 'wp-domain-mapping' ) . '</span><input type="number" name="blog_id" min="1" value="' . esc_attr( $filter_blog > 0 ? (string) $filter_blog : '' ) . '" placeholder="全部"></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '主域角色', 'wp-domain-mapping' ) . '</span><select name="active">'
			. '<option value="">' . esc_html__( '全部角色', 'wp-domain-mapping' ) . '</option>'
			. '<option value="1"' . selected( $filter_act, '1', false ) . '>' . esc_html__( '仅主域', 'wp-domain-mapping' ) . '</option>'
			. '<option value="0"' . selected( $filter_act, '0', false ) . '>' . esc_html__( '仅别名', 'wp-domain-mapping' ) . '</option>'
			. '</select></label>';
		echo '</div>';
		echo '<div class="wenpai-row">';
		echo '<button type="submit" class="btn btn-secondary">' . esc_html__( '搜索筛选', 'wp-domain-mapping' ) . '</button>';
		if ( '' !== $search || $filter_blog > 0 || '' !== $filter_act ) {
			echo '<a class="btn btn-ghost" href="' . esc_url( $post_url ) . '">' . esc_html__( '重置筛选', 'wp-domain-mapping' ) . '</a>';
		}
		echo '</div></form>';

		$table_rows = array();
		foreach ( $rows_data as $item ) {
			$bid        = (int) $item->blog_id;
			$dom        = (string) $item->domain;
			$is_primary = ! empty( $item->active );
			$sname      = function_exists( 'get_blog_option' ) ? (string) get_blog_option( $bid, 'blogname', '' ) : '';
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

			$dom_html = '<a href="' . esc_url( dm_ensure_protocol( $dom ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $dom ) . '</a>';
			$table_rows[] = array(
				'blog_id' => $site_cell,
				'domain'  => array( 'html' => $dom_html ),
				'primary' => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => $is_primary ? __( '主域', 'wp-domain-mapping' ) : __( '别名', 'wp-domain-mapping' ), 'state' => $is_primary ? 'ok' : '' ) ) ),
				'health'  => array( 'html' => $h_pill ),
				'actions' => array( 'html' => $actions ),
			);
		}

		Wenpai_Admin_UI::table( array(
			'columns' => array(
				'blog_id' => __( '站点', 'wp-domain-mapping' ),
				'domain'  => __( '绑定域名', 'wp-domain-mapping' ),
				'primary' => __( '角色', 'wp-domain-mapping' ),
				'health'  => __( '健康状态', 'wp-domain-mapping' ),
				'actions' => __( '操作', 'wp-domain-mapping' ),
			),
			'rows'    => $table_rows,
			'empty'   => array( 'title' => __( '未找到域名映射记录', 'wp-domain-mapping' ), 'text' => __( '在上方选择站点并填写独立域名即可新增映射，或调整当前筛选条件。', 'wp-domain-mapping' ) ),
		) );

		$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 1;
		if ( $total_pages > 1 ) {
			$base_q = array( 'tab' => 'domains', 'section' => 'list', 'per_page' => $per_page );
			if ( '' !== $search ) { $base_q['s'] = $search; }
			if ( $filter_blog > 0 ) { $base_q['blog_id'] = $filter_blog; }
			if ( '' !== $filter_act ) { $base_q['active'] = $filter_act; }
			echo '<div class="wenpai-row">';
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
		echo '<div class="wenpai-stack">';
		if ( ! dm_table_exists( 'logs' ) ) {
			Wenpai_Admin_UI::notice( array(
				'level' => 'warn',
				'text'  => __( '操作日志表尚未创建，请前往「设置与自检」点击「一键初始化/修复数据表」。', 'wp-domain-mapping' ),
			) );
			echo '<div class="wenpai-row"><a class="btn btn-primary" href="' . esc_url( $this->page_url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( '前往初始化数据表', 'wp-domain-mapping' ) . '</a></div>';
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
		echo '<form method="get" action="' . esc_url( (string) strtok( $logs_url, '?' ) ) . '" class="dm-filter-bar">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		echo '<input type="hidden" name="tab" value="domains">';
		echo '<input type="hidden" name="section" value="logs">';
		echo '<div class="wenpai-row">';
		echo '<label class="dm-field"><span>' . esc_html__( '按动作筛选', 'wp-domain-mapping' ) . '</span><select name="log_action">';
		echo '<option value="">' . esc_html__( '全部动作', 'wp-domain-mapping' ) . '</option>';
		foreach ( $actions as $act_item ) {
			$act_key = (string) $act_item;
			echo '<option value="' . esc_attr( $act_key ) . '"' . selected( $action_filter, $act_key, false ) . '>' . esc_html( dm_format_action_name( $act_key ) ) . '</option>';
		}
		echo '</select></label>';
		echo '<button type="submit" class="btn btn-secondary">' . esc_html__( '筛选', 'wp-domain-mapping' ) . '</button>';
		if ( '' !== $action_filter ) {
			echo '<a class="btn btn-ghost" href="' . esc_url( $logs_url ) . '">' . esc_html__( '清除筛选', 'wp-domain-mapping' ) . '</a>';
		}
		echo '</div></form>';

		$log_rows = array();
		foreach ( $logs as $entry ) {
			$act   = (string) ( $entry->action ?? '' );
			$tone  = 'delete' === $act ? 'bad' : ( 'add' === $act || 'import' === $act ? 'ok' : '' );
			$bid   = (int) ( $entry->blog_id ?? 0 );
			$uid   = (int) ( $entry->user_id ?? 0 );
			$sname = function_exists( 'get_blog_option' ) ? (string) get_blog_option( $bid, 'blogname', '' ) : '';
			$user  = ( $uid > 0 && function_exists( 'get_userdata' ) ) ? get_userdata( $uid ) : false;
			$uname = ( $user && ! empty( $user->user_login ) ) ? (string) $user->user_login : sprintf( __( '用户 #%d', 'wp-domain-mapping' ), $uid );

			$log_rows[] = array(
				'action' => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => dm_format_action_name( $act ), 'state' => $tone ) ) ),
				'site'   => '' !== $sname ? '#' . $bid . ' ' . $sname : '#' . $bid,
				'domain' => (string) ( $entry->domain ?? '' ),
				'user'   => $uname,
				'time'   => (string) ( $entry->timestamp ?? '-' ),
			);
		}

		Wenpai_Admin_UI::table( array(
			'columns' => array(
				'action' => __( '动作', 'wp-domain-mapping' ),
				'site'   => __( '站点', 'wp-domain-mapping' ),
				'domain' => __( '域名', 'wp-domain-mapping' ),
				'user'   => __( '操作人', 'wp-domain-mapping' ),
				'time'   => __( '操作时间', 'wp-domain-mapping' ),
			),
			'rows'    => $log_rows,
			'empty'   => array( 'title' => __( '暂无操作日志记录', 'wp-domain-mapping' ), 'text' => __( '新增、切换主域、解除映射或批量导入域名后，变更记录会自动归档至此。', 'wp-domain-mapping' ) ),
		) );

		$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 1;
		if ( $total_pages > 1 ) {
			$q_base = array( 'tab' => 'domains', 'section' => 'logs', 'logs_per_page' => $per_page );
			if ( '' !== $action_filter ) { $q_base['log_action'] = $action_filter; }
			echo '<div class="wenpai-row">';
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
	private function render_dual_host_tab(): void {
		$this->page_head( __( '前后台双域路由', 'wp-domain-mapping' ), __( '分离前台公开访问域名与后台登录管理域名，集中保护登录入口与证书策略。', 'wp-domain-mapping' ) );
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		$policy   = WP_Domain_Mapping_Dual_Host::get_network_policy();
		$site_map = get_site_option( WP_Domain_Mapping_Dual_Host::SITE_ADMIN_HOSTS_OPTION, array() );
		$site_map = is_array( $site_map ) ? $site_map : array();
		$post_url = $this->page_url( array( 'tab' => 'dual-host' ) );
		$nonce    = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';

		echo '<div class="wenpai-stack">';
		Wenpai_Admin_UI::card_open( array( 'title' => __( '全网双域路由策略', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="save_dual_host">';
		echo '<div class="wenpai-stack">';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="enabled" value="1"' . checked( ! empty( $policy['enabled'] ), true, false ) . '><span>' . esc_html__( '启用全网前后台双域分离路由', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '默认后台主机模板（支持 original、固定域名或 {blog_id}/{subdomain} 变量）', 'wp-domain-mapping' ) . '</span><input type="text" name="network_admin_host" value="' . esc_attr( (string) ( $policy['network_admin_host'] ?? 'original' ) ) . '" placeholder="original"></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="block_public_login" value="1"' . checked( ! empty( $policy['block_public_login'] ), true, false ) . '><span>' . esc_html__( '在前台域名拦截 wp-login.php / wp-admin 并跳转至后台主机', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="force_admin_https" value="1"' . checked( ! empty( $policy['force_admin_https'] ), true, false ) . '><span>' . esc_html__( '后台主机强制使用 HTTPS', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="redirect_public_from_admin_host" value="1"' . checked( ! empty( $policy['redirect_public_from_admin_host'] ), true, false ) . '><span>' . esc_html__( '访问后台主机前台路径时自动跳转至公开域名', 'wp-domain-mapping' ) . '</span></label>';
		echo '<div class="wenpai-grid-2 dm-form-grid">';
		echo '<label class="dm-field"><span>' . esc_html__( '单站覆盖：站点 ID（可选）', 'wp-domain-mapping' ) . '</span><input type="number" name="site_blog_id" min="1" placeholder="2"></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '单站独立后台主机（留空即清除覆盖）', 'wp-domain-mapping' ) . '</span><input type="text" name="site_admin_host" placeholder="admin-shop.verified.example.com"></label>';
		echo '</div>';
		echo '<div class="wenpai-row"><button type="submit" class="btn btn-primary">' . esc_html__( '保存双域策略', 'wp-domain-mapping' ) . '</button></div>';
		echo '</div></form>';
		Wenpai_Admin_UI::card_close();

		$host_rows = array();
		foreach ( $site_map as $bid => $host ) {
			$host_rows[] = array(
				'blog_id' => '#' . (int) $bid,
				'host'    => (string) $host,
				'status'  => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => __( '已配置', 'wp-domain-mapping' ), 'state' => 'ok' ) ) ),
			);
		}
		Wenpai_Admin_UI::card_open( array( 'title' => __( '已配置单站后台主机', 'wp-domain-mapping' ), 'tile' => false ) );
		Wenpai_Admin_UI::table( array(
			'columns' => array( 'blog_id' => array( 'label' => __( '站点', 'wp-domain-mapping' ), 'num' => true ), 'host' => __( '独立后台主机', 'wp-domain-mapping' ), 'status' => __( '状态', 'wp-domain-mapping' ) ),
			'rows'    => $host_rows,
			'empty'   => array( 'title' => __( '暂无单站覆盖记录', 'wp-domain-mapping' ), 'text' => __( '未单独指定的子站将自动沿用上方全网后台主机模板。', 'wp-domain-mapping' ) ),
		) );
		Wenpai_Admin_UI::card_close();

		$wpicp_active = defined( 'WPICP_VERSION' ) || class_exists( 'WPICP', false ) || class_exists( 'WPICP\\Plugin', false );
		Wenpai_Admin_UI::card_open( array(
			'title'             => __( '与文派备案（WPICP）分站独立备案隔离协同', 'wp-domain-mapping' ),
			'tile'              => false,
			'head_control_html' => Wenpai_Admin_UI::pill_html( array(
				'text'  => $wpicp_active ? __( '文派备案已激活', 'wp-domain-mapping' ) : __( '未检测到文派备案', 'wp-domain-mapping' ),
				'state' => $wpicp_active ? 'ok' : '',
			) ),
		) );
		Wenpai_Admin_UI::status_list( array(
			'compact' => true,
			'items'   => array(
				array(
					'label' => __( '前台独立备案隔离', 'wp-domain-mapping' ),
					'value' => __( '多站点子站绑定不同主体独立域名时，配合文派备案（WPICP）按子站独立配置 ICP 备案号与公安网安备信息，前台页脚仅输出当前域名所属主体公示，防止主站与子站主体信息串站。', 'wp-domain-mapping' ),
					'tone'  => $wpicp_active ? 'ok' : '',
				),
				array(
					'label' => __( '双域后台合规分离', 'wp-domain-mapping' ),
					'value' => __( '启用前后台双域路由后，后台管理统一走受信任网络管理域，不影响前台各子站独立备案展示与电子证照徽章核验。', 'wp-domain-mapping' ),
					'tone'  => ! empty( $policy['enabled'] ) ? 'ok' : '',
				),
			),
		) );
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}
}
