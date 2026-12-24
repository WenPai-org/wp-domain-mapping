<?php
/**
 * @deprecated 3.0.1 ARCH-STD-2026-28: Replaced by WenPai\PluginCore\Updater\UpdaterClient (lib/wenpai-admin-ui/core/Updater/UpdaterClient.php).
 * Kept only as backward-compat fallback; remove in next major release.
 */
/**
 * WenPai Bridge plugin updater for WP Domain Mapping.
 *
 * Handles Update URI: https://updates.wenpai.net update checks and plugin details
 * modal, automatically yielding when wp-china-yes centralized updates are active.
 *
 * @package WP_Domain_Mapping
 * @since   3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Domain_Mapping_Updater' ) ) {

	/**
	 * Self-hosted update client backed by updates.wenpai.net.
	 */
	class WP_Domain_Mapping_Updater {

		/** Updater client version. */
		const VERSION = '1.2.1';

		/** WenPai Bridge update endpoint base URL. */
		const API_URL = 'https://updates.wenpai.net/api/v1';

		/**
		 * Plugin basename (e.g. wp-domain-mapping/wp-domain-mapping.php).
		 *
		 * @var string
		 */
		private $plugin_file;

		/**
		 * Plugin directory slug.
		 *
		 * @var string
		 */
		private $slug;

		/**
		 * Current installed plugin version.
		 *
		 * @var string
		 */
		private $version;

		/**
		 * Constructor.
		 *
		 * @param string $plugin_file Plugin basename.
		 * @param string $version     Current plugin version.
		 */
		public function __construct( $plugin_file, $version ) {
			$this->plugin_file = (string) $plugin_file;
			$dir               = dirname( $this->plugin_file );
			$this->slug        = ( '.' === $dir || '' === $dir ) ? 'wp-domain-mapping' : $dir;
			$this->version     = (string) $version;

			$is_overridden = apply_filters( 'wenpai_updater_override', false, $this->slug );
			if ( ! $is_overridden ) {
				$this->register_hooks();
			}
		}

		/**
		 * Registers WordPress update and plugin modal filters.
		 *
		 * @return void
		 */
		private function register_hooks() {
			add_filter( 'update_plugins_updates.wenpai.net', array( $this, 'check_update' ), 10, 4 );
			add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		}

		/**
		 * Checks WenPai Bridge for a newer release when WordPress evaluates Update URI.
		 *
		 * @param object|array|false $update      Existing update payload.
		 * @param array              $plugin_data Parsed plugin header fields.
		 * @param string             $plugin_file Plugin basename being checked.
		 * @param string[]           $locales     Installed locale codes.
		 * @return object|array|false
		 */
		public function check_update( $update, $plugin_data, $plugin_file, $locales ) {
			if ( (string) $plugin_file !== $this->plugin_file ) {
				return $update;
			}

			$response = $this->api_request(
				'update-check',
				array(
					'plugins' => array(
						$this->plugin_file => array(
							'Version' => $this->version,
						),
					),
				)
			);

			if ( is_wp_error( $response ) || empty( $response['plugins'][ $this->plugin_file ] ) ) {
				return $update;
			}

			$data = $response['plugins'][ $this->plugin_file ];

			return (object) array(
				'id'           => isset( $data['id'] ) ? (string) $data['id'] : '',
				'slug'         => isset( $data['slug'] ) ? (string) $data['slug'] : $this->slug,
				'plugin'       => $this->plugin_file,
				'version'      => isset( $data['version'] ) ? (string) $data['version'] : '',
				'new_version'  => isset( $data['version'] ) ? (string) $data['version'] : '',
				'url'          => isset( $data['url'] ) ? (string) $data['url'] : '',
				'package'      => isset( $data['package'] ) ? (string) $data['package'] : '',
				'icons'        => isset( $data['icons'] ) && is_array( $data['icons'] ) ? $data['icons'] : array(),
				'banners'      => isset( $data['banners'] ) && is_array( $data['banners'] ) ? $data['banners'] : array(),
				'requires'     => isset( $data['requires'] ) ? (string) $data['requires'] : '',
				'tested'       => isset( $data['tested'] ) ? (string) $data['tested'] : '',
				'requires_php' => isset( $data['requires_php'] ) ? (string) $data['requires_php'] : '',
			);
		}

		/**
		 * Supplies plugin details modal metadata from WenPai Bridge or local headers.
		 *
		 * @param false|object|array $result Current modal result.
		 * @param string             $action Plugins API action.
		 * @param object             $args   Request arguments.
		 * @return false|object|array
		 */
		public function plugin_info( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || ! is_object( $args ) ) {
				return $result;
			}
			if ( ! isset( $args->slug ) || (string) $args->slug !== $this->slug ) {
				return $result;
			}

			$response = $this->api_request( 'plugins/' . rawurlencode( $this->slug ) . '/info' );
			if ( ! is_wp_error( $response ) && ! isset( $response['error'] ) && ! empty( $response['name'] ) ) {
				$info                = new stdClass();
				$info->name          = (string) $response['name'];
				$info->slug          = isset( $response['slug'] ) ? (string) $response['slug'] : $this->slug;
				$info->version       = isset( $response['version'] ) ? (string) $response['version'] : $this->version;
				$info->author        = isset( $response['author'] ) ? (string) $response['author'] : 'WPMultisite.com';
				$info->homepage      = isset( $response['homepage'] ) ? (string) $response['homepage'] : 'https://wpmultisite.com/plugins/wp-domain-mapping/';
				$info->download_link = isset( $response['download_link'] ) ? (string) $response['download_link'] : '';
				$info->requires      = isset( $response['requires'] ) ? (string) $response['requires'] : '6.7';
				$info->tested        = isset( $response['tested'] ) ? (string) $response['tested'] : '7.2';
				$info->requires_php  = isset( $response['requires_php'] ) ? (string) $response['requires_php'] : '7.4';
				$info->last_updated  = isset( $response['last_updated'] ) ? (string) $response['last_updated'] : '';
				$info->icons         = isset( $response['icons'] ) && is_array( $response['icons'] ) ? $response['icons'] : array();
				$info->banners       = isset( $response['banners'] ) && is_array( $response['banners'] ) ? $response['banners'] : array();
				$info->sections      = isset( $response['sections'] ) && is_array( $response['sections'] )
					? array_map( 'wp_kses_post', $response['sections'] )
					: array();
				$info->external      = true;

				return $info;
			}

			return $result;
		}

		/**
		 * Sends a JSON HTTP request to WenPai Bridge.
		 *
		 * @param string     $endpoint Relative API path.
		 * @param array|null $body     Optional JSON POST payload.
		 * @return array|WP_Error
		 */
		private function api_request( $endpoint, $body = null ) {
			$url  = self::API_URL . '/' . ltrim( (string) $endpoint, '/' );
			$args = array(
				'timeout' => 10,
				'headers' => array(
					'Accept' => 'application/json',
				),
			);

			if ( null !== $body ) {
				$args['headers']['Content-Type'] = 'application/json';
				$args['body']                    = wp_json_encode( $body );
				$response                        = wp_remote_post( $url, $args );
			} else {
				$response = wp_remote_get( $url, $args );
			}

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 !== $code ) {
				return new WP_Error( 'wenpai_updater_http_error', sprintf( 'HTTP %d', $code ) );
			}

			$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $decoded ) ) {
				return new WP_Error( 'wenpai_updater_invalid_json', 'Invalid JSON response from update server.' );
			}

			return $decoded;
		}
	}
}
