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

		echo '<div class="wenpai-stack wenpai-measure-wide">';
		Wenpai_Admin_UI::card_open( array( 'title' => __( '批量域名后缀替换', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="wpdm_console_action" value="batch_rewrite">';
		echo '<div class="dm-switch-list">';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Re-populates form values after verified POST preview.
		$is_rw_post   = isset( $_POST['wpdm_console_action'] ) && 'batch_rewrite' === sanitize_key( (string) wp_unslash( $_POST['wpdm_console_action'] ) );
		$val_old      = $is_rw_post ? sanitize_text_field( (string) wp_unslash( $_POST['old_suffix'] ?? '' ) ) : '';
		$val_new      = $is_rw_post ? sanitize_text_field( (string) wp_unslash( $_POST['new_suffix'] ?? '' ) ) : '';
		$val_scheme   = $is_rw_post ? sanitize_key( (string) wp_unslash( $_POST['target_scheme'] ?? 'preserve' ) ) : 'preserve';
		$val_subdoms  = $is_rw_post ? ! empty( $_POST['include_subdomains'] ) : true;
		$val_mapped   = $is_rw_post ? ! empty( $_POST['rewrite_mapped_domains'] ) : true;

		$old_in = '<input type="text" id="dm-rw-old" name="old_suffix" class="dm-row-input" value="' . esc_attr( $val_old ) . '" required placeholder="old.wenpai.org">';
		echo $this->control_row_html( 'dm-rw-old', __( '原域名后缀', 'wp-domain-mapping' ), $old_in ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$new_in = '<input type="text" id="dm-rw-new" name="new_suffix" class="dm-row-input" value="' . esc_attr( $val_new ) . '" required placeholder="new.wenpai.org">';
		echo $this->control_row_html( 'dm-rw-new', __( '目标域名后缀', 'wp-domain-mapping' ), $new_in ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$scheme_sel = '<select id="dm-rw-scheme" name="target_scheme" class="dm-row-input">'
			. '<option value="preserve"' . selected( $val_scheme, 'preserve', false ) . '>' . esc_html__( '保持原协议', 'wp-domain-mapping' ) . '</option>'
			. '<option value="https"' . selected( $val_scheme, 'https', false ) . '>HTTPS</option>'
			. '<option value="http"' . selected( $val_scheme, 'http', false ) . '>HTTP</option>'
			. '</select>';
		echo $this->control_row_html( 'dm-rw-scheme', __( '目标协议', 'wp-domain-mapping' ), $scheme_sel ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-rw-subdomains', 'include_subdomains', __( '包含子域名', 'wp-domain-mapping' ), $val_subdoms, __( '同时匹配以原域名后缀结尾的全部子站子域名。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-rw-mapped', 'rewrite_mapped_domains', __( '同步改写已映射域名', 'wp-domain-mapping' ), $val_mapped, __( '同步替换已绑定域名表中匹配后缀的独立域名。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
		Wenpai_Admin_UI::card_foot( array(
			'start'   => true,
			'meta'    => __( '建议先预览差异，正式执行前系统会自动生成回滚快照', 'wp-domain-mapping' ),
			'actions' => array(
				array(
					'type'    => 'submit',
					'name'    => 'rewrite_mode',
					'value'   => 'preview',
					'variant' => 'secondary',
					'label'   => __( '预览变更', 'wp-domain-mapping' ),
				),
				array(
					'type'    => 'submit',
					'name'    => 'rewrite_mode',
					'value'   => 'execute',
					'variant' => 'primary',
					'label'   => __( '执行替换', 'wp-domain-mapping' ),
					'attrs'   => array(
						'data-wenpai-confirm'        => __( '即将对匹配子站执行批量 URL 改写并写入回滚快照，请先确认已完成差异预览。是否继续执行？', 'wp-domain-mapping' ),
						'data-wenpai-confirm-title'  => __( '确认执行批量改写', 'wp-domain-mapping' ),
						'data-wenpai-confirm-danger' => '1',
						'data-wenpai-confirm-ok'     => __( '确认执行', 'wp-domain-mapping' ),
					),
				),
			),
		) );
		echo '</form>';
		Wenpai_Admin_UI::card_close();

		if ( is_array( $this->last_rewrite_result ) ) {
			$rw_diffs     = isset( $this->last_rewrite_result['diffs'] ) && is_array( $this->last_rewrite_result['diffs'] ) ? $this->last_rewrite_result['diffs'] : array();
			$rw_conflicts = isset( $this->last_rewrite_result['conflicts'] ) && is_array( $this->last_rewrite_result['conflicts'] ) ? $this->last_rewrite_result['conflicts'] : array();
			$is_executed  = ! empty( $this->last_rewrite_result['executed'] );
			$plan_rows    = array();
			foreach ( $rw_diffs as $row ) {
				$mapped_cnt  = count( (array) ( $row['mapped_domains_diff'] ?? array() ) );
				$to_text     = (string) ( $row['new_domain'] ?? '' );
				if ( $mapped_cnt > 0 ) {
					$to_text .= sprintf( __( '（含 %d 条映射域）', 'wp-domain-mapping' ), $mapped_cnt );
				}
				$plan_rows[] = array(
					'blog_id' => '#' . (int) ( $row['blog_id'] ?? 0 ),
					'from'    => (string) ( $row['old_domain'] ?? '' ),
					'to'      => $to_text,
					'status'  => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => $is_executed ? __( '已更新', 'wp-domain-mapping' ) : __( '待更新', 'wp-domain-mapping' ), 'state' => 'ok' ) ) ),
				);
			}
			foreach ( $rw_conflicts as $crow ) {
				$plan_rows[] = array(
					'blog_id' => '#' . (int) ( $crow['blog_id'] ?? 0 ),
					'from'    => (string) ( $crow['site_name'] ?? '—' ),
					'to'      => (string) ( $crow['target_domain'] ?? '' ),
					'status'  => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => __( '冲突跳过', 'wp-domain-mapping' ), 'state' => 'bad' ) ) ),
				);
			}
			if ( ! empty( $plan_rows ) ) {
				Wenpai_Admin_UI::card_open( array( 'title' => $is_executed ? __( '最近一次批量替换结果', 'wp-domain-mapping' ) : __( '最近一次差异预览结果', 'wp-domain-mapping' ), 'tile' => false ) );
				echo '<div class="wenpai-table-wrap">';
				Wenpai_Admin_UI::table( array(
					'columns' => array( 'blog_id' => array( 'label' => __( '站点', 'wp-domain-mapping' ), 'num' => true ), 'from' => __( '原域名', 'wp-domain-mapping' ), 'to' => __( '新域名', 'wp-domain-mapping' ), 'status' => __( '状态', 'wp-domain-mapping' ) ),
					'rows'    => $plan_rows,
				) );
				echo '</div>';
				Wenpai_Admin_UI::card_close();
			}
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
		if ( empty( $snap_rows ) ) {
			Wenpai_Admin_UI::empty_state( array(
				'icon' => 'refresh',
				'text' => __( '还没有改写快照', 'wp-domain-mapping' ),
				'meta' => __( '执行批量域名改写后，系统会自动保留快照，可随时恢复快照。', 'wp-domain-mapping' ),
			) );
		} else {
			echo '<div class="wenpai-table-wrap">';
			Wenpai_Admin_UI::table( array(
				'columns' => array(
					'id'      => __( '快照编号', 'wp-domain-mapping' ),
					'count'   => array( 'label' => __( '涉及站点数', 'wp-domain-mapping' ), 'num' => true ),
					'created' => array( 'label' => __( '创建时间', 'wp-domain-mapping' ), 'num' => true ),
					'action'  => __( '操作', 'wp-domain-mapping' ),
				),
				'rows'    => $snap_rows,
			) );
			echo '</div>';
		}
		Wenpai_Admin_UI::card_close();
		echo '</div>';
	}

	/** Sub-view 4b: CSV batch export & import wired directly to trait-tools-import-export.php. */
	private function render_import_export_section(): void {
		$post_url     = $this->page_url( array( 'tab' => 'tools', 'section' => 'import-export' ) );
		$export_nonce = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( 'domain_mapping_export', 'domain_mapping_export_nonce', true, false ) : '';
		$import_nonce = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( 'domain_mapping_import', 'domain_mapping_import_nonce', true, false ) : '';

		echo '<div class="wenpai-stack wenpai-measure-wide">';

		Wenpai_Admin_UI::card_open( array( 'title' => __( '导出域名映射 CSV', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo $export_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="domain_mapping_export" value="1">';
		echo '<div class="dm-switch-list">';
		echo $this->input_row_html( 'dm-exp-blog-id', 'blog_id_filter', __( '按站点 ID 筛选', 'wp-domain-mapping' ), '', __( '留空导出全网映射', 'wp-domain-mapping' ), __( '留空导出全网所有映射记录，填具体站点 ID 仅导出该子站映射。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-exp-header', 'include_header', __( '包含表头列', 'wp-domain-mapping' ), true, __( '首行输出标准三列字段名：blog_id、domain、active。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
		Wenpai_Admin_UI::card_foot( array(
			'start'   => true,
			'meta'    => __( '导出标准 UTF-8 CSV，可用于离线备份或跨环境迁移', 'wp-domain-mapping' ),
			'actions' => array(
				array( 'type' => 'submit', 'variant' => 'secondary', 'label' => __( '导出 CSV', 'wp-domain-mapping' ) ),
			),
		) );
		echo '</form>';
		Wenpai_Admin_UI::card_close();

		Wenpai_Admin_UI::card_open( array( 'title' => __( '上传导入 CSV 文件', 'wp-domain-mapping' ), 'tile' => false ) );
		echo '<form method="post" action="' . esc_url( $post_url ) . '" enctype="multipart/form-data" class="dm-import-csv-form">';
		echo $import_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="domain_mapping_import" value="1">';
		echo '<div class="dm-switch-list">';
		$csv_file_in = '<input type="file" id="dm-imp-csv-file" name="csv_file" class="dm-file-input" accept=".csv,.txt" required>';
		echo $this->control_row_html( 'dm-imp-csv-file', __( '选择 CSV 文件', 'wp-domain-mapping' ), $csv_file_in, __( '最大 5MB，支持 UTF-8 与 UTF-8 BOM 编码。', 'wp-domain-mapping' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-imp-header', 'has_header', __( '首行为列标题', 'wp-domain-mapping' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-imp-update', 'update_existing', __( '更新已存在的域名映射', 'wp-domain-mapping' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->switch_row_html( 'dm-imp-validate', 'validate_sites', __( '校验站点 ID 是否存在', 'wp-domain-mapping' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
		Wenpai_Admin_UI::card_foot( array(
			'start'   => true,
			'meta'    => __( '按行校验域名格式并实时输出导入明细', 'wp-domain-mapping' ),
			'actions' => array(
				array( 'type' => 'submit', 'variant' => 'primary', 'class' => 'dm-import-submit-btn', 'label' => __( '导入 CSV', 'wp-domain-mapping' ) ),
			),
		) );
		echo '</form>';

		echo '<div class="dm-import-progress" hidden>';
		echo '<p class="dm-import-progress-text">' . esc_html__( '正在上传并导入 CSV...', 'wp-domain-mapping' ) . '</p>';
		echo '<div class="dm-progress-track"><div class="dm-progress-fill dm-import-progress-fill"></div></div>';
		echo '</div>';
		echo '<div class="dm-import-results" hidden><div class="dm-import-summary"></div><div class="dm-import-details"></div></div>';
		Wenpai_Admin_UI::card_close();

		$ref_html = '<div class="wenpai-table-wrap">' . Wenpai_Admin_UI::table_html( array(
			'columns' => array(
				'blog_id' => 'blog_id',
				'domain'  => 'domain',
				'active'  => 'active',
			),
			'rows'    => array(
				array( 'blog_id' => '2', 'domain' => 'shop.wenpai.org', 'active' => '1' ),
				array( 'blog_id' => '3', 'domain' => 'blog.wenpai.org', 'active' => '0' ),
			),
		) ) . '</div>';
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
