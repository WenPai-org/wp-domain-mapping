<?php
/**
 * Subsite self-service domain mapping page (4.0 Wenpai Admin UI).
 *
 * @package WP_Domain_Mapping
 */

defined( 'ABSPATH' ) || exit;

$protocol    = isset( $protocol ) ? (string) $protocol : ( is_ssl() ? 'https://' : 'http://' );
$domains     = isset( $domains ) && is_array( $domains ) ? $domains : array();
$idn_pattern = '^[a-zA-Z0-9\u00A0-\uFFFF]([a-zA-Z0-9\u00A0-\uFFFF-]*[a-zA-Z0-9\u00A0-\uFFFF])?(\.[a-zA-Z0-9\u00A0-\uFFFF]([a-zA-Z0-9\u00A0-\uFFFF-]*[a-zA-Z0-9\u00A0-\uFFFF])?)+$';
$page_url    = admin_url( 'tools.php?page=domainmapping' );
$nonce_field = wp_nonce_field( 'domain_mapping', '_wpnonce', true, false );

$notice = null;
if ( isset( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	switch ( sanitize_key( (string) wp_unslash( $_GET['updated'] ) ) ) {
		case 'add':
			$notice = array( 'level' => 'ok', 'text' => __( '域名映射已添加。', 'wp-domain-mapping' ) );
			break;
		case 'exists':
			$notice = array( 'level' => 'warn', 'text' => __( '该域名已绑定至站点。', 'wp-domain-mapping' ) );
			break;
		case 'primary':
			$notice = array( 'level' => 'ok', 'text' => __( '主域名已更新。', 'wp-domain-mapping' ) );
			break;
		case 'del':
			$notice = array( 'level' => 'ok', 'text' => __( '已解除域名映射。', 'wp-domain-mapping' ) );
			break;
	}
}

$display = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
	? WP_Domain_Mapping_Admin_Shell_Console::get_instance()->resolve_display()
	: array( 'name' => __( '文派多站点域名绑定', 'wp-domain-mapping' ), 'hide_vendor_links' => false );
$hide_wl = ! empty( $display['hide_vendor_links'] );
$ver     = defined( 'WP_DOMAIN_MAPPING_VERSION' ) ? (string) WP_DOMAIN_MAPPING_VERSION : '3.0.0';

$shell_args = array(
	'slug'       => 'wp-domain-mapping',
	'name'       => $display['name'],
	'mark_html'  => class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' ) ? WP_Domain_Mapping_Admin_Shell_Console::resolve_brand_mark_html( $display ) : '',
	'home_url'   => $page_url,
	'whitelabel' => $hide_wl,
	'version'    => $hide_wl ? $ver : 'WP Domain Mapping ' . $ver,
);
if ( ! $hide_wl ) {
	$shell_args['doc_url']   = 'https://wpcy.com/document';
	$shell_args['doc_label'] = __( '使用文档', 'wp-domain-mapping' );
}

if ( class_exists( 'Wenpai_Admin_Shell', false ) ) {
	Wenpai_Admin_Shell::open( $shell_args );
} else {
	echo '<div class="wenpai-app"><main class="wenpai-main wenpai-wrap">';
}

if ( is_array( $notice ) && class_exists( 'Wenpai_Admin_UI', false ) ) {
	Wenpai_Admin_UI::notice( array( 'level' => $notice['level'], 'fade' => 'ok' === $notice['level'], 'text' => $notice['text'] ) );
}

echo '<div class="wenpai-stack wenpai-measure-wide">';

if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
	Wenpai_Admin_UI::card_open( array( 'title' => __( '新增域名映射', 'wp-domain-mapping' ), 'tile' => false ) );
	echo '<form method="post" action="' . esc_url( $page_url ) . '">';
	echo $nonce_field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo '<input type="hidden" name="action" value="add">';
	echo '<div class="dm-switch-list">';
	// wenpai-lint-disable-next-line copy-hard-bans -- Neutral RFC 2606 domain placeholder on white-label/subsite screen (avoids leaking wenpai.org).
	$dom_input = '<input name="domain" id="domain" type="text" class="dm-row-input" value="" placeholder="shop.example.com" pattern="' . esc_attr( $idn_pattern ) . '" required>';
	Wenpai_Admin_UI::row( array(
		'title'        => __( '独立域名', 'wp-domain-mapping' ),
		'title_id'     => 'dm-user-domain-label',
		'tip'          => __( '填写不含协议头的纯域名，支持多级子域与中文域名。', 'wp-domain-mapping' ),
		'icon_style'   => 'none',
		'control_html' => $dom_input,
		'class'        => 'dm-switch-row',
	) );
	$pri_switch = class_exists( 'Wenpai_Admin_Settings', false ) && method_exists( 'Wenpai_Admin_Settings', 'switch_html' )
		? Wenpai_Admin_Settings::switch_html( array( 'id' => 'primary', 'name' => 'primary', 'checked' => false, 'labelledby' => 'dm-user-primary-label' ) )
		: '<input name="primary" type="checkbox" id="primary" value="1">';
	Wenpai_Admin_UI::row( array(
		'title'        => __( '设为当前站点主域名', 'wp-domain-mapping' ),
		'title_id'     => 'dm-user-primary-label',
		'icon_style'   => 'none',
		'control_html' => $pri_switch,
		'class'        => 'dm-switch-row',
	) );
	echo '</div>';
	Wenpai_Admin_UI::card_foot( array(
		'start'   => true,
		'meta'    => __( '添加后请按下方指南完成域名 DNS 记录配置', 'wp-domain-mapping' ),
		'actions' => array(
			array( 'type' => 'submit', 'variant' => 'primary', 'label' => __( '添加映射', 'wp-domain-mapping' ) ),
		),
	) );
	echo '</form>';
	Wenpai_Admin_UI::card_close();

	$rows = array();
	foreach ( $domains as $domain ) {
		$host        = (string) ( $domain->domain ?? '' );
		$is_primary  = ! empty( $domain->active );
		$health      = function_exists( 'dm_get_health_result' ) ? dm_get_health_result( $host ) : null;
		$dns_ready   = is_array( $health ) && isset( $health['dns_status'] ) && 'success' === $health['dns_status'];
		$status_html = class_exists( 'WP_Domain_Mapping_Admin_Shell_Console' )
			? WP_Domain_Mapping_Admin_Shell_Console::format_user_domain_health_html( $health, $host )
			: '<span class="dm-status-muted">' . esc_html__( '未检测', 'wp-domain-mapping' ) . '</span>';
		$dom_link    = method_exists( 'Wenpai_Admin_UI', 'external_link_html' )
			? Wenpai_Admin_UI::external_link_html( $protocol . $host, $host )
			: '<a href="' . esc_url( $protocol . $host ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $host ) . '</a>';

		$acts  = '<div class="dm-row-actions">';
		$acts .= '<button type="button" class="btn btn-ghost dm-user-check-dns-btn" data-domain="' . esc_attr( $host ) . '">' . esc_html__( '检测解析', 'wp-domain-mapping' ) . '</button>';
		if ( ! $is_primary ) {
			$pri_url  = wp_nonce_url(
				add_query_arg( array( 'page' => 'domainmapping', 'action' => 'primary', 'domain' => $host ), admin_url( 'tools.php' ) ),
				'domain_mapping'
			);
			$del_url  = wp_nonce_url(
				add_query_arg( array( 'page' => 'domainmapping', 'action' => 'delete', 'domain' => $host ), admin_url( 'tools.php' ) ),
				'delete' . $host
			);
			$pri_msg  = $dns_ready
				? sprintf( __( '确认将 %s 设为当前站点主域名？切换后站点访问地址将变更为该域名。', 'wp-domain-mapping' ), $host )
				: sprintf( __( '请先确认 %s 的 DNS 解析已生效。若在解析完成前设为主域，可能导致站点与后台暂时无法访问，建议先点击「检测解析」核验后再切换。确认继续？', 'wp-domain-mapping' ), $host );
			$pri_cf   = Wenpai_Admin_UI::confirm_attrs(
				$pri_msg,
				array(
					'title'    => __( '确认设为主域名', 'wp-domain-mapping' ),
					'danger'   => ! $dns_ready,
					'ok_label' => __( '确认设为主域', 'wp-domain-mapping' ),
				)
			);
			$del_cf   = Wenpai_Admin_UI::confirm_attrs(
				sprintf( __( '确认解除域名映射 %s？', 'wp-domain-mapping' ), $host ),
				array( 'title' => __( '确认解除映射', 'wp-domain-mapping' ), 'danger' => true, 'ok_label' => __( '确认解除', 'wp-domain-mapping' ) )
			);
			$acts    .= '<a href="' . esc_url( $pri_url ) . '" class="btn btn-ghost"' . $pri_cf . '>' . esc_html__( '设为主域', 'wp-domain-mapping' ) . '</a>';
			$acts    .= '<a href="' . esc_url( $del_url ) . '" class="btn btn-ghost"' . $del_cf . '>' . esc_html__( '解除映射', 'wp-domain-mapping' ) . '</a>';
		} else {
			$acts .= '<span class="dm-status-muted">' . esc_html__( '当前主域', 'wp-domain-mapping' ) . '</span>';
		}
		$acts .= '</div>';

		$rows[] = array(
			'domain'  => array( 'html' => $dom_link ),
			'primary' => array( 'html' => Wenpai_Admin_UI::pill_html( array( 'text' => $is_primary ? __( '主域', 'wp-domain-mapping' ) : __( '别名', 'wp-domain-mapping' ), 'state' => $is_primary ? 'ok' : '' ) ) ),
			'status'  => array( 'html' => $status_html ),
			'actions' => array( 'html' => $acts ),
		);
	}

	Wenpai_Admin_UI::card_open( array( 'title' => __( '已绑定域名', 'wp-domain-mapping' ), 'tile' => false ) );
	Wenpai_Admin_UI::table( array(
		'columns' => array(
			'domain'  => __( '绑定域名', 'wp-domain-mapping' ),
			'primary' => __( '角色', 'wp-domain-mapping' ),
			'status'  => __( 'DNS / HTTPS 状态', 'wp-domain-mapping' ),
			'actions' => __( '操作', 'wp-domain-mapping' ),
		),
		'rows'    => $rows,
		'empty'   => array( 'title' => __( '尚未绑定独立域名', 'wp-domain-mapping' ), 'text' => __( '在上方填写域名并提交，再按下方解析指南配置 DNS 记录。', 'wp-domain-mapping' ) ),
	) );
	Wenpai_Admin_UI::card_close();

	$ipaddress = trim( (string) get_site_option( 'dm_ipaddress', '' ) );
	$cname     = trim( (string) get_site_option( 'dm_cname', '' ) );

	Wenpai_Admin_UI::card_open( array( 'title' => __( 'DNS 解析指南', 'wp-domain-mapping' ), 'tile' => false ) );
	if ( '' === $ipaddress && '' === $cname ) {
		Wenpai_Admin_UI::notice( array(
			'level' => 'warn',
			'wrap'  => false,
			'text'  => __( '网络管理员尚未配置服务器解析指向，请联系管理员获取记录值。', 'wp-domain-mapping' ),
		) );
	} else {
		$dns_rows = array();
		if ( '' !== $cname ) {
			$cname_copy = '<div class="dm-copy-cell"><code>' . esc_html( $cname ) . '</code><button type="button" class="btn btn-ghost dm-copy-btn" data-copy="' . esc_attr( $cname ) . '">' . esc_html__( '复制', 'wp-domain-mapping' ) . '</button></div>';
			$dns_rows[] = array( 'type' => 'CNAME', 'value' => array( 'html' => $cname_copy ) );
		}
		if ( '' !== $ipaddress ) {
			$ip_copy    = '<div class="dm-copy-cell"><code>' . esc_html( $ipaddress ) . '</code><button type="button" class="btn btn-ghost dm-copy-btn" data-copy="' . esc_attr( $ipaddress ) . '">' . esc_html__( '复制', 'wp-domain-mapping' ) . '</button></div>';
			$dns_rows[] = array( 'type' => __( 'A 记录', 'wp-domain-mapping' ), 'value' => array( 'html' => $ip_copy ) );
		}
		Wenpai_Admin_UI::table( array(
			'columns' => array( 'type' => __( '记录类型', 'wp-domain-mapping' ), 'value' => __( '指向目标', 'wp-domain-mapping' ) ),
			'rows'    => $dns_rows,
		) );
		echo '<p class="dm-hint">' . esc_html__( '请在域名解析商处添加上述记录，通常 10 分钟至 48 小时内生效。', 'wp-domain-mapping' ) . '</p>';
	}
	Wenpai_Admin_UI::card_close();
}

echo '</div>';

if ( class_exists( 'Wenpai_Admin_Shell', false ) ) {
	Wenpai_Admin_Shell::close( $shell_args );
} else {
	echo '</main></div>';
}
