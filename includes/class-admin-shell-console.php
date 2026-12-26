<?php
/**
 * Unified 4.0 Network Admin Console (`Wenpai_Admin_Shell`) for WP Domain Mapping.
 *
 * Consolidates legacy `domain-mapping`, `domains`, and `domain-mapping-v3-tools`
 * pages into a single Network Admin entry (`domain-mapping`) with 7 tabs:
 * `overview`, `domains`, `dns-health`, `dual-host`, `tools`, `settings`, and `help`.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-admin-console-visuals.php';
require_once __DIR__ . '/trait-admin-console-tabs-core.php';
require_once __DIR__ . '/trait-admin-console-tabs-dns-health.php';
require_once __DIR__ . '/trait-admin-console-tabs-tools.php';
require_once __DIR__ . '/trait-admin-console-tabs-ops.php';
require_once __DIR__ . '/trait-admin-console-sso-card.php';

class WP_Domain_Mapping_Admin_Shell_Console {

	use WP_Domain_Mapping_Admin_Console_Tabs_Core_Trait;
	use WP_Domain_Mapping_Admin_Console_Tabs_Dns_Health_Trait;
	use WP_Domain_Mapping_Admin_Console_Tabs_Tools_Trait;
	use WP_Domain_Mapping_Admin_Console_Tabs_Ops_Trait;
	use WP_Domain_Mapping_Admin_Console_SSO_Card_Trait;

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
			$args = array( 'tab' => 'domains', 'section' => 'list' );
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
		$display = $this->resolve_display();

		$entries['wp-domain-mapping'] = array(
			'slug'        => 'wp-domain-mapping',
			'label'       => $display['name'],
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

	/** Normalizes current tab and default subnav section (preserving legacy tab aliases). */
	private function resolve_route( string $forced_tab = '' ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector.
		$raw_tab = '' !== $forced_tab ? $forced_tab : ( isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : 'overview' );
		$aliases = array(
			'health'        => array( 'dns-health', 'health' ),
			'dns-setup'     => array( 'dns-health', 'dns' ),
			'rewriter'      => array( 'tools', 'rewriter' ),
			'import-export' => array( 'tools', 'import-export' ),
		);
		if ( isset( $aliases[ $raw_tab ] ) ) {
			return $aliases[ $raw_tab ];
		}
		$valid = array( 'overview', 'domains', 'dns-health', 'dual-host', 'tools', 'settings', 'help' );
		return array( in_array( $raw_tab, $valid, true ) ? $raw_tab : 'overview', '' );
	}

	/** Reads optional redirect feedback query args as a 4.0 notice when no POST flash exists. */
	private function resolve_query_notice(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect feedback flags.
		if ( ! empty( $_GET['checking'] ) ) {
			return array( 'level' => 'info', 'text' => __( '已启动域名批量健康检查，正在后台逐批检测 DNS、SSL 与 HTTP 状态。', 'wp-domain-mapping' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['checked'] ) ) {
			return array( 'level' => 'ok', 'text' => __( '域名健康检查已完成。', 'wp-domain-mapping' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['settings-updated'] ) ) {
			return array( 'level' => 'ok', 'text' => __( '巡检与告警设置已保存。', 'wp-domain-mapping' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$err = isset( $_GET['error'] ) ? sanitize_key( (string) wp_unslash( $_GET['error'] ) ) : '';
		if ( 'no_domains' === $err ) {
			return array( 'level' => 'warn', 'text' => __( '当前暂无可供检测的映射域名或子站域名。', 'wp-domain-mapping' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$export = isset( $_GET['export'] ) ? sanitize_key( (string) wp_unslash( $_GET['export'] ) ) : '';
		if ( 'empty' === $export ) {
			return array( 'level' => 'warn', 'text' => __( '未找到符合筛选条件的域名映射记录，无法导出 CSV。', 'wp-domain-mapping' ) );
		}
		if ( 'success' === $export ) {
			return array( 'level' => 'ok', 'text' => __( '域名映射已成功导出为 CSV。', 'wp-domain-mapping' ) );
		}
		return null;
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

		list( $tab, $default_section ) = $this->resolve_route( $forced_tab );

		$display = $this->resolve_display();
		$hide_wl = $display['hide_vendor_links'];
		$ver     = defined( 'WP_DOMAIN_MAPPING_VERSION' ) ? (string) WP_DOMAIN_MAPPING_VERSION : '3.0.0';

		$ico        = static fn( string $n ): string => class_exists( 'Wenpai_Admin_Icons', false ) ? (string) Wenpai_Admin_Icons::svg( $n ) : '';
		$shell_args = array(
			'slug'           => 'wp-domain-mapping',
			'name'           => $display['name'],
			'mark_html'      => self::brand_mark_svg(),
			'current'        => 'help' === $tab ? '' : $tab,
			'tabs'           => array(
				array( 'id' => 'overview', 'label' => __( '概览', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'overview' ) ), 'icon_html' => $ico( 'home' ) ),
				array( 'id' => 'domains', 'label' => __( '域名', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'domains' ) ), 'icon_html' => $ico( 'link' ) ),
				array( 'id' => 'dns-health', 'label' => __( '健康检查', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'dns-health' ) ), 'icon_html' => $ico( 'shield-check' ) ),
				array( 'id' => 'dual-host', 'label' => __( '双域路由', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'dual-host' ) ), 'icon_html' => $ico( 'server' ) ),
				array( 'id' => 'tools', 'label' => __( '批量工具', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'tools' ) ), 'icon_html' => $ico( 'tools' ) ),
				array( 'id' => 'settings', 'label' => __( '设置', 'wp-domain-mapping' ), 'url' => $this->page_url( array( 'tab' => 'settings' ) ), 'icon_html' => $ico( 'settings' ) ),
			),
			'help_url'       => $this->page_url( array( 'tab' => 'help' ) ),
			'help_label'     => __( '帮助', 'wp-domain-mapping' ),
			'help_icon_html' => $ico( 'help' ),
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

		$notice = is_array( $this->flash_notice ) ? $this->flash_notice : $this->resolve_query_notice();
		if ( is_array( $notice ) && class_exists( 'Wenpai_Admin_UI', false ) ) {
			Wenpai_Admin_UI::notice( array( 'level' => $notice['level'], 'fade' => 'ok' === $notice['level'], 'text' => $notice['text'] ) );
		}

		switch ( $tab ) {
			case 'domains':    $this->render_domains_tab( $default_section ); break;
			case 'dns-health': $this->render_dns_health_tab( $default_section ); break;
			case 'dual-host':  $this->render_dual_host_tab( $hide_wl ); break;
			case 'tools':      $this->render_tools_tab( $default_section ); break;
			case 'settings':   $this->render_settings_tab( $hide_wl, $default_section ); break;
			case 'help':       $this->render_help_tab( $hide_wl ); break;
			default:           $this->render_overview_tab(); break;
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
			if ( $blog_id <= 0 && ! empty( $_POST['site_select'] ) ) {
				$blog_id = absint( $_POST['site_select'] );
			}
			if ( $blog_id <= 0 ) {
				$this->flash_notice = array( 'level' => 'bad', 'text' => __( '请选择有效站点或输入大于 0 的站点 ID。', 'wp-domain-mapping' ) );
				return;
			}
			$raw_dom = sanitize_text_field( (string) wp_unslash( $_POST['domain'] ?? '' ) );
			$active  = ! empty( $_POST['active'] ) ? 1 : 0;
			$check   = WP_Domain_Mapping_Checker::validate_bindable_host( $raw_dom );
			if ( empty( $check['valid'] ) ) {
				$err_msg = ! empty( $check['errors'] ) && is_array( $check['errors'] ) ? implode( ' ', $check['errors'] ) : __( '域名格式无效。', 'wp-domain-mapping' );
				$this->flash_notice = array( 'level' => 'bad', 'text' => $err_msg );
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
				? array( 'level' => 'ok', 'text' => sprintf( __( '已解除域名映射 %s。', 'wp-domain-mapping' ), $dom ) )
				: array( 'level' => 'bad', 'text' => __( '解除域名失败或记录不存在。', 'wp-domain-mapping' ) );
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
			$site_bid = absint( $_POST['site_blog_id'] ?? 0 );
			if ( $site_bid <= 0 && ! empty( $_POST['site_select'] ) ) {
				$site_bid = absint( $_POST['site_select'] );
			}
			if ( $site_bid > 0 ) {
				$sres = WP_Domain_Mapping_Dual_Host::set_site_admin_host( $site_bid, sanitize_text_field( (string) wp_unslash( $_POST['site_admin_host'] ?? '' ) ) );
				if ( is_wp_error( $sres ) ) {
					$this->flash_notice = array( 'level' => 'bad', 'text' => $sres->get_error_message() );
					return;
				}
			}
			$this->flash_notice = array( 'level' => 'ok', 'text' => __( '双域路由策略已保存。', 'wp-domain-mapping' ) );
		} elseif ( 'save_sso_settings' === $action ) { $this->handle_save_sso_settings_post(); } elseif ( 'remove_site_admin_host' === $action ) {
			$site_bid = absint( $_POST['site_blog_id'] ?? 0 );
			if ( $site_bid > 0 ) {
				$sres = WP_Domain_Mapping_Dual_Host::set_site_admin_host( $site_bid, '' );
				$this->flash_notice = is_wp_error( $sres )
					? array( 'level' => 'bad', 'text' => $sres->get_error_message() )
					: array( 'level' => 'ok', 'text' => sprintf( __( '已移除站点 #%d 的独立后台主机覆盖。', 'wp-domain-mapping' ), $site_bid ) );
			}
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
		} elseif ( 'init_tables' === $action ) {
			$ok     = WP_Domain_Mapping_Core::get_instance()->create_tables( true );
			$all_ok = $ok && dm_table_exists( 'domains', true ) && dm_table_exists( 'logins', true ) && dm_table_exists( 'logs', true );
			$this->flash_notice = $all_ok
				? array( 'level' => 'ok', 'text' => __( '域名映射、登录令牌与操作日志 3 张数据表已全部初始化完成。', 'wp-domain-mapping' ) )
				: array( 'level' => 'bad', 'text' => __( '数据表初始化未完全成功，请检查数据库用户建表权限。', 'wp-domain-mapping' ) );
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
			if ( ! $ip_ok ) {
				$this->flash_notice = array( 'level' => 'bad', 'text' => __( '服务器 IP 地址格式无效，请检查后重试。', 'wp-domain-mapping' ) );
				return;
			}
			update_site_option( 'dm_ipaddress', $raw_ips );
			$cname = sanitize_text_field( (string) wp_unslash( $_POST['cname'] ?? '' ) );
			update_site_option( 'dm_cname', ( '' !== $cname && ! preg_match( '/(--|\.\.)/', $cname ) && preg_match( '/^[a-zA-Z0-9.-]+$/', $cname ) ) ? $cname : '' );
			$redirect_admin = ! empty( $_POST['always_redirect_admin'] ) ? 1 : 0;
			update_site_option( 'dm_301_redirect', ! empty( $_POST['permanent_redirect'] ) ? 1 : 0 );
			update_site_option( 'dm_redirect_admin', $redirect_admin );
			update_site_option( 'dm_user_settings', ! empty( $_POST['dm_user_settings'] ) ? 1 : 0 );
			update_site_option( 'dm_no_primary_domain', ! empty( $_POST['dm_no_primary_domain'] ) ? 1 : 0 );
			update_site_option( 'dm_remote_login', ( $redirect_admin && ! empty( $_POST['dm_remote_login'] ) ) ? 1 : 0 );
			update_site_option( 'dm_show_toolbar_site_id', ! empty( $_POST['dm_show_toolbar_site_id'] ) ? 1 : 0 );
			$this->flash_notice = array( 'level' => 'ok', 'text' => __( '服务器配置与域名映射选项已保存。', 'wp-domain-mapping' ) );
		}
	}

	/** Tab 1 (Default): First-screen overview with SSL/DNS health posture and priority domains. */
	private function render_overview_tab(): void {
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		global $wpdb;
		$this->render_sunrise_banner_if_needed();
		$all_domains = array();
		if ( dm_table_exists( 'domains' ) ) {
			$tables      = dm_get_table_names();
			$all_domains = (array) $wpdb->get_results( "SELECT blog_id, domain, active FROM {$tables['domains']} ORDER BY blog_id ASC, active DESC, domain ASC" );
		}
		$summary     = WP_Domain_Mapping_Admin_Console_Visuals::summarize_domains_health( $all_domains );
		$policy      = WP_Domain_Mapping_Dual_Host::get_network_policy();
		$domains_url = $this->page_url( array( 'tab' => 'domains', 'section' => 'list' ) );
		$health_url  = $this->page_url( array( 'tab' => 'dns-health', 'section' => 'health' ) );
		echo '<div class="wenpai-stack wenpai-measure-wide">';
		WP_Domain_Mapping_Admin_Console_Visuals::render_overview_hero_card( $summary, $all_domains, $policy, $health_url );
		WP_Domain_Mapping_Admin_Console_Visuals::render_overview_domains_card( $all_domains, $domains_url );
		echo '</div>';
	}

	/** Non-blocking inline sunrise.php installation banner (replaces legacy wp_die()). */
	private function render_sunrise_banner_if_needed(): void {
		$sunrise = WP_Domain_Mapping_Checker::check_sunrise_status();
		if ( ! empty( $sunrise['ready'] ) || ! class_exists( 'Wenpai_Admin_UI', false ) ) {
			return;
		}
		Wenpai_Admin_UI::notice( array(
			'level' => 'warn',
			'text'  => __( "sunrise.php 尚未启用：请将插件目录中的 sunrise.php 复制到 wp-content/sunrise.php，并在 wp-config.php 加入 define( 'SUNRISE', 'on' ); 后生效。", 'wp-domain-mapping' ),
		) );
	}

	/** Renders a 4.0 capsule switch row inside a form using kit helpers. */
	protected function switch_row_html( string $id, string $name, string $label, bool $checked, string $tip = '', array $row_attrs = array() ): string {
		$switch = class_exists( 'Wenpai_Admin_Settings', false ) && method_exists( 'Wenpai_Admin_Settings', 'switch_html' )
			? Wenpai_Admin_Settings::switch_html( array(
				'id'         => $id,
				'name'       => $name,
				'checked'    => $checked,
				'labelledby' => $id . '-label',
			) )
			: '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '>';

		$row_args = array(
			'title'        => $label,
			'title_id'     => $id . '-label',
			'icon_style'   => 'none',
			'control_html' => $switch,
			'class'        => 'dm-switch-row',
		);
		if ( '' !== $tip ) {
			$row_args['tip'] = $tip;
		}
		if ( ! empty( $row_attrs ) ) {
			$row_args['attrs'] = $row_attrs;
		}
		return Wenpai_Admin_UI::row_html( $row_args );
	}

	/** Renders a 4.0 horizontal control row (select, file, number, email, text) aligned cleanly with switch rows. */
	protected function control_row_html( string $id, string $label, string $control_html, string $tip = '', string $desc = '', array $row_attrs = array() ): string {
		$row_args = array(
			'title'        => $label,
			'title_id'     => $id . '-label',
			'icon_style'   => 'none',
			'control_html' => $control_html,
			'class'        => 'dm-switch-row',
		);
		if ( '' !== $tip ) {
			$row_args['tip'] = $tip;
		}
		if ( '' !== $desc ) {
			$row_args['desc'] = $desc;
		}
		if ( ! empty( $row_attrs ) ) {
			$row_args['attrs'] = $row_attrs;
		}
		return Wenpai_Admin_UI::row_html( $row_args );
	}

	/** Renders a 4.0 horizontal text-input row aligned cleanly with switch rows. */
	protected function input_row_html( string $id, string $name, string $label, string $value, string $placeholder = '', string $tip = '', string $desc = '' ): string {
		$control = '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="dm-row-input" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $placeholder ) . '">';
		return $this->control_row_html( $id, $label, $control, $tip, $desc );
	}

	/** Renders a field label span with an optional on-demand `?` tip popover. */
	protected function label_with_tip_html( string $label, string $tip = '' ): string {
		$tip_html = ( '' !== $tip && class_exists( 'Wenpai_Admin_UI', false ) && method_exists( 'Wenpai_Admin_UI', 'tip_html' ) )
			? Wenpai_Admin_UI::tip_html( array( 'text' => $tip, 'label' => sprintf( __( '关于「%s」的说明', 'wp-domain-mapping' ), $label ) ) )
			: '';
		return '<span class="dm-field__label">' . esc_html( $label ) . $tip_html . '</span>';
	}

	private function page_head( string $title, string $lede = '' ): void {
		if ( class_exists( 'Wenpai_Admin_Shell', false ) ) {
			Wenpai_Admin_Shell::page_head( $title, $lede );
		}
	}

	/** Unified official WPMultisite circular brand mark (shared across Network & Subsite screens). */
	public static function brand_mark_svg(): string {
		$icons_class = '\\WPMU_Dashboard\\Icons\\GutenbergIcons';
		if ( class_exists( $icons_class ) && is_callable( array( $icons_class, 'brand_mark_svg' ) ) ) {
			return (string) call_user_func( array( $icons_class, 'brand_mark_svg' ), 18 );
		}
		return '<svg class="wpmud-brand-mark" width="18" height="18" viewBox="46 46 244 246" fill="currentColor" aria-hidden="true" focusable="false"><path d="M55.5 163c4.5-1.3 29.5 0.9 30.9-0.6c1.3-1.3 0.5-3 0.8-4.6c1.4-7.1 4.1-16.8 7.8-23.1c15.5-26.3 40-44 71.5-44c4.7 0 12.9-0.1 17.3 1.5c6.6 2.6 22.9 5.6 27.9 10.8c2.9 2.9 7.5 5.4 10.5 8.5c6.9 7.1 12.4 14.3 17.5 22.5c5 7.9 6.9 20.2 7.6 29.6c0 1.1 0.7 1.9 0.8 2.9c0.3 4.5-0.4 8.5-0.9 12.8c-2.7 27.4-14.7 46.9-37.6 62.3c-8.2 5.6-21.8 9.6-31.6 10.5c-4.3 0.3-23.3-1.2-25.5-0.1c-2.1 1-13 26.1-15.3 30c-0.3 0.6-0.1 1.4 0 2c20.1 0.2 40.7 1.5 60.3-3c9.6-2.2 18.8-6.3 27.3-11.1c22.2-12.7 38-32.9 47.3-56.5c2.5-6.4 4.9-13.1 6.2-19.9l1-12.5c1.3-13.1-0.3-26.2-3.3-39.1l-2.8-11.3l-3-6.5l-4.5-9.5l-9.8-14c-4.9-6.6-11-12.4-17.5-17.5c-5.5-4.4-11.5-8.8-17.8-12.2c-3.8-2.1-7.7-3.2-11.8-4.6c-5.9-2-11.4-3.6-17.6-4.8c-6.3-1.3-12.6-2.6-19.1-2.9c-27-1.4-56 8-76.8 25.5c-12.8 10.8-24.1 24.3-30.9 39.8c-0.9 2-1.4 4-2.1 6.1c-0.6 1.6-1.6 3.1-2.1 4.7l-1.6 6.7c-1.3 4.9-3 9.9-3.5 15.1c-0.2 2.2-0.7 4.5 0.4 6.5Z"/><path d="M123.5 282.8c9.1-17.5 16.7-35.9 26.2-53.1c3.7-6.5 6.4-14 10.1-20.6c0.6-0.9 0.4-1.2 0-2.1c-6.2 0-13.3 0.7-19.3-0.3c0-2.3 1.8-5.3 2.5-7.6c1.8-5.7 11.5-33.2 10.8-36.6c-4 0-29.8-0.9-31.4 0.3c-1.2 0.9-14.3 52.6-16.6 58.9c-0.9 2.3-2.7 6.4-1.5 8.5c3.1 0 20.7-0.8 22.3 0.2c0.5 0.3 0.7 0.5 0.6 1c-0.6 2.8-0.1 5.4-0.4 8.1c-0.1 0.9-0.8 1.3-0.9 2.2c-0.2 5.2-3.9 40-2.4 41Z"/></svg>';
	}
}
