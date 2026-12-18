<?php
/**
 * File watch: files that differ from the site's git, or from a recorded hash baseline.
 *
 * Three checks make one result:
 *
 * - git: `git status` of the work tree the site lives in (modified, untracked, deleted, added, renamed).
 *   Files that .gitignore hides are invisible to it.
 * - baseline: where there is no git or no proc_open (WP Engine, Pagely and other managed hosts), the sha1
 *   and size of the code files recorded with `wp dxsf files baseline`, compared with the files now.
 * - uploads: every PHP-family file under the uploads folder, always, whatever git or the default exclusions say.
 *
 * Exclusions are glob patterns matched with fnmatch() against the reported path, without FNM_PATHNAME,
 * so `*` also matches `/`: `dir/*` covers everything below dir, and `*.log` matches log files in every folder.
 * A pattern without a slash is also matched against the file name alone. A pattern ending in `/` means
 * everything below that folder. `{content}` and `{uploads}` stand for the wp-content and uploads folders.
 *
 * Paths are reported relative to the git work tree in git mode and to the site root otherwise.
 * Only paths are reported, never file contents.
 *
 * @link       https://devrix.com
 * @since      3.2.0
 *
 * @package    Dxsf_Proxy
 * @subpackage Dxsf_Proxy/includes/classes
 * @author     DevriX <contact@devrix.com>
 */

namespace Dxsf_proxy;

use WP_Error;

/**
 * File watch class.
 */
class File_Watch {

	/**
	 * WP-Cron hook of the hourly check.
	 *
	 * @var string
	 */
	const HOOK = 'dxsf_proxy_file_watch';

	/**
	 * Option with the last result.
	 *
	 * @var string
	 */
	const RESULT_OPTION = 'dxsf_file_watch_result';

	/**
	 * Option with the keys (status and path) of the findings already alerted on.
	 *
	 * @var string
	 */
	const KNOWN_OPTION = 'dxsf_file_watch_known';

	/**
	 * Option with the baseline facts: file name, time, root, count.
	 *
	 * @var string
	 */
	const BASELINE_OPTION = 'dxsf_file_watch_baseline';

	/**
	 * Option with the baseline itself, used when it cannot be written to the uploads folder.
	 *
	 * @var string
	 */
	const BASELINE_DATA_OPTION = 'dxsf_file_watch_baseline_data';

	/**
	 * Transient that stops two checks from running at once.
	 *
	 * @var string
	 */
	const LOCK = 'dxsf_file_watch_lock';

	/**
	 * Folder under uploads that holds the baseline file.
	 *
	 * @var string
	 */
	const STORAGE_DIR = 'dxsf-proxy';

	/**
	 * Age in seconds under which the inventory reuses the last result instead of checking again.
	 *
	 * @var int
	 */
	const MAX_AGE = 3600;

	/**
	 * Findings kept in the result. The total is reported in full.
	 *
	 * @var int
	 */
	const REPORT_LIMIT = 500;

	/**
	 * New findings listed in an alert.
	 *
	 * @var int
	 */
	const ALERT_LIMIT = 20;

	/**
	 * Keys remembered for the alert diff.
	 *
	 * @var int
	 */
	const KNOWN_LIMIT = 20000;

	/**
	 * Seconds git status may run before it is stopped.
	 *
	 * @var int
	 */
	const GIT_TIMEOUT = 20;

	/**
	 * Bytes of git output read before it is stopped.
	 *
	 * @var int
	 */
	const GIT_MAX_OUTPUT = 16777216;

	/**
	 * Files one folder walk looks at before it stops and reports truncated.
	 *
	 * @var int
	 */
	const WALK_FILE_LIMIT = 100000;

	/**
	 * Seconds one folder walk may take before it stops and reports truncated.
	 *
	 * @var int
	 */
	const WALK_TIME_LIMIT = 25;

	/**
	 * Default exclusions: folders and files that change on a healthy site.
	 *
	 * {uploads}/* hides only what git and the baseline see there: PHP files under uploads are reported
	 * as php_in_uploads anyway, which only an exclusion from the settings, the constant or the filter silences.
	 *
	 * @var string[]
	 */
	const DEFAULT_EXCLUDES = array(
		'{content}/cache/*',
		'{uploads}/*',
		'{content}/wflogs/*',
		'{content}/upgrade/*',
		'{content}/upgrade-temp-backup/*',
		'{content}/w3tc-config/*',
		'{content}/litespeed/*',
		'{content}/et-cache/*',
		'{content}/advanced-cache.php',
		'{content}/object-cache.php',
		'*.log',
	);

	/**
	 * Extensions the baseline records. Files named .htaccess and .user.ini count by their "extension".
	 *
	 * @var string[]
	 */
	const EXTENSIONS = array( 'php', 'phtml', 'pht', 'phps', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phar', 'inc', 'js', 'htaccess', 'ini', 'html', 'htm' );

	/**
	 * PHP-family file names, double extensions such as shell.php.jpg included.
	 *
	 * @var string
	 */
	const PHP_NAME = '/\.(?:php[0-9s]?|phtml|pht|phar)(?:\.|$)/i';

	/**
	 * Statuses, in the order they are listed.
	 *
	 * @var string[]
	 */
	const STATUSES = array( 'php_in_uploads', 'untracked', 'added', 'modified', 'renamed', 'deleted', 'baseline_new', 'baseline_modified', 'baseline_deleted' );

	/*
	 * Schedule.
	 */

	/**
	 * Schedule the hourly check. Runs on init too, since updated installs never run the activation hook.
	 */
	public static function schedule() {
		if ( self::disabled() ) {
			return;
		}

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + wp_rand( 60, 15 * MINUTE_IN_SECONDS ), 'hourly', self::HOOK );
		}
	}

	/**
	 * Stop the hourly check.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * WP-Cron callback.
	 */
	public static function scheduled_check() {
		if ( self::disabled() ) {
			self::unschedule();
			return;
		}

		self::run( true );
	}

	/**
	 * Whether DXSF_FILE_WATCH_DISABLED in wp-config.php turns the check off.
	 *
	 * @return bool
	 */
	public static function disabled() {
		return defined( 'DXSF_FILE_WATCH_DISABLED' ) && DXSF_FILE_WATCH_DISABLED;
	}

	/*
	 * Results.
	 */

	/**
	 * The last stored result, or null.
	 *
	 * @return array|null
	 */
	public static function last_result() {
		$result = get_option( self::RESULT_OPTION, null );

		return is_array( $result ) ? $result : null;
	}

	/**
	 * The result for the inventory: the last one while it is under an hour old, a new check otherwise.
	 *
	 * Never pushes, since the inventory is on its way to the core already.
	 *
	 * @return array
	 */
	public static function report() {
		if ( self::disabled() ) {
			return array(
				'mode'  => 'disabled',
				'error' => 'DXSF_FILE_WATCH_DISABLED is set.',
			);
		}

		$last = self::last_result();

		if ( $last && isset( $last['checked_ts'] ) && time() - (int) $last['checked_ts'] < self::MAX_AGE ) {
			return $last;
		}

		return self::run( false );
	}

	/**
	 * Check now, store the result, alert on new findings, and push them to the core.
	 *
	 * @param bool $push Push the inventory when there are new findings.
	 * @return array The result.
	 */
	public static function run( $push = true ) {
		if ( get_transient( self::LOCK ) ) {
			$last = self::last_result();
			return $last ? $last : self::empty_result( 'none', 'A check is already running.' );
		}

		set_transient( self::LOCK, time(), 10 * MINUTE_IN_SECONDS );

		try {
			$result = self::scan();
		} catch ( \Throwable $e ) {
			$result = self::empty_result( 'none', 'The check failed: ' . $e->getMessage() );
		}

		$previous = self::last_result();
		$keys     = isset( $result['keys'] ) ? $result['keys'] : array();
		$all      = isset( $result['all'] ) ? $result['all'] : array();
		unset( $result['keys'], $result['all'] );

		$known = get_option( self::KNOWN_OPTION, array() );
		$known = is_array( $known ) ? $known : array();
		$new   = array();

		foreach ( $all as $finding ) {
			if ( ! isset( $known[ self::key( $finding ) ] ) ) {
				$new[] = $finding;
			}
		}

		// A partial check must not forget what it did not get to, or the next full one alerts on it again.
		if ( ! empty( $result['truncated'] ) || ! empty( $result['error'] ) ) {
			$keys = $known + $keys;
		}

		update_option( self::KNOWN_OPTION, array_slice( $keys, 0, self::KNOWN_LIMIT, true ), false );
		update_option( self::RESULT_OPTION, $result, false );
		delete_transient( self::LOCK );

		if ( $new ) {
			self::alert_new( $result, $new );
		}

		$worked_before = $previous && empty( $previous['error'] ) && isset( $previous['mode'] ) && 'none' !== $previous['mode'];

		if ( $worked_before && ! empty( $result['error'] ) ) {
			self::alert_error( $result );
		}

		if ( $new && $push && Settings::connected() ) {
			Client::push( 'schedule' );
		}

		return $result;
	}

	/**
	 * Run the checks.
	 *
	 * @return array The result, plus `all` (every finding) and `keys` for run().
	 */
	public static function scan() {
		$started    = microtime( true );
		$exclusions = self::exclusions();
		$site_root  = self::site_root();
		$git_root   = self::find_git_root();
		$findings   = array();
		$truncated  = false;
		$error      = null;
		$git_error  = null;
		$mode       = 'none';
		$head       = null;
		$branch     = null;
		$base       = $site_root;

		if ( $git_root && self::can_exec() ) {
			$git = self::git_status( $git_root );

			if ( is_wp_error( $git ) ) {
				$git_error = $git->get_error_message();
			} else {
				$mode      = 'git';
				$base      = $git_root;
				$findings  = $git['findings'];
				$truncated = $git['truncated'];
				$rev       = self::git_head( $git_root );
				$head      = $rev['head'];
				$branch    = $rev['branch'];
			}
		} elseif ( $git_root ) {
			$git_error = 'proc_open is not available, so git cannot run.';
		}

		$patterns = self::resolve_patterns( $exclusions, $base );

		if ( 'git' !== $mode ) {
			$baseline = self::baseline_compare( $site_root, $patterns );

			if ( is_wp_error( $baseline ) ) {
				$error = $git_error ? $git_error . ' ' . $baseline->get_error_message() : $baseline->get_error_message();
			} else {
				$mode      = 'baseline';
				$findings  = $baseline['findings'];
				$truncated = $baseline['truncated'];
			}
		}

		$uploads = self::uploads_check( $base );

		if ( $uploads['truncated'] ) {
			$truncated = true;
		}

		$user_patterns = array_values(
			array_filter(
				$patterns,
				function ( $item ) {
					return 'default' !== $item['source'];
				}
			)
		);

		$all      = array();
		$excluded = 0;

		foreach ( $findings as $finding ) {
			$finding['path'] = self::clean_path( $finding['path'] );

			if ( isset( $finding['from'] ) ) {
				$finding['from'] = self::clean_path( $finding['from'] );
			}

			if ( null !== self::excluded( $finding['path'], $patterns ) ) {
				++$excluded;
				continue;
			}

			$all[] = $finding;
		}

		foreach ( $uploads['findings'] as $finding ) {
			$finding['path'] = self::clean_path( $finding['path'] );

			if ( null !== self::excluded( $finding['path'], $user_patterns ) ) {
				++$excluded;
				continue;
			}

			$all[] = $finding;
		}

		$all    = self::sort_findings( $all );
		$counts = array_fill_keys( self::STATUSES, 0 );
		$keys   = array();

		foreach ( $all as $finding ) {
			++$counts[ $finding['status'] ];
			$keys[ self::key( $finding ) ] = 1;
		}

		$result = self::empty_result( $mode, $error );

		return array_merge(
			$result,
			array(
				'git_root'    => $git_root,
				'base'        => $base,
				'head'        => $head,
				'branch'      => $branch,
				'git_error'   => $git_error,
				'baseline'    => self::baseline_meta() ? self::baseline_summary() : null,
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'truncated'   => $truncated,
				'counts'      => array_filter( $counts ),
				'excluded'    => $excluded,
				'total'       => count( $all ),
				'findings'    => array_slice( $all, 0, self::REPORT_LIMIT ),
				'all'         => $all,
				'keys'        => $keys,
			)
		);
	}

	/**
	 * A result without findings.
	 *
	 * @param string      $mode  git, baseline or none.
	 * @param string|null $error What went wrong.
	 * @return array
	 */
	public static function empty_result( $mode, $error = null ) {
		return array(
			'mode'        => $mode,
			'git_root'    => null,
			'base'        => null,
			'head'        => null,
			'branch'      => null,
			'error'       => $error,
			'git_error'   => null,
			'baseline'    => null,
			'checked_at'  => gmdate( 'c' ),
			'checked_ts'  => time(),
			'duration_ms' => 0,
			'truncated'   => false,
			'counts'      => array(),
			'excluded'    => 0,
			'total'       => 0,
			'findings'    => array(),
		);
	}

	/**
	 * Alert-diff key of a finding.
	 *
	 * @param array $finding Finding.
	 * @return string
	 */
	public static function key( $finding ) {
		return md5( $finding['status'] . '|' . $finding['path'] );
	}

	/**
	 * Sort by status, then path.
	 *
	 * @param array $findings Findings.
	 * @return array
	 */
	public static function sort_findings( $findings ) {
		$order = array_flip( self::STATUSES );

		usort(
			$findings,
			function ( $a, $b ) use ( $order ) {
				$sa = isset( $order[ $a['status'] ] ) ? $order[ $a['status'] ] : 99;
				$sb = isset( $order[ $b['status'] ] ) ? $order[ $b['status'] ] : 99;

				return $sa === $sb ? strcmp( $a['path'], $b['path'] ) : $sa - $sb;
			}
		);

		return $findings;
	}

	/**
	 * A path safe to show and to JSON-encode: control characters and invalid UTF-8 become "?".
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function clean_path( $path ) {
		$path = (string) $path;

		if ( ! preg_match( '//u', $path ) ) {
			$path = preg_replace( '/[\x80-\xFF]/', '?', $path );
		}

		return preg_replace( '/[\x00-\x1F\x7F]/', '?', $path );
	}

	/*
	 * Paths.
	 */

	/**
	 * The site root: ABSPATH, or the folder that holds both ABSPATH and wp-content when wp-content sits elsewhere.
	 *
	 * @return string Without a trailing slash.
	 */
	public static function site_root() {
		$abspath = self::normalize_dir( ABSPATH );
		$content = self::normalize_dir( WP_CONTENT_DIR );

		return self::common_dir( $abspath, $content );
	}

	/**
	 * The deepest folder two folders share.
	 *
	 * @param string $a Folder.
	 * @param string $b Folder.
	 * @return string
	 */
	public static function common_dir( $a, $b ) {
		$a      = explode( '/', $a );
		$b      = explode( '/', $b );
		$common = array();

		foreach ( $a as $i => $part ) {
			if ( ! isset( $b[ $i ] ) || $b[ $i ] !== $part ) {
				break;
			}
			$common[] = $part;
		}

		$dir = implode( '/', $common );

		return '' === $dir ? '/' : $dir;
	}

	/**
	 * Real path of a folder, with forward slashes and no trailing slash.
	 *
	 * @param string $dir Folder.
	 * @return string
	 */
	public static function normalize_dir( $dir ) {
		$real = realpath( $dir );
		$dir  = str_replace( '\\', '/', false === $real ? (string) $dir : $real );

		return '/' === $dir ? $dir : rtrim( $dir, '/' );
	}

	/**
	 * A path relative to a base folder: '' for the base itself, null when it is outside.
	 *
	 * @param string $path Absolute path.
	 * @param string $base Absolute base folder.
	 * @return string|null
	 */
	public static function relative( $path, $base ) {
		$path = self::normalize_dir( $path );
		$base = self::normalize_dir( $base );

		if ( $path === $base ) {
			return '';
		}

		$prefix = '/' === $base ? '/' : $base . '/';

		return 0 === strpos( $path, $prefix ) ? substr( $path, strlen( $prefix ) ) : null;
	}

	/**
	 * The uploads folder.
	 *
	 * @return string
	 */
	public static function uploads_dir() {
		$uploads = wp_upload_dir( null, false );

		return self::normalize_dir( ! empty( $uploads['basedir'] ) ? $uploads['basedir'] : WP_CONTENT_DIR . '/uploads' );
	}

	/**
	 * The git work tree the site is in: the nearest folder with a .git folder or file, above wp-content first, then above ABSPATH.
	 *
	 * @return string|null
	 */
	public static function find_git_root() {
		foreach ( array( WP_CONTENT_DIR, ABSPATH ) as $start ) {
			$dir = self::normalize_dir( $start );

			while ( '' !== $dir ) {
				// open_basedir may refuse folders above the site; that only means no repository there.
				if ( @file_exists( $dir . '/.git' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir warnings above the site root.
					return $dir;
				}

				$parent = dirname( $dir );

				if ( $parent === $dir ) {
					break;
				}

				$dir = $parent;
			}
		}

		return null;
	}

	/*
	 * Git.
	 */

	/**
	 * Whether this PHP may start a process.
	 *
	 * @return bool
	 */
	public static function can_exec() {
		$needed   = array( 'proc_open', 'proc_close', 'proc_terminate', 'stream_select' );
		$disabled = array_map( 'trim', explode( ',', strtolower( (string) ini_get( 'disable_functions' ) ) ) );

		foreach ( $needed as $function ) {
			if ( ! function_exists( $function ) || in_array( $function, $disabled, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The git binary: DXSF_GIT_BINARY when it is an absolute path to an executable, "git" from PATH otherwise.
	 *
	 * @return string
	 */
	public static function git_binary() {
		if ( defined( 'DXSF_GIT_BINARY' ) && is_string( DXSF_GIT_BINARY ) && '/' === substr( DXSF_GIT_BINARY, 0, 1 ) && is_executable( DXSF_GIT_BINARY ) ) {
			return DXSF_GIT_BINARY;
		}

		return 'git';
	}

	/**
	 * Git arguments shared by every call: read-only, no fsmonitor hook, and the work tree trusted even when another user owns it.
	 *
	 * @param string $root Work tree.
	 * @return string[]
	 */
	public static function git_argv( $root ) {
		return array(
			self::git_binary(),
			'-c',
			'core.quotepath=off',
			'-c',
			'core.fsmonitor=false',
			'-c',
			'safe.directory=' . $root,
			'-C',
			$root,
		);
	}

	/**
	 * `git status` of the work tree.
	 *
	 * @param string $root Work tree.
	 * @return array{findings:array,truncated:bool}|WP_Error
	 */
	public static function git_status( $root ) {
		$argv   = array_merge( self::git_argv( $root ), array( 'status', '--porcelain=v1', '-z', '--untracked-files=all' ) );
		$output = self::exec( $argv, $root, self::GIT_TIMEOUT, self::GIT_MAX_OUTPUT );

		if ( is_wp_error( $output ) ) {
			return $output;
		}

		if ( $output['timed_out'] ) {
			return new WP_Error( 'dxsf_git_timeout', sprintf( 'git status did not finish within %d seconds.', self::GIT_TIMEOUT ) );
		}

		if ( 0 !== $output['code'] && ! $output['overflow'] ) {
			$message = trim( self::clean_path( substr( $output['stderr'], 0, 500 ) ) );
			return new WP_Error( 'dxsf_git_failed', 'git status failed (exit ' . $output['code'] . ')' . ( '' !== $message ? ': ' . $message : '.' ) );
		}

		$stdout = $output['stdout'];

		// Cut off mid-entry: drop the incomplete last entry.
		if ( $output['overflow'] ) {
			$cut    = strrpos( $stdout, "\0" );
			$stdout = false === $cut ? '' : substr( $stdout, 0, $cut + 1 );
		}

		return array(
			'findings'  => self::parse_porcelain( $stdout ),
			'truncated' => $output['overflow'],
		);
	}

	/**
	 * The commit and branch the work tree is on.
	 *
	 * @param string $root Work tree.
	 * @return array{head:string|null,branch:string|null}
	 */
	public static function git_head( $root ) {
		$output = self::exec( array_merge( self::git_argv( $root ), array( 'rev-parse', 'HEAD', '--abbrev-ref', 'HEAD' ) ), $root, 5, 4096 );
		$head   = null;
		$branch = null;

		if ( ! is_wp_error( $output ) && 0 === $output['code'] ) {
			$lines = explode( "\n", trim( $output['stdout'] ) );

			if ( isset( $lines[0] ) && preg_match( '/^[0-9a-f]{40,64}$/', $lines[0] ) ) {
				$head = $lines[0];
			}

			if ( isset( $lines[1] ) && '' !== $lines[1] ) {
				$branch = self::clean_path( $lines[1] );
			}
		}

		return array(
			'head'   => $head,
			'branch' => $branch,
		);
	}

	/**
	 * Parse `git status --porcelain=v1 -z`.
	 *
	 * Each entry is "XY path" ended by NUL. A rename or copy is followed by one more NUL-ended field, the old path.
	 *
	 * @param string $raw Output.
	 * @return array[] Findings: path, status, and from for renames and copies.
	 */
	public static function parse_porcelain( $raw ) {
		$fields   = explode( "\0", (string) $raw );
		$count    = count( $fields );
		$findings = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$entry = $fields[ $i ];

			if ( strlen( $entry ) < 4 || ' ' !== $entry[2] ) {
				continue;
			}

			$x       = $entry[0];
			$y       = $entry[1];
			$path    = substr( $entry, 3 );
			$finding = array( 'path' => $path );

			if ( 'R' === $x || 'C' === $x || 'R' === $y || 'C' === $y ) {
				$finding['from']   = isset( $fields[ $i + 1 ] ) ? $fields[ $i + 1 ] : '';
				$finding['status'] = ( 'R' === $x || 'R' === $y ) ? 'renamed' : 'added';
				++$i;
			} elseif ( '?' === $x && '?' === $y ) {
				$finding['status'] = 'untracked';
			} elseif ( '!' === $x ) {
				continue;
			} elseif ( 'D' === $x || 'D' === $y ) {
				$finding['status'] = 'deleted';
			} elseif ( 'A' === $x ) {
				$finding['status'] = 'added';
			} else {
				$finding['status'] = 'modified';
			}

			$findings[] = $finding;
		}

		return $findings;
	}

	/**
	 * Run a command from an argument list, never through a shell, with a hard time limit.
	 *
	 * @param string[] $argv       Command and arguments.
	 * @param string   $cwd        Working folder.
	 * @param int      $timeout    Seconds before the process is killed.
	 * @param int      $max_output Bytes of stdout read before the process is killed.
	 * @return array{stdout:string,stderr:string,code:int,timed_out:bool,overflow:bool}|WP_Error
	 */
	public static function exec( array $argv, $cwd, $timeout, $max_output ) {
		if ( ! self::can_exec() ) {
			return new WP_Error( 'dxsf_no_exec', 'proc_open is not available.' );
		}

		$path = getenv( 'PATH' );
		$env  = array(
			'PATH'                => $path ? $path : '/usr/local/bin:/usr/bin:/bin',
			'HOME'                => sys_get_temp_dir(),
			'LC_ALL'              => 'C',
			'GIT_OPTIONAL_LOCKS'  => '0',
			'GIT_TERMINAL_PROMPT' => '0',
		);

		$pipes       = array();
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		// An argument array runs the binary directly, without /bin/sh, so nothing in it is parsed by a shell.
		$process = proc_open( $argv, $descriptors, $pipes, $cwd, $env ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- git status needs a process; argv array, no shell, and can_exec() checks it first.

		if ( ! is_resource( $process ) ) {
			return new WP_Error( 'dxsf_exec_failed', 'Could not start ' . basename( $argv[0] ) . '.' );
		}

		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- process pipe.
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$stdout    = '';
		$stderr    = '';
		$timed_out = false;
		$overflow  = false;
		$deadline  = microtime( true ) + $timeout;
		$open      = array(
			1 => $pipes[1],
			2 => $pipes[2],
		);

		while ( $open ) {
			$left = $deadline - microtime( true );

			if ( $left <= 0 ) {
				$timed_out = true;
				break;
			}

			$read   = array_values( $open );
			$write  = null;
			$except = null;

			if ( false === stream_select( $read, $write, $except, (int) $left, (int) ( ( $left - (int) $left ) * 1000000 ) ) ) {
				break;
			}

			foreach ( $open as $fd => $pipe ) {
				if ( ! in_array( $pipe, $read, true ) ) {
					continue;
				}

				$chunk = fread( $pipe, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- process pipe.

				if ( 1 === $fd ) {
					$stdout .= (string) $chunk;
				} elseif ( strlen( $stderr ) < 65536 ) {
					$stderr .= (string) $chunk;
				}

				if ( feof( $pipe ) ) {
					unset( $open[ $fd ] );
				}
			}

			if ( strlen( $stdout ) > $max_output ) {
				$overflow = true;
				break;
			}
		}

		if ( $timed_out || $overflow ) {
			proc_terminate( $process, 9 );
		}

		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- process pipe.
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- process pipe.

		$code = proc_close( $process );

		return array(
			'stdout'    => $overflow ? substr( $stdout, 0, $max_output ) : $stdout,
			'stderr'    => $stderr,
			'code'      => (int) $code,
			'timed_out' => $timed_out,
			'overflow'  => $overflow,
		);
	}

	/*
	 * Uploads and baseline.
	 */

	/**
	 * Every PHP-family file under uploads.
	 *
	 * @param string $base Folder the paths are reported relative to.
	 * @return array{findings:array,truncated:bool}
	 */
	public static function uploads_check( $base ) {
		$uploads  = self::uploads_dir();
		$findings = array();

		if ( ! is_dir( $uploads ) ) {
			return array(
				'findings'  => array(),
				'truncated' => false,
			);
		}

		$truncated = self::walk(
			$uploads,
			null,
			function ( $file, $name ) use ( &$findings, $base ) {
				if ( preg_match( self::PHP_NAME, $name ) ) {
					$relative   = self::relative( $file, $base );
					$findings[] = array(
						'path'   => null === $relative ? $file : $relative,
						'status' => 'php_in_uploads',
					);
				}
			}
		);

		return array(
			'findings'  => $findings,
			'truncated' => $truncated,
		);
	}

	/**
	 * Walk a folder without following symlinks out of it.
	 *
	 * @param string        $root    Folder.
	 * @param callable|null $prune   Gets the folder path relative to $root, returns true to skip it.
	 * @param callable      $on_file Gets the absolute path and the file name.
	 * @return bool Whether the walk stopped early (file or time limit).
	 */
	public static function walk( $root, $prune, $on_file ) {
		$root     = self::normalize_dir( $root );
		$deadline = microtime( true ) + self::WALK_TIME_LIMIT;
		$files    = 0;

		$directory = new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::UNIX_PATHS );
		$filter    = new \RecursiveCallbackFilterIterator(
			$directory,
			function ( $current ) use ( $root, $prune ) {
				if ( ! $current->isDir() || $current->isLink() ) {
					return true;
				}

				if ( '.git' === $current->getFilename() ) {
					return false;
				}

				return ! ( $prune && $prune( (string) self::relative( $current->getPathname(), $root ) ) );
			}
		);
		$iterator  = new \RecursiveIteratorIterator( $filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD );

		try {
			foreach ( $iterator as $file ) {
				if ( ++$files > self::WALK_FILE_LIMIT || microtime( true ) > $deadline ) {
					return true;
				}

				if ( $file->isDir() ) {
					continue;
				}

				$path = $file->getPathname();

				if ( $file->isLink() ) {
					$real = realpath( $path );

					if ( false === $real || null === self::relative( $real, $root ) ) {
						continue;
					}
				}

				$on_file( $path, $file->getFilename() );
			}
		} catch ( \Exception $e ) {
			return true;
		}

		return false;
	}

	/**
	 * Extensions the baseline records, filterable.
	 *
	 * @return string[]
	 */
	public static function extensions() {
		$extensions = apply_filters( 'dxsf_proxy_file_watch_extensions', self::EXTENSIONS );

		return array_values( array_unique( array_map( 'strtolower', array_filter( (array) $extensions, 'is_string' ) ) ) );
	}

	/**
	 * Hash the code files under the site root, skipping excluded folders.
	 *
	 * @param string $root     Site root.
	 * @param array  $patterns Resolved exclusions.
	 * @return array{files:array,truncated:bool} files: relative path => array( sha1, size ).
	 */
	public static function hash_files( $root, $patterns ) {
		$extensions = array_flip( self::extensions() );
		$storage    = self::relative( self::storage_dir(), $root );
		$files      = array();

		$truncated = self::walk(
			$root,
			function ( $dir ) use ( $patterns, $storage ) {
				return $dir === $storage || null !== self::excluded( $dir . '/', $patterns, true );
			},
			function ( $file, $name ) use ( &$files, $extensions, $root ) {
				$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

				if ( ! isset( $extensions[ $extension ] ) && ! preg_match( self::PHP_NAME, $name ) ) {
					return;
				}

				$relative = self::relative( $file, $root );
				$hash     = @sha1_file( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable files are recorded without a hash.

				$files[ $relative ] = array( false === $hash ? '' : $hash, (int) @filesize( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
			}
		);

		return array(
			'files'     => $files,
			'truncated' => $truncated,
		);
	}

	/**
	 * Record the baseline of the code files as they are now.
	 *
	 * @return array|WP_Error Baseline summary.
	 */
	public static function record_baseline() {
		$root     = self::site_root();
		$patterns = self::resolve_patterns( self::exclusions(), $root );
		$hashed   = self::hash_files( $root, $patterns );
		$data     = wp_json_encode( $hashed['files'] );

		if ( false === $data ) {
			return new WP_Error( 'dxsf_baseline_encode', 'Could not encode the baseline.' );
		}

		$old  = self::baseline_meta();
		$meta = array(
			'recorded_at' => gmdate( 'c' ),
			'root'        => $root,
			'files'       => count( $hashed['files'] ),
			'truncated'   => $hashed['truncated'],
			'file'        => null,
		);

		$file = self::write_storage_file( $data );

		if ( $file ) {
			$meta['file'] = $file;
			delete_option( self::BASELINE_DATA_OPTION );
		} else {
			update_option( self::BASELINE_DATA_OPTION, $data, false );
		}

		if ( $old && ! empty( $old['file'] ) && $old['file'] !== $meta['file'] ) {
			wp_delete_file( self::storage_dir() . '/' . basename( $old['file'] ) );
		}

		update_option( self::BASELINE_OPTION, $meta, false );

		return self::baseline_summary();
	}

	/**
	 * The baseline facts, or null.
	 *
	 * @return array|null
	 */
	public static function baseline_meta() {
		$meta = get_option( self::BASELINE_OPTION, null );

		return is_array( $meta ) && isset( $meta['recorded_at'] ) ? $meta : null;
	}

	/**
	 * The baseline facts for the result, without the file name.
	 *
	 * @return array|null
	 */
	public static function baseline_summary() {
		$meta = self::baseline_meta();

		if ( ! $meta ) {
			return null;
		}

		return array(
			'recorded_at' => $meta['recorded_at'],
			'files'       => (int) $meta['files'],
			'truncated'   => ! empty( $meta['truncated'] ),
			'storage'     => empty( $meta['file'] ) ? 'option' : 'file',
		);
	}

	/**
	 * Load the baseline.
	 *
	 * @return array|WP_Error relative path => array( sha1, size ).
	 */
	public static function load_baseline() {
		$meta = self::baseline_meta();

		if ( ! $meta ) {
			return new WP_Error( 'dxsf_no_baseline', 'No git work tree found and no file baseline recorded. Record one with `wp dxsf files baseline` or on the DXSF Settings page.' );
		}

		if ( ! empty( $meta['file'] ) ) {
			$path = self::storage_dir() . '/' . basename( $meta['file'] );
			$data = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		} else {
			$data = get_option( self::BASELINE_DATA_OPTION, false );
		}

		$files = is_string( $data ) ? json_decode( $data, true ) : null;

		if ( ! is_array( $files ) ) {
			return new WP_Error( 'dxsf_baseline_missing', 'The file baseline is missing or unreadable. Record it again.' );
		}

		return $files;
	}

	/**
	 * Compare the code files with the baseline.
	 *
	 * @param string $root     Site root.
	 * @param array  $patterns Resolved exclusions.
	 * @return array{findings:array,truncated:bool}|WP_Error
	 */
	public static function baseline_compare( $root, $patterns ) {
		$baseline = self::load_baseline();

		if ( is_wp_error( $baseline ) ) {
			return $baseline;
		}

		$meta = self::baseline_meta();

		if ( isset( $meta['root'] ) && $meta['root'] !== $root ) {
			return new WP_Error( 'dxsf_baseline_root', 'The file baseline was recorded for another folder (' . $meta['root'] . '). Record it again.' );
		}

		$now      = self::hash_files( $root, $patterns );
		$findings = array();

		foreach ( $now['files'] as $path => $file ) {
			if ( ! isset( $baseline[ $path ] ) ) {
				$findings[] = array(
					'path'   => (string) $path,
					'status' => 'baseline_new',
				);
			} elseif ( $baseline[ $path ][0] !== $file[0] || (int) $baseline[ $path ][1] !== $file[1] ) {
				$findings[] = array(
					'path'   => (string) $path,
					'status' => 'baseline_modified',
				);
			}
		}

		// A partial walk cannot tell a deleted file from one it did not reach.
		if ( ! $now['truncated'] ) {
			foreach ( array_keys( $baseline ) as $path ) {
				if ( ! isset( $now['files'][ $path ] ) ) {
					$findings[] = array(
						'path'   => (string) $path,
						'status' => 'baseline_deleted',
					);
				}
			}
		}

		return array(
			'findings'  => $findings,
			'truncated' => $now['truncated'],
		);
	}

	/**
	 * Folder under uploads for the baseline file.
	 *
	 * @return string
	 */
	public static function storage_dir() {
		return self::uploads_dir() . '/' . self::STORAGE_DIR;
	}

	/**
	 * Write the baseline to a file with a random name under uploads, in a folder closed to web requests.
	 *
	 * No index.php: a PHP file there would be reported as php_in_uploads.
	 *
	 * @param string $data Contents.
	 * @return string|null File name, or null when it cannot be written.
	 */
	public static function write_storage_file( $data ) {
		$dir = self::storage_dir();

		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		$guards = array(
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'index.html' => '',
		);

		foreach ( $guards as $name => $contents ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- small local file.
			}
		}

		$name = 'baseline-' . wp_generate_password( 24, false ) . '.json';

		if ( false === file_put_contents( $dir . '/' . $name, $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- local file.
			return null;
		}

		return $name;
	}

	/**
	 * Remove the baseline and its folder, on uninstall.
	 */
	public static function delete_storage() {
		$dir = self::storage_dir();

		$files = array_merge( (array) glob( $dir . '/baseline-*.json' ), array( $dir . '/.htaccess', $dir . '/index.html' ) );

		foreach ( $files as $file ) {
			if ( is_string( $file ) && file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}

		if ( is_dir( $dir ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- own empty folder.
		}
	}

	/*
	 * Exclusions.
	 */

	/**
	 * Whether the default exclusions apply.
	 *
	 * @return bool
	 */
	public static function default_excludes_enabled() {
		if ( defined( 'DXSF_FILE_WATCH_DEFAULT_EXCLUDES' ) ) {
			return (bool) DXSF_FILE_WATCH_DEFAULT_EXCLUDES;
		}

		return '0' !== (string) get_option( 'dxsf_file_watch_default_excludes', '1' );
	}

	/**
	 * Split a list of patterns: one per line, # starts a comment line.
	 *
	 * @param string|array $value Lines, or an array of patterns.
	 * @return string[]
	 */
	public static function split_patterns( $value ) {
		$lines    = is_array( $value ) ? $value : preg_split( '/\r\n|\r|\n/', (string) $value );
		$patterns = array();

		foreach ( $lines as $line ) {
			$pattern = self::normalize_pattern( $line );

			if ( '' !== $pattern ) {
				$patterns[] = $pattern;
			}
		}

		return array_values( array_unique( $patterns ) );
	}

	/**
	 * Tidy a pattern: trimmed, no leading ./ or /, a trailing / meaning everything below.
	 *
	 * @param string $pattern Pattern.
	 * @return string '' for blanks and comments.
	 */
	public static function normalize_pattern( $pattern ) {
		$pattern = trim( preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $pattern ) );

		if ( '' === $pattern || '#' === $pattern[0] ) {
			return '';
		}

		$pattern = preg_replace( '#^(\./)+#', '', $pattern );
		$pattern = ltrim( $pattern, '/' );

		if ( '/' === substr( $pattern, -1 ) ) {
			$pattern .= '*';
		}

		return substr( $pattern, 0, 255 );
	}

	/**
	 * The exclusions in effect, with where each comes from: default, setting, constant or filter.
	 *
	 * @return array[] pattern, source.
	 */
	public static function exclusions() {
		$sources = array();

		if ( self::default_excludes_enabled() ) {
			foreach ( self::DEFAULT_EXCLUDES as $pattern ) {
				$sources[ $pattern ] = 'default';
			}
		}

		foreach ( self::split_patterns( get_option( 'dxsf_file_watch_exclusions', '' ) ) as $pattern ) {
			$sources[ $pattern ] = 'setting';
		}

		if ( defined( 'DXSF_FILE_WATCH_EXCLUDE' ) ) {
			foreach ( self::split_patterns( DXSF_FILE_WATCH_EXCLUDE ) as $pattern ) {
				$sources[ $pattern ] = 'constant';
			}
		}

		/**
		 * Filter the file watch exclusions.
		 *
		 * @since 3.2.0
		 * @param string[] $patterns Glob patterns, see File_Watch. {content} and {uploads} stand for those folders.
		 */
		$patterns = apply_filters( 'dxsf_proxy_file_watch_exclusions', array_keys( $sources ) );
		$list     = array();

		foreach ( self::split_patterns( (array) $patterns ) as $pattern ) {
			$list[] = array(
				'pattern' => $pattern,
				'source'  => isset( $sources[ $pattern ] ) ? $sources[ $pattern ] : 'filter',
			);
		}

		return $list;
	}

	/**
	 * Replace {content} and {uploads} with those folders relative to the base, dropping patterns for folders outside it.
	 *
	 * @param array  $exclusions exclusions() list.
	 * @param string $base       Folder the paths are relative to.
	 * @param array  $tokens     Token => absolute folder, defaults to wp-content and uploads.
	 * @return array[] pattern, source, original.
	 */
	public static function resolve_patterns( $exclusions, $base, $tokens = null ) {
		if ( null === $tokens ) {
			$tokens = array(
				'{content}' => WP_CONTENT_DIR,
				'{uploads}' => self::uploads_dir(),
			);
		}

		$relative = array();

		foreach ( $tokens as $token => $dir ) {
			$relative[ $token ] = self::relative( $dir, $base );
		}

		$resolved = array();

		foreach ( $exclusions as $item ) {
			$pattern = $item['pattern'];

			foreach ( $relative as $token => $dir ) {
				if ( false === strpos( $pattern, $token ) ) {
					continue;
				}

				if ( null === $dir ) {
					continue 2;
				}

				$pattern = str_replace( $token, $dir, $pattern );
			}

			$pattern = self::normalize_pattern( $pattern );

			if ( '' !== $pattern ) {
				$resolved[] = array(
					'pattern'  => $pattern,
					'source'   => $item['source'],
					'original' => $item['pattern'],
				);
			}
		}

		return $resolved;
	}

	/**
	 * The first pattern that excludes a path, or null.
	 *
	 * @param string $path      Relative path.
	 * @param array  $patterns  Resolved exclusions (pattern, source).
	 * @param bool   $is_folder Path is a folder with a trailing slash: only patterns ending in * may skip it whole.
	 * @return array|null
	 */
	public static function excluded( $path, $patterns, $is_folder = false ) {
		$name = basename( $path );

		foreach ( $patterns as $item ) {
			$pattern = $item['pattern'];

			if ( $is_folder ) {
				if ( '*' === substr( $pattern, -1 ) && self::glob_match( $pattern, $path ) ) {
					return $item;
				}
				continue;
			}

			if ( self::glob_match( $pattern, $path ) || ( false === strpos( $pattern, '/' ) && self::glob_match( $pattern, $name ) ) ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Glob match where * and ? also match "/".
	 *
	 * @param string $pattern Pattern.
	 * @param string $subject Path.
	 * @return bool
	 */
	public static function glob_match( $pattern, $subject ) {
		if ( function_exists( 'fnmatch' ) ) {
			return fnmatch( $pattern, $subject );
		}

		$regex = strtr(
			preg_quote( $pattern, '#' ),
			array(
				'\*' => '.*',
				'\?' => '.',
				'\[' => '[',
				'\]' => ']',
			)
		);

		return (bool) preg_match( '#^' . $regex . '$#s', $subject );
	}

	/*
	 * Alerts.
	 */

	/**
	 * Alert email addresses, from the setting and DXSF_FILE_WATCH_EMAILS.
	 *
	 * @return string[]
	 */
	public static function alert_emails() {
		$list = self::parse_emails( get_option( 'dxsf_file_watch_alert_emails', '' ) );

		if ( defined( 'DXSF_FILE_WATCH_EMAILS' ) ) {
			$list = array_merge( $list, self::parse_emails( DXSF_FILE_WATCH_EMAILS ) );
		}

		return array_values( array_unique( $list ) );
	}

	/**
	 * Valid addresses from a comma, space or newline separated list, or an array.
	 *
	 * @param string|array $value Addresses.
	 * @return string[]
	 */
	public static function parse_emails( $value ) {
		$parts = is_array( $value ) ? $value : preg_split( '/[\s,;]+/', (string) $value );
		$list  = array();

		foreach ( $parts as $part ) {
			$email = sanitize_email( (string) $part );

			if ( $email && is_email( $email ) ) {
				$list[] = $email;
			}
		}

		return array_values( array_unique( $list ) );
	}

	/**
	 * Slack incoming webhook URL, DXSF_FILE_WATCH_SLACK_WEBHOOK first.
	 *
	 * @return string '' when none is set or it is not a Slack URL.
	 */
	public static function slack_webhook() {
		$url = defined( 'DXSF_FILE_WATCH_SLACK_WEBHOOK' ) ? DXSF_FILE_WATCH_SLACK_WEBHOOK : get_option( 'dxsf_file_watch_slack_webhook', '' );

		return self::valid_webhook( $url ) ? (string) $url : '';
	}

	/**
	 * Whether a URL is a Slack incoming webhook: https://hooks.slack.com/..., no credentials or port.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function valid_webhook( $url ) {
		if ( ! is_string( $url ) || 0 !== strpos( $url, 'https://hooks.slack.com/' ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );

		return is_array( $parts ) && isset( $parts['host'] ) && 'hooks.slack.com' === $parts['host'] && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['port'] ) && ! preg_match( '/\s/', $url );
	}

	/**
	 * Alert on findings that were not there in the last check.
	 *
	 * @param array $result The result.
	 * @param array $fresh  New findings.
	 */
	public static function alert_new( $result, $fresh ) {
		$host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$lines   = array();
		$lines[] = sprintf( 'DXSF file watch: %d new file change(s) on %s', count( $fresh ), home_url() );
		$lines[] = 'Mode: ' . self::describe_mode( $result ) . '. Findings in total: ' . (int) $result['total'] . ( $result['truncated'] ? ' (check truncated)' : '' ) . '.';
		$lines[] = '';

		foreach ( array_slice( $fresh, 0, self::ALERT_LIMIT ) as $finding ) {
			$lines[] = '- [' . $finding['status'] . '] ' . $finding['path'] . ( isset( $finding['from'] ) ? ' (from ' . $finding['from'] . ')' : '' );
		}

		if ( count( $fresh ) > self::ALERT_LIMIT ) {
			$lines[] = sprintf( '...and %d more.', count( $fresh ) - self::ALERT_LIMIT );
		}

		$lines[] = '';
		$lines[] = 'Details: wp dxsf files, or DXSF Settings > File watch in the admin.';
		$lines[] = 'Expected changes? Add an exclusion pattern under DXSF Settings > File watch, or in DXSF_FILE_WATCH_EXCLUDE in wp-config.php.';

		self::send( sprintf( '[DXSF] File changes on %s', $host ), implode( "\n", $lines ) );
	}

	/**
	 * Alert once when the check starts failing after it worked.
	 *
	 * @param array $result The result.
	 */
	public static function alert_error( $result ) {
		$host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$lines   = array();
		$lines[] = sprintf( 'DXSF file watch stopped working on %s', home_url() );
		$lines[] = 'Error: ' . $result['error'];
		$lines[] = '';
		$lines[] = 'A deleted .git folder or baseline can mean tampering. Check: wp dxsf files';

		self::send( sprintf( '[DXSF] File watch failing on %s', $host ), implode( "\n", $lines ) );
	}

	/**
	 * Mode, branch and commit, for messages.
	 *
	 * @param array $result The result.
	 * @return string
	 */
	public static function describe_mode( $result ) {
		if ( 'git' === $result['mode'] ) {
			return 'git' . ( $result['branch'] ? ', branch ' . $result['branch'] : '' ) . ( $result['head'] ? ' at ' . substr( $result['head'], 0, 10 ) : '' );
		}

		if ( 'baseline' === $result['mode'] && ! empty( $result['baseline']['recorded_at'] ) ) {
			return 'baseline recorded ' . $result['baseline']['recorded_at'];
		}

		return (string) $result['mode'];
	}

	/**
	 * Send an alert by email and Slack.
	 *
	 * @param string $subject Subject.
	 * @param string $text    Plain text.
	 */
	public static function send( $subject, $text ) {
		$emails = self::alert_emails();

		if ( $emails ) {
			wp_mail( $emails, $subject, $text );
		}

		$webhook = self::slack_webhook();

		if ( $webhook ) {
			wp_remote_post(
				$webhook,
				array(
					'timeout' => 10,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( array( 'text' => str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text ) ) ),
				)
			);
		}

		/**
		 * Fires after a file watch alert, for other channels.
		 *
		 * @since 3.2.0
		 * @param string $subject Subject.
		 * @param string $text    Plain text.
		 */
		do_action( 'dxsf_proxy_file_watch_alert', $subject, $text );
	}
}
