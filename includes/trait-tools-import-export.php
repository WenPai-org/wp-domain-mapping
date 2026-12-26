<?php
/**
 * CSV import/export handlers for WP_Domain_Mapping_Tools.
 *
 * @package WP Domain Mapping
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CSV import and export methods extracted from WP_Domain_Mapping_Tools.
 */
trait WP_Domain_Mapping_Tools_Import_Export_Trait {

    /**
     * Handle CSV export
     */
    public function handle_export() {
        if ( ! isset( $_POST['domain_mapping_export'] ) || ! $_POST['domain_mapping_export'] ) {
            return;
        }

        // Check permissions
        if ( ! current_user_can( 'manage_network_options' ) ) {
            wp_die( __( '您没有导出域名数据的权限。', 'wp-domain-mapping' ) );
        }

        // Verify nonce
        if ( ! isset( $_POST['domain_mapping_export_nonce'] ) || ! wp_verify_nonce( $_POST['domain_mapping_export_nonce'], 'domain_mapping_export' ) ) {
            wp_die( __( '安全校验未通过，请刷新页面后重试。', 'wp-domain-mapping' ) );
        }

        // Get options
        $include_header = isset( $_POST['include_header'] ) ? (bool) $_POST['include_header'] : false;
        $blog_id_filter = isset( $_POST['blog_id_filter'] ) && ! empty( $_POST['blog_id_filter'] ) ? intval( $_POST['blog_id_filter'] ) : 0;

        // Get domain mapping data safely (guard missing table).
        global $wpdb;
        $domains = array();
        if ( dm_table_exists( 'domains' ) ) {
            $sql = "SELECT blog_id, domain, active FROM {$this->tables['domains']}";
            if ( $blog_id_filter > 0 ) {
                $sql .= $wpdb->prepare( " WHERE blog_id = %d", $blog_id_filter );
            }
            $domains = (array) $wpdb->get_results( $sql, ARRAY_A );
        }

        if ( empty( $domains ) ) {
            // No data
            $redir_args = array( 'tab' => 'tools', 'section' => 'import-export', 'export' => 'empty' );
            $redir_url  = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
                ? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->page_url( $redir_args )
                : add_query_arg( array_merge( array( 'page' => 'domain-mapping' ), $redir_args ), network_admin_url( 'settings.php' ) );
            wp_safe_redirect( $redir_url );
            exit;
        }

        // Set up CSV output
        $filename = 'domain-mappings-' . gmdate( 'Y-m-d' ) . '.csv';

        if ( function_exists( 'nocache_headers' ) ) {
            nocache_headers();
        }
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

        $output = fopen( 'php://output', 'w' );

        // Add header row
        if ( $include_header ) {
            fputcsv( $output, array( 'blog_id', 'domain', 'active' ) );
        }

        // Add data rows (neutralize any CSV formula prefix).
        foreach ( $domains as $domain ) {
            $safe_row = array();
            foreach ( (array) $domain as $cell ) {
                $str        = (string) $cell;
                $safe_row[] = ( '' !== $str && in_array( $str[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? "'" . $str : $str;
            }
            fputcsv( $output, $safe_row );
        }

        fclose( $output );
        exit;
    }

    /**
     * AJAX handler for CSV import - FIXED
     */
    public function ajax_import_csv() {
        // Check permissions
        if ( ! current_user_can( 'manage_network_options' ) ) {
            wp_send_json_error( __( '您没有导入域名数据的权限。', 'wp-domain-mapping' ) );
        }

        // Verify nonce
        if ( ! isset( $_POST['domain_mapping_import_nonce'] ) || ! wp_verify_nonce( $_POST['domain_mapping_import_nonce'], 'domain_mapping_import' ) ) {
            wp_send_json_error( __( '安全校验未通过，请刷新页面后重试。', 'wp-domain-mapping' ) );
        }

        // Check if file was uploaded
        if ( ! isset( $_FILES['csv_file'] ) || $_FILES['csv_file']['error'] != UPLOAD_ERR_OK ) {
            wp_send_json_error( __( '未选择文件或文件上传失败。', 'wp-domain-mapping' ) );
        }

        // Check file size before processing
        if ($_FILES['csv_file']['size'] > 5 * 1024 * 1024) {
            wp_send_json_error(__( '文件大小超过 5MB 上限。', 'wp-domain-mapping' ));
            return;
        }

        // Improved file type validation
        $uploaded_filename = $_FILES['csv_file']['name'];
        $file_extension = strtolower(pathinfo($uploaded_filename, PATHINFO_EXTENSION));

        // Check file extension
        if ( ! in_array( $file_extension, array( 'csv', 'txt' ), true ) ) {
            wp_send_json_error( sprintf( __( '仅支持上传 CSV 文件，当前文件扩展名为：%s。', 'wp-domain-mapping' ), sanitize_text_field( $file_extension ) ) );
            return;
        }

        // Additional MIME type check (more reliable)
        $allowed_mime_types = array(
            'text/csv',
            'text/plain',
            'application/csv',
            'application/excel',
            'application/vnd.ms-excel',
            'application/vnd.msexcel'
        );

        $file_mime_type = '';

        // Method 1: Use finfo if available (most reliable)
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $file_mime_type = finfo_file($finfo, $_FILES['csv_file']['tmp_name']);
            finfo_close($finfo);
        }
        // Method 2: Fallback to mime_content_type if available
        elseif (function_exists('mime_content_type')) {
            $file_mime_type = mime_content_type($_FILES['csv_file']['tmp_name']);
        }
        // Method 3: Use WordPress built-in function
        else {
            $file_type_check = wp_check_filetype_and_ext($_FILES['csv_file']['tmp_name'], $uploaded_filename);
            $file_mime_type = $file_type_check['type'];
        }

        // Validate MIME type (but be more lenient since CSV files can have various MIME types)
        if (!empty($file_mime_type) && !in_array($file_mime_type, $allowed_mime_types)) {
            // Additional check: try to detect if file content looks like CSV
            $file_handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
            if ($file_handle) {
                $first_line = fgets($file_handle);
                fclose($file_handle);

                // Basic CSV content check - look for common CSV patterns
                $csv_patterns = array(
                    '/,/',           // Contains commas
                    '/;/',           // Contains semicolons (common in European CSV)
                    '/\t/',          // Contains tabs (TSV)
                    '/\r\n|\r|\n/'   // Contains line breaks
                );

                $looks_like_csv = false;
                foreach ($csv_patterns as $pattern) {
                    if (preg_match($pattern, $first_line)) {
                        $looks_like_csv = true;
                        break;
                    }
                }

                if ( ! $looks_like_csv ) {
                    wp_send_json_error( sprintf( __( '文件内容不是有效的 CSV 格式（类型：%s）。', 'wp-domain-mapping' ), sanitize_text_field( (string) $file_mime_type ) ) );
                    return;
                }
            }
        }

        // Get options
        $has_header = isset( $_POST['has_header'] ) ? (bool) $_POST['has_header'] : false;
        $update_existing = isset( $_POST['update_existing'] ) ? (bool) $_POST['update_existing'] : false;
        $validate_sites = isset( $_POST['validate_sites'] ) ? (bool) $_POST['validate_sites'] : true;

        // Open file
        $file = fopen( $_FILES['csv_file']['tmp_name'], 'r' );
        if ( ! $file ) {
            wp_send_json_error( __( '无法读取上传的 CSV 文件。', 'wp-domain-mapping' ) );
        }

        // Check for UTF-8 BOM and remove it
        $first_bytes = fread($file, 3);
        if ($first_bytes !== "\xEF\xBB\xBF") {
            // If no BOM found, rewind to beginning
            rewind($file);
        }
        // If BOM found, it's already skipped

        // Initialize counters and log
        $imported = 0;
        $skipped = 0;
        $errors = 0;
        $log = array();

        // Track processed domains to prevent duplicates
        $processed_domains = array();

        // Skip header row
        if ( $has_header ) {
            $header_row = fgetcsv( $file );
            if ($header_row === false) {
                fclose($file);
                wp_send_json_error(__( 'CSV 文件为空或无法解析表头。', 'wp-domain-mapping' ));
                return;
            }
        }

        // Process each row
        $row_num = $has_header ? 2 : 1; // Account for header row
        $processed_rows = 0;

        while ( ( $data = fgetcsv( $file ) ) !== false ) {
            $processed_rows++;

            // Skip empty rows
            if (empty($data) || (count($data) == 1 && empty($data[0]))) {
                $row_num++;
                continue;
            }

            // Check data format
            if ( count( $data ) < 3 ) {
                $log[] = array(
                    'status' => 'error',
                    'message' => sprintf( __( '第 %1$d 行：列数不足，至少需要 3 列，当前仅 %2$d 列。', 'wp-domain-mapping' ), $row_num, count( $data ) )
                );
                $errors++;
                $row_num++;
                continue;
            }

            // Parse data with trimming and clamp active flag strictly to 0/1.
            $blog_id = intval( trim( $data[0] ) );
            $domain  = dm_clean_domain( trim( $data[1] ) );
            $active  = ! empty( intval( trim( $data[2] ) ) ) ? 1 : 0;

            // Check if we've already processed this domain
            if ( isset( $processed_domains[$domain] ) ) {
                $log[] = array(
                    'status' => 'warning',
                    'message' => sprintf( __( '第 %1$d 行：域名 %2$s 在本次导入中重复，已跳过。', 'wp-domain-mapping' ), $row_num, $domain )
                );
                $skipped++;
                $row_num++;
                continue;
            }

            // Mark domain as processed
            $processed_domains[$domain] = true;

            // Validate blog_id
            if ( $blog_id <= 0 ) {
                $log[] = array(
                    'status' => 'error',
                    'message' => sprintf( __( '第 %1$d 行：站点 ID（%2$d）无效。', 'wp-domain-mapping' ), $row_num, $blog_id )
                );
                $errors++;
                $row_num++;
                continue;
            }

            // Validate site exists
            if ( $validate_sites && ! get_blog_details( $blog_id ) ) {
                $log[] = array(
                    'status' => 'error',
                    'message' => sprintf( __( '第 %1$d 行：站点 #%2$d 不存在。', 'wp-domain-mapping' ), $row_num, $blog_id )
                );
                $errors++;
                $row_num++;
                continue;
            }

            // Validate domain format
            if ( ! dm_validate_domain( $domain ) ) {
                $log[] = array(
                    'status' => 'error',
                    'message' => sprintf( __( '第 %1$d 行：域名格式无效（%2$s）。', 'wp-domain-mapping' ), $row_num, $domain )
                );
                $errors++;
                $row_num++;
                continue;
            }

            // Check if domain already exists
            $existing = dm_get_domain_by_name( $domain );

            if ( $existing ) {
                if ( $existing->blog_id != $blog_id ) {
                    $log[] = array(
                        'status' => 'error',
                        'message' => sprintf( __( '第 %1$d 行：域名 %2$s 已绑定至站点 #%3$d。', 'wp-domain-mapping' ), $row_num, $domain, $existing->blog_id )
                    );
                    $errors++;
                } elseif ( ! $update_existing ) {
                    $log[] = array(
                        'status' => 'warning',
                        'message' => sprintf( __( '第 %1$d 行：站点 #%3$d 已存在域名 %2$s，已跳过。', 'wp-domain-mapping' ), $row_num, $domain, $blog_id )
                    );
                    $skipped++;
                } else {
                    // Update existing domain
                    $success = dm_update_domain( $domain, $blog_id, $active );

                    if ( $success ) {
                        $log[] = array(
                            'status' => 'success',
                            'message' => sprintf( __( '第 %1$d 行：已更新站点 #%3$d 的域名 %2$s。', 'wp-domain-mapping' ), $row_num, $domain, $blog_id )
                        );
                        $imported++;
                    } else {
                        $log[] = array(
                            'status' => 'error',
                            'message' => sprintf( __( '第 %1$d 行：更新站点 #%3$d 的域名 %2$s 失败。', 'wp-domain-mapping' ), $row_num, $domain, $blog_id )
                        );
                        $errors++;
                    }
                }
            } else {
                // Add new domain
                $success = dm_add_domain( $blog_id, $domain, $active );

                if ( $success ) {
                    $log[] = array(
                        'status' => 'success',
                        'message' => sprintf( __( '第 %1$d 行：已为站点 #%3$d 新增域名 %2$s。', 'wp-domain-mapping' ), $row_num, $domain, $blog_id )
                    );
                    $imported++;
                } else {
                    $log[] = array(
                        'status' => 'error',
                        'message' => sprintf( __( '第 %1$d 行：为站点 #%3$d 新增域名 %2$s 失败。', 'wp-domain-mapping' ), $row_num, $domain, $blog_id )
                    );
                    $errors++;
                }
            }

            $row_num++;

            // Prevent timeout on large files
            if ($processed_rows % 100 == 0) {
                // Flush output and extend time limit
                if (function_exists('set_time_limit')) {
                    set_time_limit(30);
                }
            }
        }

        fclose( $file );

        // Build response
        $message = sprintf(
            __( '导入完成：成功 %1$d 条，跳过 %2$d 条，失败 %3$d 条。', 'wp-domain-mapping' ),
            $imported, $skipped, $errors
        );

        wp_send_json_success( array(
            'message' => $message,
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => $errors,
            'details' => $log,
            'processed_rows' => $processed_rows
        ) );
    }
}
