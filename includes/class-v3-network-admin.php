<?php
/**
 * Network Admin UI for v3.0 Public/Admin Dual-Host policy and Batch URL Rewriter.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the Network Admin submenu for Dual-Host settings and Batch URL Rewriter.
 */
class WP_Domain_Mapping_V3_Network_Admin {

	/** Network Admin submenu slug. */
	const PAGE_SLUG = 'domain-mapping-v3-tools';

	/**
	 * Singleton instance.
	 *
	 * @var WP_Domain_Mapping_V3_Network_Admin|null
	 */
	private static $instance = null;

	/**
	 * Latest preview or action feedback for current request.
	 *
	 * @var array<string, mixed>|null
	 */
	private $last_result = null;

	/**
	 * Returns singleton instance.
	 *
	 * @return WP_Domain_Mapping_V3_Network_Admin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'network_admin_menu', array( $this, 'register_menu' ), 25 );
	}

	/**
	 * Registers submenu under Network Admin -> Settings.
	 *
	 * @return void
	 */
	public function register_menu() {
		$parent = function_exists( 'apply_filters' ) ? (string) apply_filters( 'wpmultisite_hub_parent_slug', 'settings.php' ) : 'settings.php';
		add_submenu_page(
			'' !== $parent ? $parent : 'settings.php',
			__( '双域与批量替换', 'wp-domain-mapping' ),
			__( '双域与批量替换', 'wp-domain-mapping' ),
			'manage_network_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Handles POST actions and renders the Network Admin page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( '需要网络超级管理员权限。', 'wp-domain-mapping' ) );
		}

		if ( isset( $_POST['wpdm_v3_action'] ) ) {
			$this->handle_post_action();
		}

		$policy    = WP_Domain_Mapping_Dual_Host::get_network_policy();
		$site_map  = get_site_option( WP_Domain_Mapping_Dual_Host::SITE_ADMIN_HOSTS_OPTION, array() );
		$site_map  = is_array( $site_map ) ? $site_map : array();
		$snapshots = WP_Domain_Mapping_URL_Rewriter::get_snapshots();

		settings_errors( 'wpdm_v3_notices' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WP Domain Mapping v3.0: Dual-Host & Batch URL Rewriter', 'wp-domain-mapping' ); ?></h1>

			<div class="card" style="max-width: 960px; margin-top: 16px; padding: 16px 24px;">
				<h2><?php esc_html_e( 'Public / Admin Dual-Host Policy', 'wp-domain-mapping' ); ?></h2>
				<form method="post">
					<?php wp_nonce_field( 'wpdm_v3_dual_host' ); ?>
					<input type="hidden" name="wpdm_v3_action" value="save_dual_host" />
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Enable Network Dual-Host', 'wp-domain-mapping' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="enabled" value="1" <?php checked( $policy['enabled'] ); ?> />
									<?php esc_html_e( 'Route dashboard/login requests to admin_host and public traffic to mapped public_host', 'wp-domain-mapping' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="network_admin_host"><?php esc_html_e( 'Network Admin Host Template', 'wp-domain-mapping' ); ?></label></th>
							<td>
								<input type="text" id="network_admin_host" name="network_admin_host" class="regular-text" value="<?php echo esc_attr( $policy['network_admin_host'] ); ?>" placeholder="original or site-{blog_id}.verified.example.com" />
								<p class="description"><?php esc_html_e( 'Use "original", a fixed verified domain, or placeholders {blog_id} / {subdomain}.', 'wp-domain-mapping' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Login & HTTPS Guard', 'wp-domain-mapping' ); ?></th>
							<td>
								<label><input type="checkbox" name="block_public_login" value="1" <?php checked( $policy['block_public_login'] ); ?> /> <?php esc_html_e( 'Redirect wp-login.php and wp-admin on public_host to admin_host', 'wp-domain-mapping' ); ?></label><br />
								<label><input type="checkbox" name="force_admin_https" value="1" <?php checked( $policy['force_admin_https'] ); ?> /> <?php esc_html_e( 'Enforce HTTPS on admin_host', 'wp-domain-mapping' ); ?></label><br />
								<label><input type="checkbox" name="redirect_public_from_admin_host" value="1" <?php checked( $policy['redirect_public_from_admin_host'] ); ?> /> <?php esc_html_e( 'Redirect frontend visits on admin_host to public_host', 'wp-domain-mapping' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Per-Site Admin Host Override', 'wp-domain-mapping' ); ?></th>
							<td>
								<input type="number" name="site_blog_id" min="1" style="width: 90px;" placeholder="Blog ID" />
								<input type="text" name="site_admin_host" class="regular-text" placeholder="admin.verified-domain.com (blank to clear)" />
								<?php if ( ! empty( $site_map ) ) : ?>
									<p class="description">
										<?php
										$pairs = array();
										foreach ( $site_map as $bid => $ah ) {
											$pairs[] = '#' . (int) $bid . ' => ' . $ah;
										}
										echo esc_html( implode( '; ', $pairs ) );
										?>
									</p>
								<?php endif; ?>
							</td>
						</tr>
					</table>
					<?php submit_button( __( 'Save Dual-Host Policy', 'wp-domain-mapping' ) ); ?>
				</form>
			</div>

			<div class="card" style="max-width: 960px; margin-top: 16px; padding: 16px 24px;">
				<h2><?php esc_html_e( 'Batch Domain Suffix & Protocol Rewriter', 'wp-domain-mapping' ); ?></h2>
				<form method="post">
					<?php wp_nonce_field( 'wpdm_v3_batch_rewrite' ); ?>
					<input type="hidden" name="wpdm_v3_action" value="batch_rewrite" />
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="old_suffix"><?php esc_html_e( 'Old Domain Suffix', 'wp-domain-mapping' ); ?></label></th>
							<td><input type="text" id="old_suffix" name="old_suffix" class="regular-text" value="<?php echo esc_attr( isset( $_POST['old_suffix'] ) ? sanitize_text_field( wp_unslash( $_POST['old_suffix'] ) ) : '' ); ?>" placeholder="old-network.net" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="new_suffix"><?php esc_html_e( 'New Domain Suffix', 'wp-domain-mapping' ); ?></label></th>
							<td><input type="text" id="new_suffix" name="new_suffix" class="regular-text" value="<?php echo esc_attr( isset( $_POST['new_suffix'] ) ? sanitize_text_field( wp_unslash( $_POST['new_suffix'] ) ) : '' ); ?>" placeholder="new-network.com" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="target_scheme"><?php esc_html_e( 'Target Protocol', 'wp-domain-mapping' ); ?></label></th>
							<td>
								<select id="target_scheme" name="target_scheme">
									<option value="preserve"><?php esc_html_e( 'Preserve current protocol', 'wp-domain-mapping' ); ?></option>
									<option value="https"><?php esc_html_e( 'Upgrade to HTTPS', 'wp-domain-mapping' ); ?></option>
									<option value="http"><?php esc_html_e( 'Set to HTTP', 'wp-domain-mapping' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Options', 'wp-domain-mapping' ); ?></th>
							<td>
								<label><input type="checkbox" name="include_subdomains" value="1" checked /> <?php esc_html_e( 'Include subdomains', 'wp-domain-mapping' ); ?></label><br />
								<label><input type="checkbox" name="rewrite_mapped_domains" value="1" checked /> <?php esc_html_e( 'Also rewrite matching mapped domains', 'wp-domain-mapping' ); ?></label><br />
								<label><input type="checkbox" name="execute_confirmed" value="1" /> <?php esc_html_e( 'Confirm execution (uncheck to run dry-run preview first)', 'wp-domain-mapping' ); ?></label>
							</td>
						</tr>
					</table>
					<?php submit_button( __( 'Preview / Execute Batch Rewrite', 'wp-domain-mapping' ) ); ?>
				</form>

				<?php if ( is_array( $this->last_result ) && ! empty( $this->last_result['diffs'] ) ) : ?>
					<h3><?php echo ! empty( $this->last_result['dry_run'] ) ? esc_html__( 'Dry-Run Diff Preview', 'wp-domain-mapping' ) : esc_html__( 'Executed Changes', 'wp-domain-mapping' ); ?></h3>
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Blog ID', 'wp-domain-mapping' ); ?></th>
								<th><?php esc_html_e( 'Old URL', 'wp-domain-mapping' ); ?></th>
								<th><?php esc_html_e( 'New URL', 'wp-domain-mapping' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $this->last_result['diffs'] as $d ) : ?>
								<tr>
									<td><?php echo (int) $d['blog_id']; ?></td>
									<td><code><?php echo esc_html( $d['old_siteurl'] ); ?></code></td>
									<td><code><?php echo esc_html( $d['new_siteurl'] ); ?></code></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>

				<?php if ( ! empty( $snapshots ) ) : ?>
					<h3 style="margin-top: 20px;"><?php esc_html_e( 'Saved Rollback Snapshots', 'wp-domain-mapping' ); ?></h3>
					<form method="post">
						<?php wp_nonce_field( 'wpdm_v3_restore_snapshot' ); ?>
						<input type="hidden" name="wpdm_v3_action" value="restore_snapshot" />
						<select name="snapshot_id">
							<?php foreach ( $snapshots as $snap ) : ?>
								<option value="<?php echo esc_attr( $snap['snapshot_id'] ); ?>">
									<?php echo esc_html( $snap['snapshot_id'] . ' (' . count( $snap['items'] ) . ' sites, ' . $snap['created_at'] . ')' ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php submit_button( __( 'Restore Selected Snapshot', 'wp-domain-mapping' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Processes authenticated Network Admin form submissions.
	 *
	 * @return void
	 */
	private function handle_post_action() {
		$action = sanitize_key( wp_unslash( $_POST['wpdm_v3_action'] ) );

		if ( 'save_dual_host' === $action ) {
			check_admin_referer( 'wpdm_v3_dual_host' );
			$res = WP_Domain_Mapping_Dual_Host::update_network_policy(
				array(
					'enabled'                         => ! empty( $_POST['enabled'] ),
					'network_admin_host'              => isset( $_POST['network_admin_host'] ) ? sanitize_text_field( wp_unslash( $_POST['network_admin_host'] ) ) : '',
					'block_public_login'              => ! empty( $_POST['block_public_login'] ),
					'force_admin_https'               => ! empty( $_POST['force_admin_https'] ),
					'redirect_public_from_admin_host' => ! empty( $_POST['redirect_public_from_admin_host'] ),
				)
			);
			if ( is_wp_error( $res ) ) {
				add_settings_error( 'wpdm_v3_notices', 'dual_host_err', $res->get_error_message(), 'error' );
				return;
			}
			if ( ! empty( $_POST['site_blog_id'] ) ) {
				$sres = WP_Domain_Mapping_Dual_Host::set_site_admin_host(
					absint( $_POST['site_blog_id'] ),
					isset( $_POST['site_admin_host'] ) ? sanitize_text_field( wp_unslash( $_POST['site_admin_host'] ) ) : ''
				);
				if ( is_wp_error( $sres ) ) {
					add_settings_error( 'wpdm_v3_notices', 'site_host_err', $sres->get_error_message(), 'error' );
					return;
				}
			}
			add_settings_error( 'wpdm_v3_notices', 'dual_host_ok', __( '双主机策略已保存。', 'wp-domain-mapping' ), 'updated' );
		} elseif ( 'batch_rewrite' === $action ) {
			check_admin_referer( 'wpdm_v3_batch_rewrite' );
			$dry = empty( $_POST['execute_confirmed'] );
			$res = WP_Domain_Mapping_URL_Rewriter::rewrite(
				array(
					'old_suffix'             => isset( $_POST['old_suffix'] ) ? sanitize_text_field( wp_unslash( $_POST['old_suffix'] ) ) : '',
					'new_suffix'             => isset( $_POST['new_suffix'] ) ? sanitize_text_field( wp_unslash( $_POST['new_suffix'] ) ) : '',
					'target_scheme'          => isset( $_POST['target_scheme'] ) ? sanitize_key( wp_unslash( $_POST['target_scheme'] ) ) : 'preserve',
					'include_subdomains'     => ! empty( $_POST['include_subdomains'] ),
					'rewrite_mapped_domains' => ! empty( $_POST['rewrite_mapped_domains'] ),
					'dry_run'                => $dry,
				)
			);
			if ( is_wp_error( $res ) ) {
				add_settings_error( 'wpdm_v3_notices', 'rewrite_err', $res->get_error_message(), 'error' );
				return;
			}
			$this->last_result = $res;
			$msg               = $dry
				? sprintf( __( '预演完成：匹配 %1$d 个站点，冲突 %2$d 个。', 'wp-domain-mapping' ), (int) $res['matched_count'], (int) $res['conflict_count'] )
				: sprintf( __( '批量更新完成：已更新 %1$d 个站点，快照编号 %2$s。', 'wp-domain-mapping' ), (int) $res['updated_count'], (string) $res['snapshot_id'] );
			add_settings_error( 'wpdm_v3_notices', 'rewrite_ok', $msg, 'updated' );
		} elseif ( 'restore_snapshot' === $action ) {
			check_admin_referer( 'wpdm_v3_restore_snapshot' );
			$snap_id = isset( $_POST['snapshot_id'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot_id'] ) ) : '';
			$res     = WP_Domain_Mapping_URL_Rewriter::restore_snapshot( $snap_id );
			if ( is_wp_error( $res ) ) {
				add_settings_error( 'wpdm_v3_notices', 'restore_err', $res->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'wpdm_v3_notices', 'restore_ok', sprintf( __( '已从快照 %1$s 还原 %2$d 个站点。', 'wp-domain-mapping' ), $snap_id, (int) $res['restored_count'] ), 'updated' );
		}
	}
}
