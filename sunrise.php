<?php
/**
 * Sunrise.php for WP Domain Mapping
 *
 * This file must be copied to wp-content/sunrise.php
 * Also, you must add "define('SUNRISE', 'on');" to wp-config.php
 * Make sure the SUNRISE definition appears before the last require_once in wp-config.php
 */

// Mark as loaded.
if ( ! defined( 'SUNRISE_LOADED' ) ) {
	define( 'SUNRISE_LOADED', true );
}

// Check if we are in WP multisite mode.
if ( ! defined( 'MULTISITE' ) || ! MULTISITE ) {
	return;
}

// Enable domain mapping.
if ( ! defined( 'DOMAIN_MAPPING' ) ) {
	define( 'DOMAIN_MAPPING', 1 );
}

global $wpdb, $current_blog, $current_site;

// Ensure database object and HTTP_HOST are available.
if ( ! is_object( $wpdb ) || ! isset( $_SERVER['HTTP_HOST'] ) ) {
	return;
}

// Normalize HTTP_HOST: trim, strip port, lowercase, strip trailing dot.
$raw_host = trim( (string) $_SERVER['HTTP_HOST'] );
if ( '' === $raw_host ) {
	return;
}
if ( false !== strpos( $raw_host, ':' ) && '[' !== substr( $raw_host, 0, 1 ) ) {
	$raw_host = substr( $raw_host, 0, strpos( $raw_host, ':' ) );
}
$domain = strtolower( rtrim( $raw_host, '.' ) );
if ( '' === $domain || preg_match( '/[^a-z0-9.-]/', $domain ) ) {
	return;
}

$domain_mapping_table = $wpdb->base_prefix . 'domain_mapping';
$cache_key            = 'dm_host_' . $domain;
$cache_group          = 'domain_mapping';
$has_object_cache     = function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_set' );
$cache_hit            = false;
$blog_id              = 0;

if ( $has_object_cache ) {
	$cached = wp_cache_get( $cache_key, $cache_group );
	if ( false !== $cached ) {
		$cache_hit = true;
		$blog_id   = ( 'none' === $cached ) ? 0 : (int) $cached;
	}
}

if ( ! $cache_hit ) {
	$prev_suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;

	$found_blog_id = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT blog_id FROM {$domain_mapping_table} WHERE domain = %s LIMIT 1",
			$domain
		)
	);
	$blog_id = ! empty( $found_blog_id ) ? (int) $found_blog_id : 0;

	// Fallback to v3 dual-host per-site admin_host mapping (dm_site_admin_hosts).
	if ( $blog_id <= 0 ) {
		$admin_hosts = array();
		if ( function_exists( 'get_site_option' ) ) {
			$opt = get_site_option( 'dm_site_admin_hosts', array() );
			if ( is_array( $opt ) ) {
				$admin_hosts = $opt;
			}
		}
		if ( empty( $admin_hosts ) && ! empty( $wpdb->sitemeta ) ) {
			$raw_meta = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s ORDER BY site_id ASC LIMIT 1",
					'dm_site_admin_hosts'
				)
			);
			if ( is_string( $raw_meta ) && '' !== $raw_meta ) {
				$unserialized = function_exists( 'maybe_unserialize' )
					? maybe_unserialize( $raw_meta )
					: @unserialize( $raw_meta, array( 'allowed_classes' => false ) );
				if ( is_array( $unserialized ) ) {
					$admin_hosts = $unserialized;
				}
			}
		}

		foreach ( $admin_hosts as $mapped_bid => $mapped_admin_host ) {
			$normalized_admin = strtolower( rtrim( trim( (string) $mapped_admin_host ), '.' ) );
			if ( '' !== $normalized_admin && $normalized_admin === $domain ) {
				$blog_id = (int) $mapped_bid;
				break;
			}
		}
	}

	if ( method_exists( $wpdb, 'suppress_errors' ) ) {
		$wpdb->suppress_errors( $prev_suppress );
	}

	if ( $has_object_cache ) {
		wp_cache_set( $cache_key, $blog_id > 0 ? $blog_id : 'none', $cache_group, $blog_id > 0 ? 300 : 60 );
	}
}

// If we found a mapped domain or v3 admin_host, override current_blog.
if ( $blog_id > 0 ) {
	$prev_blog_suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	$mapped_blog        = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT * FROM {$wpdb->blogs} WHERE blog_id = %d LIMIT 1",
			$blog_id
		)
	);
	if ( method_exists( $wpdb, 'suppress_errors' ) ) {
		$wpdb->suppress_errors( $prev_blog_suppress );
	}

	if ( $mapped_blog ) {
		// Clone so mutating $current_blog->path never overwrites $mapped_blog->path.
		$current_blog = clone $mapped_blog;

		// Set cookie domain (honors SSO shared_cookie_domain on strict dot-boundary match when enabled).
		if ( ! defined( 'COOKIE_DOMAIN' ) ) {
			$effective_cookie_domain = $domain;
			$sso_opt                 = array();
			if ( function_exists( 'get_site_option' ) ) {
				$raw_sso = get_site_option( 'dm_sso_settings', array() );
				if ( is_array( $raw_sso ) ) {
					$sso_opt = $raw_sso;
				}
			} elseif ( ! empty( $wpdb->sitemeta ) ) {
				$sso_cache = $has_object_cache ? wp_cache_get( 'dm_sso_cookie_cfg', $cache_group ) : false;
				if ( is_array( $sso_cache ) ) {
					$sso_opt = $sso_cache;
				} else {
					$prev_sso_sup = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
					$raw_sso_meta = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s ORDER BY site_id ASC LIMIT 1", 'dm_sso_settings' ) );
					if ( method_exists( $wpdb, 'suppress_errors' ) ) {
						$wpdb->suppress_errors( $prev_sso_sup );
					}
					if ( is_string( $raw_sso_meta ) && '' !== $raw_sso_meta ) {
						$unser_sso = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $raw_sso_meta ) : @unserialize( $raw_sso_meta, array( 'allowed_classes' => false ) );
						if ( is_array( $unser_sso ) ) {
							$sso_opt = $unser_sso;
						}
					}
					if ( $has_object_cache ) {
						wp_cache_set( 'dm_sso_cookie_cfg', $sso_opt, $cache_group, 300 );
					}
				}
			}
			if ( ! empty( $sso_opt['enabled'] ) && ! empty( $sso_opt['shared_cookie_domain'] ) ) {
				$shared_root = strtolower( trim( ltrim( (string) $sso_opt['shared_cookie_domain'], '.' ) ) );
				if ( '' !== $shared_root && preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', $shared_root ) ) {
					if ( $domain === $shared_root || ( strlen( $domain ) > strlen( $shared_root ) + 1 && '.' . $shared_root === substr( $domain, -( strlen( $shared_root ) + 1 ) ) ) ) {
						$effective_cookie_domain = '.' . $shared_root;
					}
				}
			}
			define( 'COOKIE_DOMAIN', $effective_cookie_domain );
		}

		// Define the mapped domain constant.
		if ( ! defined( 'MAPPED_DOMAIN' ) ) {
			define( 'MAPPED_DOMAIN', true );
		}

		// Allow other plugins to know this is a mapped domain.
		$GLOBALS['dm_domain'] = array(
			'original' => $mapped_blog->domain,
			'mapped'   => $domain,
			'blog_id'  => $blog_id,
		);

		// Fix request URI for path sites.
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		if ( $current_blog->path != '/' && ( $current_blog->path != '/wp/' || false === strpos( $request_uri, '/wp/' ) ) ) {
			$current_blog->path = '/';
		}

		// Store original values for reference.
		if ( ! defined( 'DM_ORIGINAL_DOMAIN' ) ) {
			define( 'DM_ORIGINAL_DOMAIN', $mapped_blog->domain );
		}
		if ( ! defined( 'DM_ORIGINAL_PATH' ) ) {
			define( 'DM_ORIGINAL_PATH', $mapped_blog->path );
		}
	}
}

// Function to check if current request is for admin area.
if ( ! function_exists( 'dm_is_admin_request' ) ) {
	function dm_is_admin_request() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		$request_uri = (string) $_SERVER['REQUEST_URI'];
		return (
			false !== strpos( $request_uri, '/wp-admin/' ) ||
			false !== strpos( $request_uri, '/wp-login.php' ) ||
			( defined( 'WP_ADMIN' ) && WP_ADMIN )
		);
	}
}
