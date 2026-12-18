<?php
/**
 * Fired during plugin activation.
 *
 * This class defines all code necessary to run during the plugin's activation.
 *
 * @link       https://devrix.com
 * @since      1.0.0
 *
 * @package    Dxsf_Proxy
 * @subpackage Dxsf_Proxy/includes/classes
 * @author     DevriX <contact@devrix.com>
 */

namespace Dxsf_proxy;

/**
 * Activator class.
 */
class Activator {

	/**
	 * Schedule the file watch. The push is scheduled on init once the site is connected, see Client::schedule().
	 *
	 * @since    1.0.0
	 */
	public static function activate() {
		require_once __DIR__ . '/class-file-watch.php';

		File_Watch::schedule();
	}
}
