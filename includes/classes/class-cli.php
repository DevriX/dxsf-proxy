<?php
/**
 * WP-CLI commands: connect, push, status, inventory, files.
 *
 * @link       https://devrix.com
 * @since      3.0.0
 *
 * @package    Dxsf_Proxy
 * @subpackage Dxsf_Proxy/includes/classes
 * @author     DevriX <contact@devrix.com>
 */

namespace Dxsf_proxy;

use WP_CLI;

/**
 * Manage the connection to the Stability Framework core.
 */
class CLI {

	/**
	 * Connect this site to the core and send the first inventory.
	 *
	 * ## OPTIONS
	 *
	 * --core-url=<url>
	 * : Core URL, from the dashboard.
	 *
	 * --site-id=<id>
	 * : Site id from the dashboard.
	 *
	 * [--site-key=<key>]
	 * : Site key from the dashboard. Left out, it is asked for with the input hidden, or read from STDIN when piped, so it stays out of the shell history.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dxsf connect --core-url=<core url> --site-id=<site id>
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function connect( $args, $assoc_args ) {
		if ( isset( $assoc_args['site-key'] ) ) {
			$key = $assoc_args['site-key'];
		} elseif ( function_exists( 'posix_isatty' ) && posix_isatty( STDIN ) ) {
			$key = trim( (string) \cli\prompt( 'Site key', false, ': ', true ) );
		} else {
			$key = trim( (string) fgets( STDIN ) );
		}

		if ( '' === $key ) {
			WP_CLI::error( 'No site key given.' );
		}

		Settings::save_connection( $assoc_args['core-url'], $assoc_args['site-id'], $key );
		Client::schedule();

		$this->push();
	}

	/**
	 * Send the inventory to the core now.
	 */
	public function push() {
		$result = Client::push( 'cli' );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( Settings::last_push()['message'] );
	}

	/**
	 * Show the connection and the last push.
	 */
	public function status() {
		$last = Settings::last_push();
		$next = wp_next_scheduled( Client::HOOK );

		$rows = array(
			array(
				'field' => 'proxy_version',
				'value' => DXSF_PROXY_VERSION,
			),
			array(
				'field' => 'core_url',
				'value' => Settings::core_url(),
			),
			array(
				'field' => 'site_id',
				'value' => Settings::site_id(),
			),
			array(
				'field' => 'site_key',
				'value' => '' === Settings::site_key() ? 'missing' : 'set',
			),
			array(
				'field' => 'status',
				'value' => Settings::connected() ? Settings::status() : 'not connected',
			),
			array(
				'field' => 'last_push',
				'value' => $last['time'] ? gmdate( 'c', $last['time'] ) . ' ' . ( $last['ok'] ? 'ok' : 'failed' ) . ': ' . $last['message'] : 'never',
			),
			array(
				'field' => 'next_push',
				'value' => $next ? gmdate( 'c', $next ) : 'not scheduled',
			),
		);

		$watch      = File_Watch::last_result();
		$watch_next = wp_next_scheduled( File_Watch::HOOK );

		$rows[] = array(
			'field' => 'file_watch_mode',
			'value' => File_Watch::disabled() ? 'disabled' : ( $watch ? $watch['mode'] : 'never checked' ),
		);
		$rows[] = array(
			'field' => 'file_watch_last',
			'value' => $watch ? $watch['checked_at'] . ': ' . self::watch_summary( $watch ) : 'never',
		);
		$rows[] = array(
			'field' => 'file_watch_next',
			'value' => $watch_next ? gmdate( 'c', $watch_next ) : 'not scheduled',
		);

		WP_CLI\Utils\format_items( 'table', $rows, array( 'field', 'value' ) );
	}

	/**
	 * Print the inventory the proxy would send, as JSON.
	 */
	public function inventory() {
		WP_CLI::line( wp_json_encode( Inventory::collect(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * File watch: files that differ from the site's git, or from the recorded baseline, and PHP files under uploads.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : What to do.
	 * ---
	 * default: check
	 * options:
	 *   - check
	 *   - baseline
	 *   - exclusions
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Check now: store the result, alert on new findings and push them to the core.
	 *     wp dxsf files
	 *
	 *     # Record the hash baseline, for sites without git.
	 *     wp dxsf files baseline
	 *
	 *     # The exclusion patterns in effect and where each comes from.
	 *     wp dxsf files exclusions
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function files( $args, $assoc_args ) {
		$action = isset( $args[0] ) ? $args[0] : 'check';
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';

		if ( 'baseline' === $action ) {
			$summary = File_Watch::record_baseline();

			if ( is_wp_error( $summary ) ) {
				WP_CLI::error( $summary->get_error_message() );
			}

			if ( 'json' === $format ) {
				WP_CLI::line( wp_json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				return;
			}

			WP_CLI::success( sprintf( 'Baseline recorded: %d files, stored in %s%s.', $summary['files'], 'file' === $summary['storage'] ? 'the uploads folder' : 'the database', $summary['truncated'] ? ', truncated by the file or time limit' : '' ) );
			return;
		}

		if ( 'exclusions' === $action ) {
			$result = File_Watch::last_result();
			$base   = $result && ! empty( $result['base'] ) ? $result['base'] : File_Watch::site_root();
			$rows   = array();

			foreach ( File_Watch::resolve_patterns( File_Watch::exclusions(), $base ) as $item ) {
				$rows[] = array(
					'pattern'  => $item['original'],
					'resolved' => $item['pattern'],
					'source'   => $item['source'],
				);
			}

			WP_CLI\Utils\format_items( $format, $rows, array( 'pattern', 'resolved', 'source' ) );
			return;
		}

		$result = File_Watch::run( true );

		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		WP_CLI::line( 'Mode: ' . File_Watch::describe_mode( $result ) . ( $result['base'] ? ' (paths relative to ' . $result['base'] . ')' : '' ) );

		if ( ! empty( $result['git_error'] ) && 'git' !== $result['mode'] ) {
			WP_CLI::warning( 'git: ' . $result['git_error'] );
		}

		if ( $result['findings'] ) {
			$rows = array();

			foreach ( $result['findings'] as $finding ) {
				$rows[] = array(
					'status' => $finding['status'],
					'path'   => $finding['path'] . ( isset( $finding['from'] ) ? ' (from ' . $finding['from'] . ')' : '' ),
				);
			}

			WP_CLI\Utils\format_items( 'table', $rows, array( 'status', 'path' ) );
		}

		$summary = self::watch_summary( $result );

		if ( ! empty( $result['error'] ) ) {
			WP_CLI::error( $summary );
		}

		if ( $result['total'] ) {
			WP_CLI::warning( $summary );
		} else {
			WP_CLI::success( $summary );
		}
	}

	/**
	 * One line about a file watch result.
	 *
	 * @param array $result File watch result.
	 * @return string
	 */
	private static function watch_summary( $result ) {
		$parts = array();

		foreach ( (array) $result['counts'] as $status => $count ) {
			$parts[] = $count . ' ' . $status;
		}

		$line = $result['total'] ? $result['total'] . ' findings (' . implode( ', ', $parts ) . ')' : 'no findings';

		if ( $result['total'] > count( $result['findings'] ) ) {
			$line .= ', first ' . count( $result['findings'] ) . ' listed';
		}

		$line .= ', ' . (int) $result['excluded'] . ' excluded' . ( $result['truncated'] ? ', truncated' : '' ) . '.';

		return empty( $result['error'] ) ? $line : 'error: ' . $result['error'] . ' ' . $line;
	}
}
