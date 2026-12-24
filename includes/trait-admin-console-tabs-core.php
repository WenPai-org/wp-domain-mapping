<?php
/**
 * Core console tabs (`domains`, `dual-host`, `rewriter`) for WP Domain Mapping 4.0 Shell.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Console_Tabs_Core_Trait {

	private function render_domains_tab(): void {
		global $wpdb;
		$this->page_head( __( '域名绑定列表', 'wp-domain-mapping' ), __( '为网络子站绑定独立域名、切换主域或解除映射，支持多级子域名与国际化域名。', 'wp-domain-mapping' ) );
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		$this->render_sunrise_banner_if_needed();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination & filter.
		$filter_blog = isset( $_GET['blog_id'] ) ? absint( $_GET['blog_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page size clamped to [1, 200].
		$per_page = isset( $_GET['per_page'] ) ? max( 1, min( 200, absint( $_GET['per_page'] ) ) ) : 20;
		$offset   = ( $paged - 1 ) * $per_page;

		$rows_data = array();
		$total     = 0;
		if ( dm_table_exists( 'domains' ) ) {
			$tables = dm_get_table_names();
			if ( $filter_blog > 0 ) {
				$total     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tables['domains']} WHERE blog_id = %d", $filter_blog ) );
				$rows_data = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$tables['domains']} WHERE blog_id = %d ORDER BY active DESC, domain ASC LIMIT %d OFFSET %d", $filter_blog, $per_page, $offset ) );
			} else {
				$total     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tables['domains']}" );
				$rows_data = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$tables['domains']} ORDER BY blog_id ASC, active DESC, domain ASC LIMIT %d OFFSET %d", $per_page, $offset ) );
			}
		}

		$post_url    = $this->page_url( array( 'tab' => 'domains' ) );
		$nonce_add   = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';
		$idn_pattern = '^[a-zA-Z0-9\u00A0-\uFFFF]([a-zA-Z0-9\u00A0-\uFFFF-]*[a-zA-Z0-9\u00A0-\uFFFF])?(\.[a-zA-Z0-9\u00A0-\uFFFF]([a-zA-Z0-9\u00A0-\uFFFF-]*[a-zA-Z0-9\u00A0-\uFFFF])?)+$';

		echo '<div class="wenpai-stack">';
		Wenpai_Admin_UI::card_open( array( 'title' => __( '新增域名映射', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '" class="dm-inline-form">';
		echo $nonce_add; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field output.
		echo '<input type="hidden" name="wpdm_console_action" value="add_domain">';
		echo '<div class="wenpai-grid-3 dm-form-grid">';
		echo '<label class="dm-field"><span>' . esc_html__( '站点 ID', 'wp-domain-mapping' ) . '</span><input type="number" name="blog_id" min="1" required value="' . esc_attr( $filter_blog > 0 ? (string) $filter_blog : '' ) . '" placeholder="2"></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '独立域名（支持多级子域与 IDN）', 'wp-domain-mapping' ) . '</span><input type="text" name="domain" required pattern="' . esc_attr( $idn_pattern ) . '" placeholder="shop.brand.example.com"></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="active" value="1" checked><span>' . esc_html__( '设为站点主域名', 'wp-domain-mapping' ) . '</span></label>';
		echo '</div>';
		echo '<div class="wenpai-row"><button type="submit" class="btn btn-primary">' . esc_html__( '添加映射', 'wp-domain-mapping' ) . '</button></div>';
		echo '</form>';
		Wenpai_Admin_UI::card_close();

		$table_rows = array();
		foreach ( $rows_data as $item ) {
			$bid        = (int) $item->blog_id;
			$dom        = (string) $item->domain;
			$is_primary = ! empty( $item->active );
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
				sprintf( __( '确认移除站点 #%1$d 的域名映射 %2$s？移除后原访问地址将停止解析到该子站。', 'wp-domain-mapping' ), $bid, $dom ),
				array( 'title' => __( '确认删除映射', 'wp-domain-mapping' ), 'danger' => true, 'ok_label' => __( '确认删除', 'wp-domain-mapping' ) )
			);
			$actions .= '<form method="post" action="' . esc_url( $post_url ) . '">' . $nonce_add
				. '<input type="hidden" name="wpdm_console_action" value="delete_domain">'
				. '<input type="hidden" name="domain" value="' . esc_attr( $dom ) . '">'
				. '<button type="submit" class="btn btn-ghost"' . $del_confirm . '>' . esc_html__( '删除', 'wp-domain-mapping' ) . '</button></form>';
			$actions .= '</div>';

			$table_rows[] = array(
				'blog_id' => '#' . $bid,
				'domain'  => $dom,
				'primary' => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => $is_primary ? __( '主域', 'wp-domain-mapping' ) : __( '别名', 'wp-domain-mapping' ), 'state' => $is_primary ? 'ok' : '' ) ) ),
				'health'  => array( 'html' => $h_pill ),
				'actions' => array( 'html' => $actions ),
			);
		}

		$title = $filter_blog > 0
			? sprintf( __( '站点 #%1$d 的绑定域名（共 %2$d 条）', 'wp-domain-mapping' ), $filter_blog, $total )
			: sprintf( __( '全网已绑定域名（共 %d 条）', 'wp-domain-mapping' ), $total );
		Wenpai_Admin_UI::card_open( array( 'title' => $title, 'tile' => false ) );
		Wenpai_Admin_UI::table( array(
			'columns' => array(
				'blog_id' => array( 'label' => __( '站点', 'wp-domain-mapping' ), 'num' => true ),
				'domain'  => __( '绑定域名', 'wp-domain-mapping' ),
				'primary' => __( '角色', 'wp-domain-mapping' ),
				'health'  => __( '健康状态', 'wp-domain-mapping' ),
				'actions' => __( '操作', 'wp-domain-mapping' ),
			),
			'rows'    => $table_rows,
			'empty'   => array( 'title' => __( '尚未绑定独立域名', 'wp-domain-mapping' ), 'text' => __( '在上方输入站点 ID 与独立域名即可新增映射。', 'wp-domain-mapping' ) ),
		) );
		$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 1;
		if ( $total_pages > 1 ) {
			echo '<div class="wenpai-row">';
			if ( $paged > 1 ) { echo '<a class="btn btn-ghost" href="' . esc_url( $this->page_url( array( 'tab' => 'domains', 'paged' => $paged - 1 ) ) ) . '">' . esc_html__( '上一页', 'wp-domain-mapping' ) . '</a>'; }
			echo '<span class="meta">' . esc_html( sprintf( __( '第 %1$d / %2$d 页', 'wp-domain-mapping' ), $paged, $total_pages ) ) . '</span>';
			if ( $paged < $total_pages ) { echo '<a class="btn btn-ghost" href="' . esc_url( $this->page_url( array( 'tab' => 'domains', 'paged' => $paged + 1 ) ) ) . '">' . esc_html__( '下一页', 'wp-domain-mapping' ) . '</a>'; }
			echo '</div>';
		}
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}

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
		echo '</div>';
	}

	private function render_rewriter_tab(): void {
		$this->page_head( __( 'URL 批量改写与快照回滚', 'wp-domain-mapping' ), __( '按域名后缀安全预览并批量替换子站域名与协议，每次执行前自动生成可回滚快照。', 'wp-domain-mapping' ) );
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		$snapshots = WP_Domain_Mapping_URL_Rewriter::get_snapshots();
		$post_url  = $this->page_url( array( 'tab' => 'rewriter' ) );
		$nonce     = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';

		echo '<div class="wenpai-stack">';
		Wenpai_Admin_UI::card_open( array( 'title' => __( '批量后缀替换', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="batch_rewrite">';
		echo '<div class="wenpai-stack">';
		echo '<div class="wenpai-grid-3 dm-form-grid">';
		echo '<label class="dm-field"><span>' . esc_html__( '原域名后缀', 'wp-domain-mapping' ) . '</span><input type="text" name="old_suffix" required placeholder="oldbrand.net"></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '目标域名后缀', 'wp-domain-mapping' ) . '</span><input type="text" name="new_suffix" required placeholder="newbrand.com"></label>';
		echo '<label class="dm-field"><span>' . esc_html__( '目标协议', 'wp-domain-mapping' ) . '</span><select name="target_scheme"><option value="preserve">' . esc_html__( '保持原协议', 'wp-domain-mapping' ) . '</option><option value="https">HTTPS</option><option value="http">HTTP</option></select></label>';
		echo '</div>';
		echo '<div class="wenpai-row">';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="include_subdomains" value="1" checked><span>' . esc_html__( '包含子域名', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="rewrite_mapped_domains" value="1" checked><span>' . esc_html__( '同步改写已映射域名', 'wp-domain-mapping' ) . '</span></label>';
		echo '</div>';
		$exec_confirm = Wenpai_Admin_UI::confirm_attrs(
			__( '即将对匹配子站执行批量 URL 改写并写入回滚快照，请先确认已完成差异预览。是否继续执行？', 'wp-domain-mapping' ),
			array( 'title' => __( '确认执行批量改写', 'wp-domain-mapping' ), 'danger' => true, 'ok_label' => __( '确认执行', 'wp-domain-mapping' ) )
		);
		echo '<div class="wenpai-row">';
		echo '<button type="submit" name="rewrite_mode" value="preview" class="btn btn-ghost">' . esc_html__( '仅预览变更差异', 'wp-domain-mapping' ) . '</button>';
		echo '<button type="submit" name="rewrite_mode" value="execute" class="btn btn-primary"' . $exec_confirm . '>' . esc_html__( '执行替换并存快照', 'wp-domain-mapping' ) . '</button>';
		echo '</div></div></form>';
		Wenpai_Admin_UI::card_close();

		if ( is_array( $this->last_rewrite_result ) && ! empty( $this->last_rewrite_result['plan'] ) ) {
			$plan_rows = array();
			foreach ( (array) $this->last_rewrite_result['plan'] as $row ) {
				$plan_rows[] = array(
					'blog_id' => '#' . (int) ( $row['blog_id'] ?? 0 ),
					'from'    => (string) ( $row['old_domain'] ?? '' ),
					'to'      => (string) ( $row['new_domain'] ?? '' ),
					'status'  => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => ! empty( $row['conflict'] ) ? __( '冲突跳过', 'wp-domain-mapping' ) : __( '待更新', 'wp-domain-mapping' ), 'state' => ! empty( $row['conflict'] ) ? 'bad' : 'ok' ) ) ),
				);
			}
			Wenpai_Admin_UI::card_open( array( 'title' => __( '最近一次差异预览结果', 'wp-domain-mapping' ), 'tile' => false ) );
			Wenpai_Admin_UI::table( array(
				'columns' => array( 'blog_id' => array( 'label' => __( '站点', 'wp-domain-mapping' ), 'num' => true ), 'from' => __( '原域名', 'wp-domain-mapping' ), 'to' => __( '新域名', 'wp-domain-mapping' ), 'status' => __( '状态', 'wp-domain-mapping' ) ),
				'rows'    => $plan_rows,
			) );
			Wenpai_Admin_UI::card_close();
		}

		$snap_rows = array();
		foreach ( (array) $snapshots as $snap ) {
			$sid          = (string) ( $snap['snapshot_id'] ?? '' );
			$snap_confirm = Wenpai_Admin_UI::confirm_attrs(
				sprintf( __( '确认将网络域名配置回滚至快照 %s？', 'wp-domain-mapping' ), $sid ),
				array( 'title' => __( '确认快照回滚', 'wp-domain-mapping' ), 'danger' => true, 'ok_label' => __( '确认回滚', 'wp-domain-mapping' ) )
			);
			$restore_form = '<form method="post" action="' . esc_url( $post_url ) . '">' . $nonce
				. '<input type="hidden" name="wpdm_console_action" value="restore_snapshot">'
				. '<input type="hidden" name="snapshot_id" value="' . esc_attr( $sid ) . '">'
				. '<button type="submit" class="btn btn-ghost"' . $snap_confirm . '>' . esc_html__( '回滚此快照', 'wp-domain-mapping' ) . '</button></form>';
			$snap_rows[] = array(
				'id'      => $sid,
				'count'   => (string) count( (array) ( $snap['items'] ?? array() ) ),
				'created' => (string) ( $snap['created_at'] ?? '-' ),
				'action'  => array( 'html' => $restore_form ),
			);
		}
		Wenpai_Admin_UI::card_open( array( 'title' => __( '改写快照历史', 'wp-domain-mapping' ), 'tile' => false ) );
		Wenpai_Admin_UI::table( array(
			'columns' => array( 'id' => __( '快照编号', 'wp-domain-mapping' ), 'count' => array( 'label' => __( '涉及站点数', 'wp-domain-mapping' ), 'num' => true ), 'created' => __( '创建时间', 'wp-domain-mapping' ), 'action' => __( '操作', 'wp-domain-mapping' ) ),
			'rows'    => $snap_rows,
			'empty'   => array( 'title' => __( '暂无改写快照', 'wp-domain-mapping' ), 'text' => __( '执行批量域名改写后，系统会自动保留快照供一键回滚。', 'wp-domain-mapping' ) ),
		) );
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}
}
