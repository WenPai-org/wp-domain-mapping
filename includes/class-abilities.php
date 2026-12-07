<?php
/**
 * WordPress 6.9+ Core Abilities API and WPBee Connect v0.4 dual-channel
 * registration for the 5 wpmu/* domain governance abilities.
 *
 * All 5 abilities strictly enforce Super Admin (`manage_network_options`)
 * permissions. All mutating abilities require two-phase confirmation
 * (`requires_confirm: true`) and default to `dry_run: true`.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-abilities-confirm.php';
require_once __DIR__ . '/trait-abilities-handlers.php';

/**
 * Dual-channel registrar for wpmu/* domain mapping and batch URL rewrite tools.
 */
class WP_Domain_Mapping_Abilities {

	use WP_Domain_Mapping_Abilities_Confirm_Trait;
	use WP_Domain_Mapping_Abilities_Handlers_Trait;

	/** Shared WPMultisite network governance ability category. */
	const CATEGORY = 'wpmu';

	/**
	 * Registers WordPress 6.9+ Core Abilities hooks and WPBee Connect filter.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 20 );
		add_filter( 'wp_ability_validate_input', array( __CLASS__, 'allow_null_optional_input' ), 10, 3 );
		add_filter( 'wpbee_connect_external_tools', array( __CLASS__, 'register_wpbee_tools' ) );
	}

	/**
	 * Registers the `wpmu` ability category if not already registered by wpmultisite-core.
	 *
	 * @return void
	 */
	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'WPMultisite 网络治理', 'wp-domain-mapping' ),
				'description' => __( 'WordPress 多站点站群域名映射、双主机路由、预检与批量 URL 治理能力。', 'wp-domain-mapping' ),
			)
		);
	}

	/**
	 * Registers all 5 wpmu/* domain abilities with WordPress 6.9+ Core Abilities API.
	 *
	 * @return void
	 */
	public static function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		foreach ( self::get_tools() as $name => $tool ) {
			if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ) {
				continue;
			}

			wp_register_ability(
				$name,
				array(
					'label'               => $tool['label'],
					'description'         => $tool['description'],
					'category'            => $tool['category'],
					'input_schema'        => $tool['input_schema'],
					'output_schema'       => $tool['output_schema'],
					'permission_callback' => $tool['permission_callback'],
					'execute_callback'    => $tool['execute_callback'],
					'meta'                => array(
						'public'       => true,
						'show_in_rest' => true,
						'annotations'  => $tool['annotations'],
						'mcp'          => array( 'public' => true ),
					),
				)
			);
		}
	}

	/**
	 * Allows null input on Core Abilities whose input schema has no required fields.
	 *
	 * @param true|WP_Error $validity Prior validation status.
	 * @param mixed         $input    Raw ability input.
	 * @param string        $name     Ability name.
	 * @return true|WP_Error
	 */
	public static function allow_null_optional_input( $validity, $input, $name ) {
		if ( true === $validity || null !== $input ) {
			return $validity;
		}
		$tools = self::get_tools();
		if ( isset( $tools[ (string) $name ] ) && empty( $tools[ (string) $name ]['input_schema']['required'] ) ) {
			return true;
		}
		return $validity;
	}

	/**
	 * Exposes the 5 wpmu/* domain tools through the wpbee_connect_external_tools filter.
	 *
	 * @param array $tools Existing external tools map keyed by tool name.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_wpbee_tools( $tools ) {
		if ( ! is_array( $tools ) ) {
			$tools = array();
		}
		foreach ( self::get_tools() as $name => $tool ) {
			if ( ! isset( $tools[ $name ] ) ) {
				$tools[ $name ] = $tool;
			}
		}
		return $tools;
	}

	/**
	 * Enforces multisite mode and Super Admin (`manage_network_options`) permission.
	 *
	 * @param mixed $input Optional tool arguments.
	 * @return true|WP_Error Strict boolean true on grant, 403 WP_Error on denial.
	 */
	public static function check_permission( $input = array() ) {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return new WP_Error(
				'wpmu_multisite_required',
				__( '此工具仅可在 WordPress 多站点网络中使用。', 'wp-domain-mapping' ),
				array( 'status' => 403 )
			);
		}

		if ( ! function_exists( 'current_user_can' ) || true !== (bool) current_user_can( 'manage_network_options' ) ) {
			return new WP_Error(
				'wpmu_super_admin_required',
				__( '需要网络超级管理员权限（manage_network_options）。', 'wp-domain-mapping' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Returns normalized definitions for the 5 wpmu/* domain governance tools.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_tools() {
		$readonly_ann = array(
			'readonly'         => true,
			'destructive'      => false,
			'idempotent'       => true,
			'requires_confirm' => false,
		);
		$bind_ann     = array(
			'readonly'         => false,
			'destructive'      => false,
			'idempotent'       => false,
			'requires_confirm' => true,
		);
		$destruct_ann = array(
			'readonly'         => false,
			'destructive'      => true,
			'idempotent'       => false,
			'requires_confirm' => true,
		);
		$output       = array(
			'type'                 => 'object',
			'additionalProperties' => true,
		);

		return array(
			'wpmu/list-domains'       => array(
				'label'               => __( '列出多站点域名映射台账', 'wp-domain-mapping' ),
				'description'         => '列出多站点全网或指定 blog_id 的原始域名、映射域名列表、主域名标记、public_host、admin_host 双主机策略及站点状态。只读，无副作用。',
				'category'            => self::CATEGORY,
				'annotations'         => $readonly_ann,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'blog_id'     => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => '指定单个子站 ID；不传则分页列出全网所有站点。',
						),
						'page'        => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'default'     => 1,
							'description' => '页码，默认 1。',
						),
						'per_page'    => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 200,
							'default'     => 50,
							'description' => '每页返回站点数，默认 50，最大 200。',
						),
						'only_mapped' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => '设为 true 时仅返回已绑定自定义映射域名的站点。',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => $output,
				'permission_callback' => array( __CLASS__, 'check_permission' ),
				'execute_callback'    => array( __CLASS__, 'execute_list_domains' ),
			),

			'wpmu/check-domain'       => array(
				'label'               => __( '预检多站点绑定域名', 'wp-domain-mapping' ),
				'description'         => '预检目标域名的 RFC 语法合法性（拦截 IP 与内网保留域）、网内映射与原始域冲突、sunrise.php 引导状态，以及可选的 DNS A/CNAME 与 HTTPS/TLS 可达性。只读，不修改任何数据库记录。',
				'category'            => self::CATEGORY,
				'annotations'         => $readonly_ann,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'domain'      => array(
							'type'        => 'string',
							'description' => '待检查的目标域名（如 shop.example.com）。',
						),
						'blog_id'     => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => '拟绑定的目标子站 ID，用于排除同站已有记录。',
						),
						'check_dns'   => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => '是否探测 DNS A/AAAA/CNAME 记录并比对网络目标配置。',
						),
						'check_https' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => '是否探测 HTTPS 证书与可达状态。',
						),
					),
					'required'             => array( 'domain' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $output,
				'permission_callback' => array( __CLASS__, 'check_permission' ),
				'execute_callback'    => array( __CLASS__, 'execute_check_domain' ),
			),

			'wpmu/bind-domain'        => array(
				'label'               => __( '绑定或切换子站映射域名', 'wp-domain-mapping' ),
				'description'         => '为指定子站 blog_id 绑定自定义域名或切换主映射域/别名域，可选同时设置该站点的后台管理域 admin_host。自动拦截冲突域名、内网保留域与 IP 字面量。默认 dry_run 为 true，需经两阶段 confirm_token 确认后保存。',
				'category'            => self::CATEGORY,
				'annotations'         => $bind_ann,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'blog_id'       => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => '目标子站 ID（不可为主站点）。',
						),
						'domain'        => array(
							'type'        => 'string',
							'description' => '要绑定的公网域名。',
						),
						'is_primary'    => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => '是否设为主映射域名（默认 true）。',
						),
						'admin_host'    => array(
							'type'        => 'string',
							'description' => '可选：为该子站设置专属后台登录/管理域名（传空字符串可清除站点级覆盖）。',
						),
						'dry_run'       => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => '默认 true 生成变更摘要与 confirm_token；设为 false 并带有效 confirm_token 才写入数据库。',
						),
						'confirm_token' => array(
							'type'        => 'string',
							'description' => '两阶段确认令牌（10 分钟内单次有效）。',
						),
					),
					'required'             => array( 'blog_id', 'domain' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $output,
				'permission_callback' => array( __CLASS__, 'check_permission' ),
				'execute_callback'    => array( __CLASS__, 'execute_bind_domain' ),
			),

			'wpmu/unbind-domain'      => array(
				'label'               => __( '解绑子站映射域名', 'wp-domain-mapping' ),
				'description'         => '解绑指定的已映射自定义域名并安全回退至站点原始域名（或可选提升剩余别名为新主域）。默认 dry_run 为 true，需经两阶段 confirm_token 确认后执行。',
				'category'            => self::CATEGORY,
				'annotations'         => $destruct_ann,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'domain'                 => array(
							'type'        => 'string',
							'description' => '待解绑的已映射域名。',
						),
						'blog_id'                => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => '可选：校验该域名所属子站 ID，不匹配时拒绝操作。',
						),
						'promote_fallback_alias' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => '解绑主域后若仍有别名域，是否自动将首个别名域提升为主域（默认 false 回退至原始域）。',
						),
						'dry_run'                => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => '默认 true 生成解绑回退预览与 confirm_token；设为 false 并带有效 confirm_token 才执行删除。',
						),
						'confirm_token'          => array(
							'type'        => 'string',
							'description' => '两阶段确认令牌（10 分钟内单次有效）。',
						),
					),
					'required'             => array( 'domain' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $output,
				'permission_callback' => array( __CLASS__, 'check_permission' ),
				'execute_callback'    => array( __CLASS__, 'execute_unbind_domain' ),
			),

			'wpmu/batch-rewrite-urls' => array(
				'label'               => __( '批量改写多站点域名后缀与协议', 'wp-domain-mapping' ),
				'description'         => '批量替换多站点子站域名后缀与 HTTP/HTTPS 协议。默认排除主站与受保护站点，默认 dry_run 为 true 输出逐站前后对照与冲突报告；确认执行前自动保存可回滚映射快照。',
				'category'            => self::CATEGORY,
				'annotations'         => $destruct_ann,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'old_suffix'             => array(
							'type'        => 'string',
							'description' => '待替换的旧域名后缀（如 old-brand.net）。',
						),
						'new_suffix'             => array(
							'type'        => 'string',
							'description' => '替换后的新域名后缀（如 new-brand.com）。',
						),
						'target_scheme'          => array(
							'type'        => 'string',
							'enum'        => array( 'preserve', 'https', 'http' ),
							'default'     => 'preserve',
							'description' => '目标 URL 协议：preserve 保持原样、https 或 http。',
						),
						'include_subdomains'     => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => '是否匹配并保留子域名前缀（默认 true）。',
						),
						'include_main_site'      => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => '是否将主站点纳入改写范围（默认 false）。',
						),
						'blog_ids'               => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => '可选：仅改写指定子站 ID 列表。',
						),
						'rewrite_mapped_domains' => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => '是否同步替换域名映射表中匹配旧后缀的域名记录（默认 true）。',
						),
						'rewrite_content'        => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => '是否同步替换各子站文章正文中的旧站点根 URL（默认 false）。',
						),
						'dry_run'                => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => '默认 true 输出逐站前后对照与 confirm_token；设为 false 并带有效 confirm_token 才保存快照并写入变更。',
						),
						'confirm_token'          => array(
							'type'        => 'string',
							'description' => '两阶段确认令牌（10 分钟内单次有效）。',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => $output,
				'permission_callback' => array( __CLASS__, 'check_permission' ),
				'execute_callback'    => array( __CLASS__, 'execute_batch_rewrite_urls' ),
			),
		);
	}
}
