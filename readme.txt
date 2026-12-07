=== WP Domain Mapping ===
Contributors: WPMultisite, WenPai
Tags: domain mapping, multisite, WordPress network, custom domains, url rewriter
Requires at least: 6.7
Tested up to: 7.2
Stable tag: 3.0.0
Requires PHP: 7.4
License: GPL v2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Map any site on a WordPress multisite network to custom domains with Public/Admin dual-host routing, batch URL rewriting, DNS/HTTPS precheck, and WPMultisite AI Abilities.

== Description ==

**WP Domain Mapping** v3.0 is the official domain routing and URL governance component from [WPMultisite.com](https://wpmultisite.com/) for WordPress Multisite networks. It preserves full `sunrise.php` and `domain_mapping` table backward compatibility for existing networks while adding Public/Admin dual-host routing, restorable batch URL suffix/protocol rewriting, DNS/HTTPS prechecks, and WordPress 6.9+ Core Abilities API / WPBee v0.4 integration.

Key features include:
- Map unlimited custom primary and alias domains to any sub-site with `sunrise.php` compatibility.
- Configure Public/Admin dual-host routing (`public_host` for visitors, dedicated or ICP-verified `admin_host` for dashboard and login).
- Preview and batch-rewrite multisite domain suffixes and HTTP/HTTPS protocols with mandatory `dry_run` diffs and restorable pre-write snapshots.
- Precheck domain RFC syntax, internal/IP restrictions, network domain conflicts, `sunrise.php` status, and DNS/HTTPS reachability.
- Expose 5 Super Admin `wpmu/*` governance abilities (`wpmu/list-domains`, `wpmu/check-domain`, `wpmu/bind-domain`, `wpmu/unbind-domain`, `wpmu/batch-rewrite-urls`) across WordPress Core Abilities API and WPBee Connect v0.4 with two-phase confirmation tokens.

== Installation ==

1. **Upload the Plugin**:
   - Download the plugin ZIP file from [https://wpmultisite.com/plugins/wp-domain-mapping/](https://wpmultisite.com/plugins/wp-domain-mapping/).
   - In your WordPress admin, go to **Network Admin > Plugins > Add New**.
   - Click **Upload Plugin**, choose the ZIP file, and click **Install Now**.

2. **Activate the Plugin**:
   - After installation, go to **Network Admin > Plugins**.
   - Find "WP Domain Mapping" and click **Network Activate**.

3. **Configure Sunrise**:
   - Copy the `sunrise.php` file from the plugin folder to `wp-content/sunrise.php`.
   - Edit your `wp-config.php` file and add `define('SUNRISE', 'on');` above the line `/* That's all, stop editing! Happy publishing. */`.

4. **Set Up Domain Mapping & Dual-Host Policy**:
   - Go to **Network Admin > Settings > Domain Mapping** to configure your server IP or CNAME.
   - Go to **Network Admin > Settings > Dual-Host & URL Batch** to configure `admin_host` policies or run dry-run batch URL rewrites.

5. **Map Domains**:
   - Go to **Network Admin > Sites > Domains** to add domains, assign them to site IDs, and set primary domains.

== Frequently Asked Questions ==

= Does upgrading to v3.0 preserve existing mapped domains and sunrise.php? =
Yes. v3.0 retains the existing `sunrise.php` bootstrap contract and `domain_mapping` database schema so existing networks upgrade without losing any mapped domains.

= How does Public/Admin dual-host routing work? =
When an `admin_host` is configured at the network or sub-site level, dashboard (`/wp-admin/`) and login (`/wp-login.php`) requests on unverified public domains automatically redirect to `admin_host` over HTTPS, while public visitor traffic serves from `public_host`.

= Does this plugin require mcp-adapter? =
No. All 5 `wpmu/*` abilities register directly with the WordPress 6.9+ Core Abilities API (`wp_register_ability`) and the `wpbee_connect_external_tools` bridge filter.

== Changelog ==

= 3.0.0 =
* Unified brand metadata under WPMultisite.com and switched updates to WenPai Bridge (`https://updates.wenpai.net`).
* Added Public/Admin dual-host routing (`WP_Domain_Mapping_Dual_Host`) for ICP-verified and cross-border multisite deployments.
* Absorbed multisite batch domain suffix and protocol URL rewriter (`WP_Domain_Mapping_URL_Rewriter`) with mandatory `dry_run` diffs and restorable snapshots.
* Added stub-injectable domain precheck service (`WP_Domain_Mapping_Checker`) covering RFC syntax, IP/internal host blocking, network conflict checks, `sunrise.php` status, and DNS/HTTPS probes.
* Registered 5 Super Admin `wpmu/*` abilities (`wpmu/list-domains`, `wpmu/check-domain`, `wpmu/bind-domain`, `wpmu/unbind-domain`, `wpmu/batch-rewrite-urls`) for WordPress 6.9+ Core Abilities API and WPBee Connect v0.4.

= 1.3.3 =
* Fixed sub-site database table creation in `maybe_create_db()` function.
* Updated Punycode link to Verisign IDN Conversion Tool.

= 1.3.2 =
* Added domain logging feature to track changes.
* Improved AJAX handling for domain actions.

= 1.0.0 =
* Initial release with core domain mapping functionality.

== Additional Information ==

- **Plugin URI**: [https://wpmultisite.com/plugins/wp-domain-mapping/](https://wpmultisite.com/plugins/wp-domain-mapping/)
- **Author**: WPMultisite.com
- **Author URI**: [https://wpmultisite.com/](https://wpmultisite.com/)
- **Support**: Visit [https://wpmultisite.com/forums/](https://wpmultisite.com/forums/) for help.
