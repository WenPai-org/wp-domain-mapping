<?php
/**
 * Tools console tab (`tools` with `rewriter` | `import-export` subnav) for WP Domain Mapping 4.0 Shell.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WP_Domain_Mapping_Admin_Console_Tabs_Tools_Trait {

	/** Tab 4: Batch URL rewriter & CSV import/export (`rewriter` | `import-export`). */
	private function render_tools_tab( string $default_section = '' ): void {
		$this->page_head( __( '改写与导入导出', 'wp-domain-mapping' ), __( '按后缀批量改写子站域名，或通过 CSV 批量导入导出。', 'wp-domain-mapping' ) );
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only subnav selector.
		$raw_sec = isset( $_GET['section'] ) ? sanitize_key( (string) wp_unslash( $_GET['section'] ) ) : $default_section;
		$section = in_array( $raw_sec, array( 'rewriter', 'import-export' ), true ) ? $raw_sec : 'rewriter';

		Wenpai_Admin_UI::subnav( array(
			'current' => $section,
			'items'   => array(
				array( 'id' => 'rewriter', 'label' => __( '批量 URL 改写', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'tools', 'section' => 'rewriter' ) ) ),
				array( 'id' => 'import-export', 'label' => __( 'CSV 导入导出', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'tools', 'section' => 'import-export' ) ) ),
			),
		) );

		if ( 'import-export' === $section ) {
			$this->render_import_export_section();
		} else {
			$this->render_rewriter_section();
		}
	}

	/** Sub-view 4a: v3 Batch URL suffix rewriter with dry-run preview & snapshot rollback. */
	private function render_rewriter_section(): void {
		$snapshots = WP_Domain_Mapping_URL_Rewriter::get_snapshots();
		$post_url  = $this->page_url( array( 'tab' => 'tools', 'section' => 'rewriter' ) );
		$nonce     = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, false ) : '';

		echo '<div class="wenpai-stack">';
		Wenpai_Admin_UI::card_open( array( 'title' => __( '批量域名后缀替换', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="batch_rewrite">';
		echo '<div class="wenpai-stack">';
		echo '<div class="wenpai-grid-3 dm-form-grid">';
		echo '<label class="dm-field"><span class="dm-field__label">' . esc_html__( '原域名后缀', 'wp-domain-mapping' ) . '</span><input type="text" name="old_suffix" required placeholder="oldbrand.net"></label>';
		echo '<label class="dm-field"><span class="dm-field__label">' . esc_html__( '目标域名后缀', 'wp-domain-mapping' ) . '</span><input type="text" name="new_suffix" required placeholder="wenpai.org"></label>';
		echo '<label class="dm-field"><span class="dm-field__label">' . esc_html__( '目标协议', 'wp-domain-mapping' ) . '</span><select name="target_scheme"><option value="preserve">' . esc_html__( '保持原协议', 'wp-domain-mapping' ) . '</option><option value="https">HTTPS</option><option value="http">HTTP</option></select></label>';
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
		echo '<button type="submit" name="rewrite_mode" value="preview" class="btn btn-ghost">' . esc_html__( '预览变更', 'wp-domain-mapping' ) . '</button>';
		echo '<button type="submit" name="rewrite_mode" value="execute" class="btn btn-primary"' . $exec_confirm . '>' . esc_html__( '执行替换', 'wp-domain-mapping' ) . '</button>';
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
				. '<button type="submit" class="btn btn-ghost"' . $snap_confirm . '>' . esc_html__( '回滚快照', 'wp-domain-mapping' ) . '</button></form>';
			$snap_rows[] = array(
				'id'      => $sid,
				'count'   => (string) count( (array) ( $snap['items'] ?? array() ) ),
				'created' => '' !== (string) ( $snap['created_at'] ?? '' ) ? (string) $snap['created_at'] : '—',
				'action'  => array( 'html' => $restore_form ),
			);
		}
		Wenpai_Admin_UI::card_open( array( 'title' => __( '改写快照历史', 'wp-domain-mapping' ), 'tile' => false ) );
		Wenpai_Admin_UI::table( array(
			'columns' => array(
				'id'      => __( '快照编号', 'wp-domain-mapping' ),
				'count'   => array( 'label' => __( '涉及站点数', 'wp-domain-mapping' ), 'num' => true ),
				'created' => array( 'label' => __( '创建时间', 'wp-domain-mapping' ), 'num' => true ),
				'action'  => __( '操作', 'wp-domain-mapping' ),
			),
			'rows'    => $snap_rows,
			'empty'   => array( 'title' => __( '暂无改写快照', 'wp-domain-mapping' ), 'text' => __( '执行批量域名改写后，系统会自动保留快照供一键回滚。', 'wp-domain-mapping' ) ),
		) );
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}

	/** Sub-view 4b: CSV batch export & import wired directly to trait-tools-import-export.php. */
	private function render_import_export_section(): void {
		$post_url     = $this->page_url( array( 'tab' => 'tools', 'section' => 'import-export' ) );
		$export_nonce = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( 'domain_mapping_export', 'domain_mapping_export_nonce', true, false ) : '';
		$import_nonce = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( 'domain_mapping_import', 'domain_mapping_import_nonce', true, false ) : '';

		echo '<div class="wenpai-stack">';

		Wenpai_Admin_UI::card_open( array( 'title' => __( '导出域名映射 CSV', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $export_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="domain_mapping_export" value="1">';
		echo '<div class="wenpai-stack">';
		echo '<div class="wenpai-grid-2 dm-form-grid">';
		echo '<label class="dm-field">' . $this->label_with_tip_html( __( '按站点 ID 筛选', 'wp-domain-mapping' ), __( '留空导出全网所有映射记录，填具体站点 ID 仅导出该子站映射。', 'wp-domain-mapping' ) ) . '<input type="number" name="blog_id_filter" min="1" placeholder="留空导出全网映射"></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="include_header" value="1" checked><span>' . esc_html__( '包含表头列（blog_id, domain, active）', 'wp-domain-mapping' ) . '</span></label>';
		echo '</div>';
		echo '<div class="wenpai-row"><button type="submit" class="btn btn-primary">' . esc_html__( '导出 CSV', 'wp-domain-mapping' ) . '</button></div>';
		echo '</div></form>';
		Wenpai_Admin_UI::card_close();

		Wenpai_Admin_UI::card_open( array( 'title' => __( '上传导入 CSV 文件', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '" enctype="multipart/form-data" class="dm-import-csv-form">';
		echo $import_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="domain_mapping_import" value="1">';
		echo '<div class="wenpai-stack">';
		echo '<label class="dm-field">' . $this->label_with_tip_html( __( '选择 CSV 文件', 'wp-domain-mapping' ), __( '最大 5MB，支持 UTF-8 与 UTF-8 BOM 编码。', 'wp-domain-mapping' ) ) . '<input type="file" name="csv_file" class="dm-file-input" accept=".csv,.txt" required></label>';
		echo '<div class="wenpai-row">';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="has_header" value="1" checked><span>' . esc_html__( '首行为列标题', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="update_existing" value="1" checked><span>' . esc_html__( '更新已存在的域名映射', 'wp-domain-mapping' ) . '</span></label>';
		echo '<label class="dm-field dm-field--check"><input type="checkbox" name="validate_sites" value="1" checked><span>' . esc_html__( '校验站点 ID 是否存在', 'wp-domain-mapping' ) . '</span></label>';
		echo '</div>';
		echo '<div class="wenpai-row"><button type="submit" class="btn btn-primary dm-import-submit-btn">' . esc_html__( '导入 CSV', 'wp-domain-mapping' ) . '</button></div>';
		echo '</div></form>';

		echo '<div class="dm-import-progress" hidden>';
		echo '<p class="dm-import-progress-text">' . esc_html__( '正在上传并导入 CSV...', 'wp-domain-mapping' ) . '</p>';
		echo '<div class="dm-progress-track"><div class="dm-progress-fill dm-import-progress-fill"></div></div>';
		echo '</div>';
		echo '<div class="dm-import-results" hidden><div class="dm-import-summary"></div><div class="dm-import-details"></div></div>';
		Wenpai_Admin_UI::card_close();

		$ref_html = Wenpai_Admin_UI::table_html( array(
			'columns' => array(
				'blog_id' => 'blog_id',
				'domain'  => 'domain',
				'active'  => 'active',
			),
			'rows'    => array(
				array( 'blog_id' => '2', 'domain' => 'shop.wenpai.org', 'active' => '1' ),
				array( 'blog_id' => '3', 'domain' => 'blog.wenpai.org', 'active' => '0' ),
			),
		) );
		$ref_html .= '<ul class="dm-tips-list">'
			. '<li><code>blog_id</code>：' . esc_html__( '目标 WordPress 多站点子站 ID（正整数，必填）。', 'wp-domain-mapping' ) . '</li>'
			. '<li><code>domain</code>：' . esc_html__( '不含 http:// 或 https:// 的纯域名，支持多级子域与 IDN（必填）。', 'wp-domain-mapping' ) . '</li>'
			. '<li><code>active</code>：' . esc_html__( '填 1 设为该站点主域名，填 0 作为附加别名域（必填）。', 'wp-domain-mapping' ) . '</li>'
			. '</ul>';

		if ( method_exists( 'Wenpai_Admin_UI', 'disclosure' ) ) {
			Wenpai_Admin_UI::disclosure( array(
				'title'     => __( '标准 CSV 列格式说明', 'wp-domain-mapping' ),
				'desc'      => __( '三列结构：blog_id, domain, active', 'wp-domain-mapping' ),
				'body_html' => $ref_html,
			) );
		} else {
			Wenpai_Admin_UI::card_open( array( 'title' => __( '标准 CSV 列格式说明', 'wp-domain-mapping' ), 'tile' => false ) );
			echo $ref_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			Wenpai_Admin_UI::card_close();
		}
		echo '</div>';
	}
}
