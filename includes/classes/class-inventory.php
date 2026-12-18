<?php
/**
 * What the proxy reports about its site.
 *
 * One payload for the daily push. It carries everything the vulnerability
 * matching needs later (versions of core, PHP, database, web server, every
 * plugin and theme), so the scans need no second proxy release. Since 3.2.0 it
 * also carries the file watch result (see File_Watch).
 *
 * @link       https://devrix.com
 * @since      3.0.0
 *
 * @package    Dxsf_Proxy
 * @subpackage Dxsf_Proxy/includes/classes
 * @author     DevriX <contact@devrix.com>
 */

namespace Dxsf_proxy;

/**
 * Inventory class.
 */
class Inventory {

	/**
	 * Collect the full inventory.
	 *
	 * @return array
	 */
	public static function collect() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return array(
			'schema'        => 1,
			'proxy_version' => DXSF_PROXY_VERSION,
			'collected_at'  => gmdate( 'c' ),
			'site'          => self::site(),
			'core'          => self::core(),
			'php'           => self::php(),
			'database'      => self::database(),
			'web_server'    => self::web_server(),
			'plugins'       => self::plugins(),
			'themes'        => self::themes(),
			'users'         => Handlers\Users::find( get_option( 'dxsf_email_extensions', '' ) ),
			'files'         => File_Watch::report(),
		);
	}

	/**
	 * Site facts.
	 *
	 * @return array
	 */
	public static function site() {
		return array(
			'home_url'          => home_url(),
			'site_url'          => site_url(),
			'multisite'         => is_multisite(),
			'locale'            => get_locale(),
			'timezone'          => wp_timezone_string(),
			'wp_debug'          => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'wp_debug_display'  => defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY ),
			'file_edit_allowed' => ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ),
			'wp_cron_disabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
	}

	/**
	 * WordPress core version and the update WordPress itself knows about.
	 *
	 * @return array
	 */
	public static function core() {
		$update  = null;
		$updates = get_site_transient( 'update_core' );

		if ( is_object( $updates ) && ! empty( $updates->updates ) ) {
			foreach ( $updates->updates as $offer ) {
				if ( isset( $offer->response, $offer->current ) && 'upgrade' === $offer->response && version_compare( $offer->current, get_bloginfo( 'version' ), '>' ) ) {
					$update = $offer->current;
					break;
				}
			}
		}

		return array(
			'version'     => get_bloginfo( 'version' ),
			'update'      => $update,
			'auto_update' => self::core_auto_update(),
		);
	}

	/**
	 * Which core releases WordPress installs on its own, the way Core_Upgrader::should_update_to_version() decides.
	 *
	 * @since 3.1.0
	 * @return array
	 */
	public static function core_auto_update() {
		if ( self::updater_disabled() ) {
			return array(
				'major' => false,
				'minor' => false,
			);
		}

		$major = 'enabled' === get_site_option( 'auto_update_core_major', 'unset' );
		$minor = 'enabled' === get_site_option( 'auto_update_core_minor', 'enabled' );

		if ( defined( 'WP_AUTO_UPDATE_CORE' ) ) {
			if ( false === WP_AUTO_UPDATE_CORE ) {
				$major = false;
				$minor = false;
			} elseif ( true === WP_AUTO_UPDATE_CORE || in_array( WP_AUTO_UPDATE_CORE, array( 'beta', 'rc', 'development', 'branch-development' ), true ) ) {
				$major = true;
				$minor = true;
			} elseif ( 'minor' === WP_AUTO_UPDATE_CORE ) {
				$major = false;
				$minor = true;
			}
		}

		return array(
			'major' => (bool) apply_filters( 'allow_major_auto_core_updates', $major ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
			'minor' => (bool) apply_filters( 'allow_minor_auto_core_updates', $minor ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		);
	}

	/**
	 * Whether a plugin or theme updates on its own, and where that comes from.
	 *
	 * "setting" is the auto-updates link on the Plugins or Themes screen (Gravity Forms keeps its background updates
	 * option in step with it); "code" is a filter that forces it, from a plugin, an mu-plugin or the host.
	 *
	 * @since 3.1.0
	 * @param string $type   plugin or theme.
	 * @param string $id     Plugin main file or theme slug, as WordPress stores it in the setting.
	 * @param object $item   The update item the auto_update_{$type} filter receives.
	 * @return array
	 */
	public static function item_auto_update( $type, $id, $item ) {
		if ( self::updater_disabled() ) {
			return array(
				'auto_update'        => false,
				'auto_update_source' => null,
			);
		}

		$setting = wp_is_auto_update_enabled_for_type( $type ) && in_array( $id, (array) get_site_option( "auto_update_{$type}s", array() ), true );
		$final   = (bool) apply_filters( "auto_update_{$type}", $setting, $item ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- core hook.

		return array(
			'auto_update'        => $final,
			'auto_update_source' => $final ? ( $setting ? 'setting' : 'code' ) : null,
		);
	}

	/**
	 * The next patch release of a version, "2.9.26" to "2.9.27": the update the auto_update filters are asked about.
	 *
	 * Plugins such as Gravity Forms answer only for a newer version and refuse major jumps, so asking with the
	 * installed version (or a pending major update) would say "off" on a site that installs the next fix on its own.
	 *
	 * @since 3.1.0
	 * @param string $version Installed version.
	 * @return string
	 */
	public static function next_patch( $version ) {
		if ( preg_match( '/^(.*?)(\d+)(\D*)$/', (string) $version, $matches ) ) {
			return $matches[1] . ( (int) $matches[2] + 1 );
		}

		return $version . '.1';
	}

	/**
	 * Whether all automatic updates are off (AUTOMATIC_UPDATER_DISABLED or the automatic_updater_disabled filter).
	 *
	 * @since 3.1.0
	 * @return bool
	 */
	public static function updater_disabled() {
		static $disabled = null;

		if ( null === $disabled ) {
			$disabled = ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ) || (bool) apply_filters( 'automatic_updater_disabled', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		}

		return $disabled;
	}

	/**
	 * PHP runtime.
	 *
	 * @return array
	 */
	public static function php() {
		return array(
			'version'      => PHP_VERSION,
			'memory_limit' => ini_get( 'memory_limit' ),
			'sapi'         => PHP_SAPI,
		);
	}

	/**
	 * Database server type and version.
	 *
	 * @return array
	 */
	public static function database() {
		global $wpdb;

		$info = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';
		$type = false !== stripos( $info, 'mariadb' ) ? 'mariadb' : 'mysql';

		// MariaDB reports "5.5.5-10.6.12-MariaDB" through the MySQL protocol.
		if ( preg_match( '/(\d+\.\d+\.\d+)-MariaDB/i', $info, $matches ) ) {
			$version = $matches[1];
		} elseif ( preg_match( '/^(\d+\.\d+\.\d+)/', $info, $matches ) ) {
			$version = $matches[1];
		} else {
			$version = method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '';
		}

		return array(
			'type'    => $type,
			'version' => $version,
			'raw'     => $info,
		);
	}

	/**
	 * Web server software. Unknown when the push runs outside a web request.
	 *
	 * @return array
	 */
	public static function web_server() {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$name     = '';
		$version  = '';

		if ( preg_match( '/^([a-z\-]+)(?:\/([\d.]+))?/i', $software, $matches ) ) {
			$name    = strtolower( $matches[1] );
			$version = isset( $matches[2] ) ? $matches[2] : '';
		}

		return array(
			'name'    => $name,
			'version' => $version,
			'raw'     => $software,
		);
	}

	/**
	 * Every installed plugin, must-use plugins included.
	 *
	 * @return array
	 */
	public static function plugins() {
		$updates = get_site_transient( 'update_plugins' );
		$updates = is_object( $updates ) && ! empty( $updates->response ) ? $updates->response : array();
		$list    = array();

		foreach ( get_plugins() as $file => $plugin ) {
			$slug   = self::plugin_slug( $file );
			$update = isset( $updates[ $file ]->new_version ) ? $updates[ $file ]->new_version : null;
			$item   = isset( $updates[ $file ] ) && is_object( $updates[ $file ] ) ? clone $updates[ $file ] : (object) array(
				'plugin' => $file,
				'slug'   => $slug,
			);

			$item->new_version = self::next_patch( $plugin['Version'] );

			$list[] = array(
				'slug'           => $slug,
				'file'           => $file,
				'name'           => $plugin['Name'],
				'version'        => $plugin['Version'],
				'kind'           => 'plugin',
				'active'         => is_plugin_active( $file ),
				'network_active' => is_multisite() && is_plugin_active_for_network( $file ),
				'update'         => $update,
			) + self::item_auto_update( 'plugin', $file, $item );
		}

		foreach ( get_mu_plugins() as $file => $plugin ) {
			$list[] = array(
				'slug'           => self::plugin_slug( $file ),
				'file'           => $file,
				'name'           => $plugin['Name'],
				'version'        => $plugin['Version'],
				'kind'           => 'mu-plugin',
				'active'         => true,
				'network_active' => false,
				'update'         => null,
			);
		}

		return $list;
	}

	/**
	 * Every installed theme, with the active parent and child flagged.
	 *
	 * @return array
	 */
	public static function themes() {
		$updates    = get_site_transient( 'update_themes' );
		$updates    = is_object( $updates ) && ! empty( $updates->response ) ? $updates->response : array();
		$template   = get_template();
		$stylesheet = get_stylesheet();
		$list       = array();

		foreach ( wp_get_themes() as $slug => $theme ) {
			$item = (object) ( isset( $updates[ $slug ] ) && is_array( $updates[ $slug ] ) ? $updates[ $slug ] : array( 'theme' => $slug ) );

			$item->new_version = self::next_patch( (string) $theme->get( 'Version' ) );

			$list[] = array(
				'slug'    => $slug,
				'name'    => $theme->get( 'Name' ),
				'version' => $theme->get( 'Version' ),
				'active'  => $slug === $stylesheet || $slug === $template,
				'role'    => $slug === $stylesheet ? ( $stylesheet === $template ? 'theme' : 'child' ) : ( $slug === $template ? 'parent' : '' ),
				'update'  => isset( $updates[ $slug ]['new_version'] ) ? $updates[ $slug ]['new_version'] : null,
			) + self::item_auto_update( 'theme', $slug, $item );
		}

		return $list;
	}

	/**
	 * Plugin slug from its main file: the folder, or the file name for single-file plugins.
	 *
	 * @param string $file Plugin main file relative to the plugins folder.
	 * @return string
	 */
	public static function plugin_slug( $file ) {
		$dir = dirname( $file );

		return '.' === $dir ? basename( $file, '.php' ) : $dir;
	}
}
