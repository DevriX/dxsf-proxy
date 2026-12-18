<?php
/**
 * The settings page, shown to DevriX administrators only.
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
 * Admin class.
 */
class Admin {

	/**
	 * The ID of this plugin.
	 *
	 * @var string
	 */
	private $plugin_name;

	/**
	 * Settings page slug.
	 *
	 * @var string
	 */
	const PAGE = 'dxsf-settings';

	/**
	 * Initialize the class and set its properties.
	 *
	 * @param string $plugin_name The name of this plugin.
	 */
	public function __construct( $plugin_name ) {
		$this->plugin_name = $plugin_name;
	}

	/**
	 * Whether the current user may see the page: an administrator with a devrix.com address.
	 *
	 * @return bool
	 */
	public static function is_devrix_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$email = strtolower( (string) wp_get_current_user()->user_email );

		return '@devrix.com' === substr( $email, -11 );
	}

	/**
	 * Add the menu page.
	 */
	public function add_dxsf_menu_page() {
		if ( ! self::is_devrix_admin() ) {
			return;
		}

		add_menu_page(
			__( 'DXSF Settings', 'dxsf-proxy' ),
			__( 'DXSF Settings', 'dxsf-proxy' ),
			'manage_options',
			self::PAGE,
			array( $this, 'create_dxsf_settings_page' )
		);
	}

	/**
	 * Register the monitoring settings saved through options.php.
	 */
	public function register_dxsf_settings() {
		// Unregistered for everyone else, so options.php refuses the group: a site admin without a
		// devrix.com address can neither see nor post these settings.
		if ( ! self::is_devrix_admin() ) {
			return;
		}

		add_settings_section( 'dxsf-settings-section', __( 'Monitoring', 'dxsf-proxy' ), '__return_false', 'dxsf-settings-section' );

		register_setting( 'dxsf-settings-group', 'dxsf_error_log_file', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'dxsf-settings-group', 'dxsf_date_format', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'dxsf-settings-group', 'dxsf_remote_address', array( 'sanitize_callback' => array( $this, 'sanitize_ip' ) ) );
		register_setting( 'dxsf-settings-group', 'dxsf_email_extensions', array( 'sanitize_callback' => 'sanitize_text_field' ) );

		add_settings_field( 'dxsf_error_log_file', __( 'Path to the error log file', 'dxsf-proxy' ), array( $this, 'render_dxsf_error_log_file_field' ), 'dxsf-settings-section', 'dxsf-settings-section' );
		add_settings_field( 'dxsf_date_format', __( 'Log date format', 'dxsf-proxy' ), array( $this, 'render_dxsf_date_format_field' ), 'dxsf-settings-section', 'dxsf-settings-section' );
		add_settings_field( 'dxsf_email_extensions', __( 'Email extensions', 'dxsf-proxy' ), array( $this, 'render_dxsf_email_extensions_field' ), 'dxsf-settings-section', 'dxsf-settings-section' );
		add_settings_field( 'dxsf_remote_address', __( 'Legacy server address', 'dxsf-proxy' ), array( $this, 'render_dxsf_remote_address_field' ), 'dxsf-settings-section', 'dxsf-settings-section' );

		add_settings_section( 'dxsf-file-watch-section', __( 'File watch settings', 'dxsf-proxy' ), '__return_false', 'dxsf-file-watch-section' );

		register_setting( 'dxsf-file-watch-group', 'dxsf_file_watch_exclusions', array( 'sanitize_callback' => array( $this, 'sanitize_exclusions' ) ) );
		register_setting( 'dxsf-file-watch-group', 'dxsf_file_watch_default_excludes', array( 'sanitize_callback' => array( $this, 'sanitize_checkbox' ) ) );
		register_setting( 'dxsf-file-watch-group', 'dxsf_file_watch_alert_emails', array( 'sanitize_callback' => array( $this, 'sanitize_emails' ) ) );
		register_setting( 'dxsf-file-watch-group', 'dxsf_file_watch_slack_webhook', array( 'sanitize_callback' => array( $this, 'sanitize_slack_webhook' ) ) );

		add_settings_field( 'dxsf_file_watch_exclusions', __( 'Exclusions', 'dxsf-proxy' ), array( $this, 'render_file_watch_exclusions_field' ), 'dxsf-file-watch-section', 'dxsf-file-watch-section' );
		add_settings_field( 'dxsf_file_watch_default_excludes', __( 'Default exclusions', 'dxsf-proxy' ), array( $this, 'render_file_watch_default_excludes_field' ), 'dxsf-file-watch-section', 'dxsf-file-watch-section' );
		add_settings_field( 'dxsf_file_watch_alert_emails', __( 'Alert emails', 'dxsf-proxy' ), array( $this, 'render_file_watch_alert_emails_field' ), 'dxsf-file-watch-section', 'dxsf-file-watch-section' );
		add_settings_field( 'dxsf_file_watch_slack_webhook', __( 'Slack webhook URL', 'dxsf-proxy' ), array( $this, 'render_file_watch_slack_webhook_field' ), 'dxsf-file-watch-section', 'dxsf-file-watch-section' );
	}

	/**
	 * Keep the exclusion patterns, one per line.
	 *
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function sanitize_exclusions( $value ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $value );
		$keep  = array();

		foreach ( array_slice( $lines, 0, 500 ) as $line ) {
			$line = trim( preg_replace( '/[\x00-\x1F\x7F]/', '', wp_strip_all_tags( (string) $line ) ) );

			if ( '' !== $line ) {
				$keep[] = substr( $line, 0, 255 );
			}
		}

		return implode( "\n", $keep );
	}

	/**
	 * A checkbox as '1' or '0'.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_checkbox( $value ) {
		return empty( $value ) ? '0' : '1';
	}

	/**
	 * Keep the valid email addresses, comma separated.
	 *
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function sanitize_emails( $value ) {
		return implode( ', ', File_Watch::parse_emails( (string) $value ) );
	}

	/**
	 * Keep a Slack incoming webhook URL. Empty keeps the saved one; the remove box clears it.
	 *
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function sanitize_slack_webhook( $value ) {
		$saved = (string) get_option( 'dxsf_file_watch_slack_webhook', '' );

		// options.php checked the nonce of the settings group.
		if ( ! empty( $_POST['dxsf_file_watch_slack_webhook_remove'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verified the nonce.
			return '';
		}

		$value = trim( (string) $value );

		if ( '' === $value ) {
			return $saved;
		}

		if ( File_Watch::valid_webhook( $value ) ) {
			return esc_url_raw( $value, array( 'https' ) );
		}

		add_settings_error( 'dxsf_file_watch_slack_webhook', 'dxsf_slack_webhook', __( 'The Slack webhook URL must start with https://hooks.slack.com/. The saved one is kept.', 'dxsf-proxy' ) );

		return $saved;
	}

	/**
	 * Keep a valid IP address or nothing.
	 *
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function sanitize_ip( $value ) {
		$value = trim( (string) $value );

		return filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}

	/**
	 * Save the connection, from the form on the settings page.
	 */
	public function save_connection() {
		if ( ! self::is_devrix_admin() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dxsf-proxy' ), 403 );
		}

		check_admin_referer( 'dxsf_connection' );

		Settings::save_connection(
			isset( $_POST['dxsf_core_url'] ) ? wp_unslash( $_POST['dxsf_core_url'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in Settings.
			isset( $_POST['dxsf_site_id'] ) ? wp_unslash( $_POST['dxsf_site_id'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in Settings.
			isset( $_POST['dxsf_site_key'] ) ? wp_unslash( $_POST['dxsf_site_key'] ) : '' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in Settings.
		);

		Client::schedule();

		// admin-post.php does not build the menu, so menu_page_url() is empty here.
		wp_safe_redirect( add_query_arg( 'dxsf-saved', '1', admin_url( 'admin.php?page=' . self::PAGE ) ) );
		exit;
	}

	/**
	 * Push the inventory now, from the settings page.
	 */
	public function push_now() {
		if ( ! self::is_devrix_admin() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dxsf-proxy' ), 403 );
		}

		check_admin_referer( 'dxsf_push_now' );

		Client::push( 'manual' );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Run the file watch now, from the settings page.
	 */
	public function file_watch_run() {
		if ( ! self::is_devrix_admin() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dxsf-proxy' ), 403 );
		}

		check_admin_referer( 'dxsf_file_watch_run' );

		File_Watch::run( true );

		wp_safe_redirect( add_query_arg( 'dxsf-file-watch', 'checked', admin_url( 'admin.php?page=' . self::PAGE ) ) . '#dxsf-file-watch' );
		exit;
	}

	/**
	 * Record the file baseline, from the settings page.
	 */
	public function file_watch_baseline() {
		if ( ! self::is_devrix_admin() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dxsf-proxy' ), 403 );
		}

		check_admin_referer( 'dxsf_file_watch_baseline' );

		$summary = File_Watch::record_baseline();
		$status  = is_wp_error( $summary ) ? 'baseline-failed' : 'baseline';

		if ( ! is_wp_error( $summary ) ) {
			File_Watch::run( false );
		}

		wp_safe_redirect( add_query_arg( 'dxsf-file-watch', $status, admin_url( 'admin.php?page=' . self::PAGE ) ) . '#dxsf-file-watch' );
		exit;
	}

	/**
	 * Notices for DevriX administrators: a revoked site, an outdated proxy, a failing push.
	 */
	public function admin_notices() {
		if ( ! self::is_devrix_admin() ) {
			return;
		}

		if ( 'revoked' === Settings::status() ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html__( 'DXSF Proxy: this site is disconnected from the Stability Framework. Enter a new site key to reconnect.', 'dxsf-proxy' )
			);
			return;
		}

		$min = get_option( 'dxsf_min_version', '' );

		if ( $min && version_compare( DXSF_PROXY_VERSION, $min, '<' ) ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				/* translators: %s: minimum proxy version. */
				esc_html( sprintf( __( 'DXSF Proxy: the Stability Framework needs proxy version %s or newer. Update the plugin.', 'dxsf-proxy' ), $min ) )
			);
		}

		$watch = File_Watch::last_result();

		if ( $watch && ! empty( $watch['total'] ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				/* translators: %d: number of files. */
				esc_html( sprintf( _n( 'DXSF Proxy: %d file differs from git or the baseline.', 'DXSF Proxy: %d files differ from git or the baseline.', (int) $watch['total'], 'dxsf-proxy' ), (int) $watch['total'] ) ),
				esc_url( admin_url( 'admin.php?page=' . self::PAGE ) . '#dxsf-file-watch' ),
				esc_html__( 'Review', 'dxsf-proxy' )
			);
		}
	}

	/**
	 * Render the settings page.
	 */
	public function create_dxsf_settings_page() {
		if ( ! self::is_devrix_admin() ) {
			return;
		}

		$last = Settings::last_push();
		$next = wp_next_scheduled( Client::HOOK );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php if ( isset( $_GET['dxsf-saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Connection saved.', 'dxsf-proxy' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Connection', 'dxsf-proxy' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="dxsf_save_connection">
				<?php wp_nonce_field( 'dxsf_connection' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dxsf_core_url"><?php esc_html_e( 'Core URL', 'dxsf-proxy' ); ?></label></th>
						<td><?php $this->connection_field( 'core_url', 'url', Settings::core_url() ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="dxsf_site_id"><?php esc_html_e( 'Site ID', 'dxsf-proxy' ); ?></label></th>
						<td><?php $this->connection_field( 'site_id', 'text', Settings::site_id() ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="dxsf_site_key"><?php esc_html_e( 'Site key', 'dxsf-proxy' ); ?></label></th>
						<td><?php $this->connection_field( 'site_key', 'password', '' ); ?>
							<p class="description">
								<?php
								echo esc_html(
									'' === Settings::site_key()
										? __( 'Not set. Copy it from the site page in the Stability Framework dashboard.', 'dxsf-proxy' )
										: __( 'Saved. Leave empty to keep it, paste a new one to replace it.', 'dxsf-proxy' )
								);
								?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save connection', 'dxsf-proxy' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Status', 'dxsf-proxy' ); ?></h2>
			<table class="widefat striped" style="max-width: 720px">
				<tbody>
					<tr><td><?php esc_html_e( 'Proxy version', 'dxsf-proxy' ); ?></td><td><?php echo esc_html( DXSF_PROXY_VERSION ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Site status', 'dxsf-proxy' ); ?></td><td><?php echo esc_html( Settings::connected() ? Settings::status() : __( 'not connected', 'dxsf-proxy' ) ); ?></td></tr>
					<tr>
						<td><?php esc_html_e( 'Last push', 'dxsf-proxy' ); ?></td>
						<td>
							<?php
							if ( $last['time'] ) {
								echo esc_html( wp_date( 'Y-m-d H:i', $last['time'] ) . ', ' . ( $last['ok'] ? __( 'ok', 'dxsf-proxy' ) : __( 'failed', 'dxsf-proxy' ) ) . ': ' . $last['message'] );
							} else {
								esc_html_e( 'never', 'dxsf-proxy' );
							}
							?>
						</td>
					</tr>
					<tr><td><?php esc_html_e( 'Next push', 'dxsf-proxy' ); ?></td><td><?php echo esc_html( $next ? wp_date( 'Y-m-d H:i', $next ) : __( 'not scheduled', 'dxsf-proxy' ) ); ?></td></tr>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="dxsf_push_now">
				<?php wp_nonce_field( 'dxsf_push_now' ); ?>
				<?php submit_button( __( 'Send inventory now', 'dxsf-proxy' ), 'secondary', 'submit', true, Settings::connected() ? array() : array( 'disabled' => 'disabled' ) ); ?>
			</form>

			<form method="post" action="options.php">
				<?php settings_fields( 'dxsf-settings-group' ); ?>
				<?php do_settings_sections( 'dxsf-settings-section' ); ?>
				<?php submit_button(); ?>
			</form>

			<hr>
			<?php $this->render_file_watch(); ?>

			<hr>
			<?php $this->render_error_log(); ?>
		</div>
		<?php
	}

	/**
	 * One connection input, read-only when wp-config.php sets the value.
	 *
	 * @param string $name  core_url, site_id or site_key.
	 * @param string $type  Input type.
	 * @param string $value Current value, never the key.
	 */
	private function connection_field( $name, $type, $value ) {
		if ( Settings::locked( $name ) ) {
			printf(
				'<code>%s</code> <span class="description">%s</span>',
				esc_html( 'site_key' === $name ? '********' : $value ),
				/* translators: %s: constant name. */
				esc_html( sprintf( __( 'Set by %s in wp-config.php.', 'dxsf-proxy' ), 'DXSF_' . strtoupper( $name ) ) )
			);
			return;
		}

		printf(
			'<input type="%1$s" id="dxsf_%2$s" name="dxsf_%2$s" value="%3$s" class="regular-text" autocomplete="off">',
			esc_attr( $type ),
			esc_attr( $name ),
			esc_attr( $value )
		);
	}

	/**
	 * The error log viewer, read directly from the file.
	 */
	private function render_error_log() {
		echo '<h2>' . esc_html__( 'Debug log', 'dxsf-proxy' ) . '</h2>';

		if ( empty( get_option( 'dxsf_error_log_file' ) ) ) {
			echo '<p>' . esc_html__( 'There is no error log file path set.', 'dxsf-proxy' ) . '</p>';
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		$date = isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '';
		$date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : gmdate( 'Y-m-d' );
		$log  = Handlers\Error_Log::read( $date );
		?>
		<form method="get" action="">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
			<label for="dxsf-date"><?php esc_html_e( 'Show error log starting from:', 'dxsf-proxy' ); ?></label>
			<input type="date" id="dxsf-date" name="date" value="<?php echo esc_attr( $date ); ?>">
			<input type="submit" class="button" value="<?php esc_attr_e( 'Show', 'dxsf-proxy' ); ?>">
		</form>
		<?php
		if ( is_wp_error( $log ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $log->get_error_message() ) . '</p></div>';
			return;
		}

		if ( '' === trim( $log ) ) {
			echo '<p>' . esc_html__( 'There is no error log for this date.', 'dxsf-proxy' ) . '</p>';
			return;
		}

		$levels = array(
			'PHP Fatal error'   => 'red',
			'PHP Parse error'   => 'red',
			'PHP Unknown error' => 'red',
			'PHP Warning'       => 'orange',
			'PHP Notice'        => 'blue',
			'PHP Deprecated'    => 'purple',
		);

		$html   = esc_html( $log );
		$counts = array();

		foreach ( $levels as $label => $color ) {
			$counts[ $label ] = substr_count( $log, $label );
			$html             = str_replace( esc_html( $label ), '<span style="color: ' . esc_attr( $color ) . '">' . esc_html( $label ) . '</span>', $html );
		}

		echo '<p>';
		foreach ( $counts as $label => $count ) {
			echo '<span style="margin-right: 12px"><strong>' . esc_html( str_replace( 'PHP ', '', $label ) ) . '</strong>: ' . absint( $count ) . '</span>';
		}
		echo '</p>';

		// $html is escaped above; only the level spans are added.
		echo '<pre style="height: 500px; overflow: auto; border: 1px solid #ccc; padding: 10px; background: #fff; white-space: pre-wrap">' . $html . '</pre>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * The file watch section: status, findings, buttons and settings.
	 */
	private function render_file_watch() {
		$result = File_Watch::last_result();
		$next   = wp_next_scheduled( File_Watch::HOOK );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$notice = isset( $_GET['dxsf-file-watch'] ) ? sanitize_key( wp_unslash( $_GET['dxsf-file-watch'] ) ) : '';
		$notes  = array(
			'checked'         => array( 'success', __( 'File check done.', 'dxsf-proxy' ) ),
			'baseline'        => array( 'success', __( 'Baseline recorded.', 'dxsf-proxy' ) ),
			'baseline-failed' => array( 'error', __( 'The baseline could not be recorded.', 'dxsf-proxy' ) ),
		);
		?>
		<h2 id="dxsf-file-watch"><?php esc_html_e( 'File watch', 'dxsf-proxy' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Hourly check for files that differ from the site\'s git (git status), or from the recorded baseline where there is no git, and for PHP files under uploads. New findings are alerted once and pushed to the core.', 'dxsf-proxy' ); ?></p>

		<?php if ( isset( $notes[ $notice ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notes[ $notice ][0] ); ?> inline"><p><?php echo esc_html( $notes[ $notice ][1] ); ?></p></div>
		<?php endif; ?>

		<?php if ( File_Watch::disabled() ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'DXSF_FILE_WATCH_DISABLED in wp-config.php turns the file watch off.', 'dxsf-proxy' ); ?></p></div>
		<?php endif; ?>

		<table class="widefat striped" style="max-width: 720px">
			<tbody>
				<tr><td><?php esc_html_e( 'Mode', 'dxsf-proxy' ); ?></td><td><?php echo esc_html( $result ? File_Watch::describe_mode( $result ) : __( 'never checked', 'dxsf-proxy' ) ); ?></td></tr>
				<?php if ( $result && $result['base'] ) : ?>
					<tr><td><?php esc_html_e( 'Paths relative to', 'dxsf-proxy' ); ?></td><td><code><?php echo esc_html( $result['base'] ); ?></code></td></tr>
				<?php endif; ?>
				<tr><td><?php esc_html_e( 'Last check', 'dxsf-proxy' ); ?></td><td><?php echo esc_html( $result ? wp_date( 'Y-m-d H:i', (int) $result['checked_ts'] ) : __( 'never', 'dxsf-proxy' ) ); ?></td></tr>
				<tr><td><?php esc_html_e( 'Next check', 'dxsf-proxy' ); ?></td><td><?php echo esc_html( $next ? wp_date( 'Y-m-d H:i', $next ) : __( 'not scheduled', 'dxsf-proxy' ) ); ?></td></tr>
				<?php if ( $result ) : ?>
					<tr>
						<td><?php esc_html_e( 'Findings', 'dxsf-proxy' ); ?></td>
						<td>
							<?php
							$counts = array();
							foreach ( (array) $result['counts'] as $status => $count ) {
								$counts[] = $count . ' ' . $status;
							}
							/* translators: 1: findings, 2: counts by status, 3: excluded files. */
							echo esc_html( sprintf( __( '%1$d (%2$s), %3$d excluded', 'dxsf-proxy' ), (int) $result['total'], $counts ? implode( ', ', $counts ) : '-', (int) $result['excluded'] ) . ( $result['truncated'] ? ', ' . __( 'truncated', 'dxsf-proxy' ) : '' ) );
							?>
						</td>
					</tr>
					<?php if ( ! empty( $result['error'] ) ) : ?>
						<tr><td><?php esc_html_e( 'Error', 'dxsf-proxy' ); ?></td><td><?php echo esc_html( $result['error'] ); ?></td></tr>
					<?php elseif ( ! empty( $result['git_error'] ) && 'git' !== $result['mode'] ) : ?>
						<tr><td><?php esc_html_e( 'Git', 'dxsf-proxy' ); ?></td><td><?php echo esc_html( $result['git_error'] ); ?></td></tr>
					<?php endif; ?>
				<?php endif; ?>
				<?php $baseline = File_Watch::baseline_summary(); ?>
				<tr>
					<td><?php esc_html_e( 'Baseline', 'dxsf-proxy' ); ?></td>
					<td>
						<?php
						echo esc_html(
							$baseline
								/* translators: 1: date, 2: number of files. */
								? sprintf( __( 'recorded %1$s, %2$d files', 'dxsf-proxy' ), $baseline['recorded_at'], $baseline['files'] )
								: __( 'none (only needed without git)', 'dxsf-proxy' )
						);
						?>
					</td>
				</tr>
			</tbody>
		</table>

		<div style="display: flex; gap: 8px">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="dxsf_file_watch_run">
				<?php wp_nonce_field( 'dxsf_file_watch_run' ); ?>
				<?php submit_button( __( 'Run check now', 'dxsf-proxy' ), 'secondary', 'submit', true, File_Watch::disabled() ? array( 'disabled' => 'disabled' ) : array() ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="dxsf_file_watch_baseline">
				<?php wp_nonce_field( 'dxsf_file_watch_baseline' ); ?>
				<?php submit_button( __( 'Record baseline', 'dxsf-proxy' ), 'secondary', 'submit', true, array( 'onclick' => "return confirm('" . esc_js( __( 'Record the current files as the trusted baseline? Only do this on a clean site.', 'dxsf-proxy' ) ) . "');" ) ); ?>
			</form>
		</div>

		<?php if ( $result && $result['findings'] ) : ?>
			<div style="max-height: 400px; overflow: auto; max-width: 960px">
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Status', 'dxsf-proxy' ); ?></th><th><?php esc_html_e( 'Path', 'dxsf-proxy' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $result['findings'] as $finding ) : ?>
							<tr>
								<td><?php echo esc_html( $finding['status'] ); ?></td>
								<td>
									<code><?php echo esc_html( $finding['path'] ); ?></code>
									<?php if ( isset( $finding['from'] ) ) : ?>
										<?php /* translators: %s: old path. */ ?>
										<span class="description"><?php echo esc_html( sprintf( __( 'from %s', 'dxsf-proxy' ), $finding['from'] ) ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php if ( $result['total'] > count( $result['findings'] ) ) : ?>
				<?php /* translators: 1: listed, 2: total. */ ?>
				<p class="description"><?php echo esc_html( sprintf( __( 'First %1$d of %2$d listed. Run wp dxsf files --format=json for the stored list.', 'dxsf-proxy' ), count( $result['findings'] ), (int) $result['total'] ) ); ?></p>
			<?php endif; ?>
		<?php endif; ?>

		<form method="post" action="options.php">
			<?php settings_fields( 'dxsf-file-watch-group' ); ?>
			<?php do_settings_sections( 'dxsf-file-watch-section' ); ?>
			<?php submit_button( __( 'Save file watch settings', 'dxsf-proxy' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Render the exclusions field, with the patterns from wp-config.php, the filter and the defaults below it.
	 */
	public function render_file_watch_exclusions_field() {
		$value = (string) get_option( 'dxsf_file_watch_exclusions', '' );
		$other = array();

		foreach ( File_Watch::exclusions() as $item ) {
			if ( 'setting' !== $item['source'] ) {
				$other[] = $item['pattern'] . '  (' . $item['source'] . ')';
			}
		}
		?>
		<textarea name="dxsf_file_watch_exclusions" rows="8" class="large-text code" spellcheck="false"><?php echo esc_textarea( $value ); ?></textarea>
		<p class="description"><?php esc_html_e( 'One glob pattern per line, matched against the paths listed above. * also matches /, so dir/* covers every subfolder; a pattern without a slash also matches the file name in any folder; a trailing / means everything below. {content} and {uploads} stand for those folders. Lines starting with # are comments.', 'dxsf-proxy' ); ?></p>
		<p class="description"><?php esc_html_e( 'PHP files under uploads are reported even when the default exclusions cover uploads; only a pattern here, in DXSF_FILE_WATCH_EXCLUDE or from the filter silences them.', 'dxsf-proxy' ); ?></p>
		<?php if ( $other ) : ?>
			<p class="description"><?php esc_html_e( 'Also in effect:', 'dxsf-proxy' ); ?></p>
			<pre style="max-width: 720px; white-space: pre-wrap"><?php echo esc_html( implode( "\n", $other ) ); ?></pre>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the default exclusions checkbox.
	 */
	public function render_file_watch_default_excludes_field() {
		$locked = defined( 'DXSF_FILE_WATCH_DEFAULT_EXCLUDES' );
		?>
		<label>
			<input type="checkbox" name="dxsf_file_watch_default_excludes" value="1" <?php checked( File_Watch::default_excludes_enabled() ); ?> <?php disabled( $locked ); ?>>
			<?php esc_html_e( 'Skip caches, logs, uploads and the other folders that change on a healthy site', 'dxsf-proxy' ); ?>
		</label>
		<?php if ( $locked ) : ?>
			<input type="hidden" name="dxsf_file_watch_default_excludes" value="<?php echo esc_attr( get_option( 'dxsf_file_watch_default_excludes', '1' ) ); ?>">
			<p class="description"><?php esc_html_e( 'Set by DXSF_FILE_WATCH_DEFAULT_EXCLUDES in wp-config.php.', 'dxsf-proxy' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the alert emails field.
	 */
	public function render_file_watch_alert_emails_field() {
		?>
		<input type="text" name="dxsf_file_watch_alert_emails" value="<?php echo esc_attr( get_option( 'dxsf_file_watch_alert_emails', '' ) ); ?>" class="large-text">
		<p class="description"><?php esc_html_e( 'Comma separated. Addresses in DXSF_FILE_WATCH_EMAILS in wp-config.php get the alerts too.', 'dxsf-proxy' ); ?></p>
		<?php
	}

	/**
	 * Render the Slack webhook field. The saved URL is a secret and is not printed.
	 */
	public function render_file_watch_slack_webhook_field() {
		if ( defined( 'DXSF_FILE_WATCH_SLACK_WEBHOOK' ) ) {
			echo '<p class="description">' . esc_html__( 'Set by DXSF_FILE_WATCH_SLACK_WEBHOOK in wp-config.php.', 'dxsf-proxy' ) . '</p>';
			return;
		}

		$saved = '' !== (string) get_option( 'dxsf_file_watch_slack_webhook', '' );
		?>
		<input type="password" name="dxsf_file_watch_slack_webhook" value="" class="large-text" autocomplete="off" placeholder="https://hooks.slack.com/services/...">
		<p class="description">
			<?php
			echo esc_html(
				$saved
					? __( 'Saved. Leave empty to keep it, paste a new one to replace it.', 'dxsf-proxy' )
					: __( 'Optional. A Slack incoming webhook URL, https://hooks.slack.com/ only.', 'dxsf-proxy' )
			);
			?>
		</p>
		<?php if ( $saved ) : ?>
			<label><input type="checkbox" name="dxsf_file_watch_slack_webhook_remove" value="1"> <?php esc_html_e( 'Remove the saved webhook', 'dxsf-proxy' ); ?></label>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the error log path field.
	 */
	public function render_dxsf_error_log_file_field() {
		$error_log_file = get_option( 'dxsf_error_log_file' );
		?>
		<?php if ( ! empty( $error_log_file ) && ! Handlers\Error_Log::exists( $error_log_file ) ) : ?>
			<div class="notice notice-error inline"><p><?php esc_html_e( 'The error log file does not exist or is not readable.', 'dxsf-proxy' ); ?></p></div>
		<?php endif; ?>
		<input type="text" name="dxsf_error_log_file" value="<?php echo esc_attr( $error_log_file ); ?>" class="large-text"/>
		<p class="description"><?php esc_html_e( 'An absolute path, or a full URL including https://.', 'dxsf-proxy' ); ?></p>
		<p class="description">
			<?php
			/* translators: %s: path to debug.log. */
			echo esc_html( sprintf( __( 'Your local debug.log is here: %s', 'dxsf-proxy' ), WP_CONTENT_DIR . '/debug.log' ) );
			?>
		</p>
		<?php
	}

	/**
	 * Render the date format field.
	 */
	public function render_dxsf_date_format_field() {
		$date_format = get_option( 'dxsf_date_format', '[d-M-Y' );
		?>
		<input type="text" name="dxsf_date_format" value="<?php echo esc_attr( $date_format ); ?>" class="regular-text"/>
		<p class="description"><?php esc_html_e( 'The date format the log lines start with. [d-M-Y is the default.', 'dxsf-proxy' ); ?></p>
		<?php
	}

	/**
	 * Render the email extensions field.
	 */
	public function render_dxsf_email_extensions_field() {
		$email_extensions = get_option( 'dxsf_email_extensions' );
		?>
		<input type="text" name="dxsf_email_extensions" value="<?php echo esc_attr( $email_extensions ); ?>" class="regular-text"/>
		<p class="description"><?php esc_html_e( 'Email domains of the users to report, comma separated, e.g. devrix.com.', 'dxsf-proxy' ); ?></p>
		<?php
	}

	/**
	 * Render the legacy server address field.
	 */
	public function render_dxsf_remote_address_field() {
		$remote_address = get_option( 'dxsf_remote_address' );
		?>
		<input type="text" name="dxsf_remote_address" value="<?php echo esc_attr( $remote_address ); ?>" class="regular-text"/>
		<p class="description"><?php esc_html_e( 'IP address of the 2.x Stability Framework server. Clear it once the site is connected to the new core.', 'dxsf-proxy' ); ?></p>
		<?php if ( defined( 'DXSF_REMOTE' ) ) : ?>
			<p class="description"><?php esc_html_e( 'DXSF_REMOTE in wp-config.php overrides this field.', 'dxsf-proxy' ); ?></p>
		<?php endif; ?>
		<?php
	}
}
