<?php
/**
 * Unified 4.0 Network Admin Console (`Wenpai_Admin_Shell`) for WP Domain Mapping.
 *
 * Consolidates legacy `domain-mapping`, `domains`, and `domain-mapping-v3-tools`
 * pages into a single Network Admin entry (`domain-mapping`) with 6 tabs:
 * `domains`, `dual-host`, `rewriter`, `health`, `settings`, and `help`.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-admin-console-tabs-core.php';
require_once __DIR__ . '/trait-admin-console-tabs-ops.php';

class WP_Domain_Mapping_Admin_Shell_Console {

	use WP_Domain_Mapping_Admin_Console_Tabs_Core_Trait;
	use WP_Domain_Mapping_Admin_Console_Tabs_Ops_Trait;

	const PAGE_SLUG    = 'domain-mapping';
	const NONCE_ACTION = 'wpdm_console_action';

	/** @var self|null */
	private static $instance = null;

	/** @var array{level:string,text:string}|null */
	private $flash_notice = null;

	/** @var array<string, mixed>|null */
	private $last_rewrite_result = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'wenpai_site_diagnostics', array( $this, 'filter_site_diagnostics' ) );
		}
		if ( function_exists( 'add_action' ) ) {
			add_action( 'admin_init', array( $this, 'maybe_redirect_legacy_pages' ) );
		}
	}

	/** Builds canonical Network Admin console URL without hardcoding admin.php. */
	public function page_url( array $args = array() ): string {
		$parent = function_exists( 'apply_filters' ) ? (string) apply_filters( 'wpmultisite_hub_parent_slug', '' ) : '';
		$file   = '' !== $parent ? 'admin.php' : 'settings.php';
		$base   = function_exists( 'network_admin_url' ) ? network_admin_url( $file ) : $file;
		$query  = array_merge( array( 'page' => self::PAGE_SLUG ), $args );
		return function_exists( 'add_query_arg' ) ? (string) add_query_arg( $query, $base ) : $base . '?' . http_build_query( $query );
	}

	/** Redirects legacy `domains` and `domain-mapping-v3-tools` URLs to unified tabs. */
	public function maybe_redirect_legacy_pages(): void {
		if ( function_exists( 'is_network_admin' ) && ! is_network_admin() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Legacy bookmark redirect.
		$page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : '';
		if ( 'domains' === $page ) {
			$args = array( 'tab' => 'domains' );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserves blog filter.
			if ( ! empty( $_GET['blog_id'] ) ) {
				$args['blog_id'] = absint( $_GET['blog_id'] );
			}
			if ( function_exists( 'wp_safe_redirect' ) ) {
				wp_safe_redirect( $this->page_url( $args ) );
				exit;
			}
		} elseif ( 'domain-mapping-v3-tools' === $page ) {
			if ( function_exists( 'wp_safe_redirect' ) ) {
				wp_safe_redirect( $this->page_url( array( 'tab' => 'dual-host' ) ) );
				exit;
			}
		}
	}

	/** Resolves white-label display identity via `wenpai_plugin_display`. */
	public function resolve_display(): array {
		$defaults = array( 'name' => __( '文派多站点域名绑定', 'wp-domain-mapping' ), 'hide_vendor_links' => false );
		$display  = $defaults;
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'wenpai_plugin_display', $defaults, 'wp-domain-mapping' );
			if ( is_array( $filtered ) ) {
				$display = array_merge( $defaults, $filtered );
			}
		}
		$name = ! empty( $display['name'] ) ? (string) $display['name']
			: ( ! empty( $display['brand'] ) ? (string) $display['brand'] : $defaults['name'] );

		return array( 'name' => $name, 'hide_vendor_links' => ! empty( $display['hide_vendor_links'] ) );
	}

	/** Contributes summary diagnostics for WenPai Leaf (`wenpai_site_diagnostics`). */
	public function filter_site_diagnostics( $entries ): array {
		global $wpdb;
		$entries = is_array( $entries ) ? $entries : array();
		$count   = 0;
		if ( dm_table_exists( 'domains' ) ) {
			$tables = dm_get_table_names();
			$count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tables['domains']}" );
		}
		$sunrise = WP_Domain_Mapping_Checker::check_sunrise_status();
		$ver     = defined( 'WP_DOMAIN_MAPPING_VERSION' ) ? (string) WP_DOMAIN_MAPPING_VERSION : '3.0.0';

		$entries['wp-domain-mapping'] = array(
			'slug'        => 'wp-domain-mapping',
			'label'       => __( '文派多站点域名绑定', 'wp-domain-mapping' ),
			'plugin_name' => 'WP Domain Mapping',
			'version'     => $ver,
			'summary'     => sprintf(
				__( '已映射域名 %1$d 条，sunrise.php %2$s', 'wp-domain-mapping' ),
				$count,
				! empty( $sunrise['ready'] ) ? __( '已就绪', 'wp-domain-mapping' ) : __( '待配置', 'wp-domain-mapping' )
			),
		);
		return $entries;
	}

	/** Renders the unified 4.0 console page (non-blocking even if sunrise.php is unconfigured). */
	public function render_page( string $forced_tab = '' ): void {
		if ( ! dm_is_site_admin() ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( esc_html__( '需要网络超级管理员权限。', 'wp-domain-mapping' ), '', array( 'response' => 403 ) );
			}
			return;
		}

		if ( isset( $_POST['wpdm_console_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified inside handle_post().
			$this->handle_post();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector.
		$raw_tab = '' !== $forced_tab ? $forced_tab : ( isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : 'domains' );
		$tab     = in_array( $raw_tab, array( 'domains', 'dual-host', 'rewriter', 'health', 'settings', 'help' ), true ) ? $raw_tab : 'domains';

		$display = $this->resolve_display();
		$hide_wl = $display['hide_vendor_links'];
		$ver     = defined( 'WP_DOMAIN_MAPPING_VERSION' ) ? (string) WP_DOMAIN_MAPPING_VERSION : '3.0.0';

		$shell_args = array(
			'slug'           => 'wp-domain-mapping',
			'name'           => $display['name'],
			'mark_html'      => self::brand_mark_svg(),
			'current'        => 'help' === $tab ? '' : $tab,
			'tabs'           => array(
				array( 'id' => 'domains', 'label' => __( '域名列表', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'domains' ) ) ),
				array( 'id' => 'dual-host', 'label' => __( '双域路由', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'dual-host' ) ) ),
				array( 'id' => 'rewriter', 'label' => __( '批量改写', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'rewriter' ) ) ),
				array( 'id' => 'health', 'label' => __( '健康检查', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'health' ) ) ),
				array( 'id' => 'settings', 'label' => __( '设置与诊断', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'settings' ) ) ),
			),
			'help_url'       => $this->page_url( array( 'tab' => 'help' ) ),
			'help_label'     => __( '帮助', 'wp-domain-mapping' ),
			'whitelabel'     => $hide_wl,
			'version'        => $hide_wl ? $ver : 'WP Domain Mapping ' . $ver,
			'row_icon_style' => 'bare',
		);
		if ( ! $hide_wl ) {
			$shell_args['doc_url']   = 'https://wpcy.com/document';
			$shell_args['doc_label'] = __( '使用文档', 'wp-domain-mapping' );
		}

		class_exists( 'Wenpai_Admin_Shell', false )
			? Wenpai_Admin_Shell::open( $shell_args )
			: ( print '<div class="wenpai-app"><main class="wenpai-main wenpai-wrap">' );

		if ( is_array( $this->flash_notice ) && class_exists( 'Wenpai_Admin_UI', false ) ) {
			Wenpai_Admin_UI::notice( array( 'level' => $this->flash_notice['level'], 'fade' => 'ok' === $this->flash_notice['level'], 'text' => $this->flash_notice['text'] ) );
		}

		switch ( $tab ) {
			case 'dual-host': $this->render_dual_host_tab(); break;
			case 'rewriter':  $this->render_rewriter_tab(); break;
			case 'health':    $this->render_health_tab(); break;
			case 'settings':  $this->render_settings_tab( $hide_wl ); break;
			case 'help':      $this->render_help_tab( $hide_wl ); break;
			default:          $this->render_domains_tab(); break;
		}

		class_exists( 'Wenpai_Admin_Shell', false )
			? Wenpai_Admin_Shell::close( $shell_args )
			: ( print '</main></div>' );
	}

	/** Processes authenticated Network Admin console POST actions. */
	private function handle_post(): void {
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( self::NONCE_ACTION );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via check_admin_referer().
		$action = sanitize_key( (string) wp_unslash( $_POST['wpdm_console_action'] ?? '' ) );

		if ( 'add_domain' === $action ) {
			$blog_id = absint( $_POST['blog_id'] ?? 0 );
			$raw_dom = sanitize_text_field( (string) wp_unslash( $_POST['domain'] ?? '' ) );
			$active  = ! empty( $_POST['active'] ) ? 1 : 0;
			$check   = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_dom );
			if ( empty( $check['valid'] ) ) {
				$this->flash_notice = array( 'level' => 'bad', 'text' => (string) ( $check['message'] ?? __( '域名格式无效。', 'wp-domain-mapping' ) ) );
				return;
			}
			$ok = dm_add_domain( $blog_id, (string) $check['domain'], $active );
			$this->flash_notice = $ok
				? array( 'level' => 'ok', 'text' => sprintf( __( '已为站点 #%1$d 绑定域名 %2$s。', 'wp-domain-mapping' ), $blog_id, (string) $check['domain'] ) )
				: array( 'level' => 'bad', 'text' => __( '添加失败，域名可能已存在或数据表未初始化。', 'wp-domain-mapping' ) );
		} elseif ( 'set_primary' === $action ) {
			$blog_id = absint( $_POST['blog_id'] ?? 0 );
			$dom     = dm_clean_domain( sanitize_text_field( (string) wp_unslash( $_POST['domain'] ?? '' ) ) );
			$ok      = dm_update_domain( $dom, $blog_id, 1 );
			$this->flash_notice = $ok
				? array( 'level' => 'ok', 'text' => sprintf( __( '已将 %s 设为主域名。', 'wp-domain-mapping' ), $dom ) )
				: array( 'level' => 'bad', 'text' => __( '设置主域名失败。', 'wp-domain-mapping' ) );
		} elseif ( 'delete_domain' === $action ) {
			$dom = dm_clean_domain( sanitize_text_field( (string) wp_unslash( $_POST['domain'] ?? '' ) ) );
			$ok  = dm_delete_domain( $dom );
			$this->flash_notice = $ok
				? array( 'level' => 'ok', 'text' => sprintf( __( '已删除域名映射 %s。', 'wp-domain-mapping' ), $dom ) )
				: array( 'level' => 'bad', 'text' => __( '删除域名失败或记录不存在。', 'wp-domain-mapping' ) );
		} elseif ( 'save_dual_host' === $action ) {
			$res = WP_Domain_Mapping_Dual_Host::update_network_policy( array(
				'enabled'                         => ! empty( $_POST['enabled'] ),
				'network_admin_host'              => sanitize_text_field( (string) wp_unslash( $_POST['network_admin_host'] ?? '' ) ),
				'block_public_login'              => ! empty( $_POST['block_public_login'] ),
				'force_admin_https'               => ! empty( $_POST['force_admin_https'] ),
				'redirect_public_from_admin_host' => ! empty( $_POST['redirect_public_from_admin_host'] ),
			) );
			if ( is_wp_error( $res ) ) {
				$this->flash_notice = array( 'level' => 'bad', 'text' => $res->get_error_message() );
				return;
			}
			if ( ! empty( $_POST['site_blog_id'] ) ) {
				$sres = WP_Domain_Mapping_Dual_Host::set_site_admin_host( absint( $_POST['site_blog_id'] ), sanitize_text_field( (string) wp_unslash( $_POST['site_admin_host'] ?? '' ) ) );
				if ( is_wp_error( $sres ) ) {
					$this->flash_notice = array( 'level' => 'bad', 'text' => $sres->get_error_message() );
					return;
				}
			}
			$this->flash_notice = array( 'level' => 'ok', 'text' => __( '双域路由策略已保存。', 'wp-domain-mapping' ) );
		} elseif ( 'batch_rewrite' === $action ) {
			$dry = ( 'execute' !== sanitize_key( (string) wp_unslash( $_POST['rewrite_mode'] ?? 'preview' ) ) );
			$res = WP_Domain_Mapping_URL_Rewriter::rewrite( array(
				'old_suffix'             => sanitize_text_field( (string) wp_unslash( $_POST['old_suffix'] ?? '' ) ),
				'new_suffix'             => sanitize_text_field( (string) wp_unslash( $_POST['new_suffix'] ?? '' ) ),
				'target_scheme'          => sanitize_key( (string) wp_unslash( $_POST['target_scheme'] ?? 'preserve' ) ),
				'include_subdomains'     => ! empty( $_POST['include_subdomains'] ),
				'rewrite_mapped_domains' => ! empty( $_POST['rewrite_mapped_domains'] ),
				'dry_run'                => $dry,
			) );
			if ( is_wp_error( $res ) ) {
				$this->flash_notice = array( 'level' => 'bad', 'text' => $res->get_error_message() );
				return;
			}
			$this->last_rewrite_result = $res;
			$this->flash_notice        = array(
				'level' => 'ok',
				'text'  => $dry
					? sprintf( __( '预览完成：匹配 %1$d 个站点，冲突 %2$d 个。', 'wp-domain-mapping' ), (int) ( $res['matched_count'] ?? 0 ), (int) ( $res['conflict_count'] ?? 0 ) )
					: sprintf( __( '批量替换完成：已更新 %1$d 个站点，快照编号 %2$s。', 'wp-domain-mapping' ), (int) ( $res['updated_count'] ?? 0 ), (string) ( $res['snapshot_id'] ?? '' ) ),
			);
		} elseif ( 'restore_snapshot' === $action ) {
			$sid = sanitize_text_field( (string) wp_unslash( $_POST['snapshot_id'] ?? '' ) );
			$res = WP_Domain_Mapping_URL_Rewriter::restore_snapshot( $sid );
			$this->flash_notice = is_wp_error( $res )
				? array( 'level' => 'bad', 'text' => $res->get_error_message() )
				: array( 'level' => 'ok', 'text' => sprintf( __( '已从快照 %1$s 还原 %2$d 个站点。', 'wp-domain-mapping' ), $sid, (int) ( $res['restored_count'] ?? 0 ) ) );
		} elseif ( 'run_health_check' === $action ) {
			if ( class_exists( 'WP_Domain_Mapping_Tools' ) ) {
				WP_Domain_Mapping_Tools::get_instance()->scheduled_health_check();
			}
			$this->flash_notice = array( 'level' => 'ok', 'text' => __( '已启动域名批量健康检查队列。', 'wp-domain-mapping' ) );
		} elseif ( 'save_settings' === $action ) {
			$raw_ips = sanitize_text_field( (string) wp_unslash( $_POST['ipaddress'] ?? '' ) );
			$ip_ok   = true;
			foreach ( explode( ',', $raw_ips ) as $ip_item ) {
				$ip = trim( $ip_item );
				if ( '' !== $ip && ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					$ip_ok = false;
					break;
				}
			}
			if ( $ip_ok ) { update_site_option( 'dm_ipaddress', $raw_ips ); }
			$cname = sanitize_text_field( (string) wp_unslash( $_POST['cname'] ?? '' ) );
			update_site_option( 'dm_cname', ( ! preg_match( '/(--|\.\.)/', $cname ) && preg_match( '/^[a-zA-Z0-9.-]+$/', $cname ) ) ? $cname : '' );
			$redirect_admin = ! empty( $_POST['always_redirect_admin'] ) ? 1 : 0;
			update_site_option( 'dm_301_redirect', ! empty( $_POST['permanent_redirect'] ) ? 1 : 0 );
			update_site_option( 'dm_redirect_admin', $redirect_admin );
			update_site_option( 'dm_user_settings', ! empty( $_POST['dm_user_settings'] ) ? 1 : 0 );
			update_site_option( 'dm_no_primary_domain', ! empty( $_POST['dm_no_primary_domain'] ) ? 1 : 0 );
			update_site_option( 'dm_remote_login', ( $redirect_admin && ! empty( $_POST['dm_remote_login'] ) ) ? 1 : 0 );
			update_site_option( 'dm_show_toolbar_site_id', ! empty( $_POST['dm_show_toolbar_site_id'] ) ? 1 : 0 );
			$this->flash_notice = array( 'level' => 'ok', 'text' => __( '域名映射设置已保存。', 'wp-domain-mapping' ) );
		}
	}

	/** Non-blocking inline sunrise.php installation banner (replaces legacy wp_die()). */
	private function render_sunrise_banner_if_needed(): void {
		$sunrise = WP_Domain_Mapping_Checker::check_sunrise_status();
		if ( ! empty( $sunrise['ready'] ) || ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		Wenpai_Admin_UI::notice( array(
			'level' => 'warn',
			'text'  => __( 'sunrise.php 尚未启用：请将插件目录中的 sunrise.php 复制到 wp-content/sunrise.php，并在 wp-config.php 加入 define( "SUNRISE", "on" ); 后即可生效。', 'wp-domain-mapping' ),
		) );
	}

	private function page_head( string $title, string $lede = '' ): void {
		if ( class_exists( 'Wenpai_Admin_Shell', false ) ) {
			Wenpai_Admin_Shell::page_head( $title, $lede );
		}
	}

	/** Minimal 18x18 stroke-only globe/link SVG mark (no raw hex, inherits currentColor). */
	private static function brand_mark_svg(): string {
		return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
			. '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14.5 14.5 0 0 1 0 18"/><path d="M12 3a14.5 14.5 0 0 0 0 18"/></svg>';
	}
}
