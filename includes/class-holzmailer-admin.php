<?php
/**
 * Admin settings page: SMTP accounts, test email and event log.
 *
 * All state-changing requests are POST-only, protected by a capability check
 * and an action-specific nonce, and follow the Post/Redirect/Get pattern.
 *
 * @package HolzMailer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class HolzMailer_Admin {

	const PAGE_SLUG       = 'holzmailer';
	const TEST_RATE_LIMIT = 5; // Test emails per user and minute.

	/** @var string Hook suffix of the settings page. */
	private static $hook = '';

	/** Register hooks. */
	public static function init() {
		if ( HolzMailer_Settings::is_network_mode() ) {
			add_action( 'network_admin_menu', array( __CLASS__, 'register_menu' ) );
			add_filter( 'network_admin_plugin_action_links_' . plugin_basename( HOLZMAILER_FILE ), array( __CLASS__, 'action_links' ) );
		} else {
			add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( HOLZMAILER_FILE ), array( __CLASS__, 'action_links' ) );
		}
	}

	/** @return string Required capability. */
	public static function capability() {
		$default = HolzMailer_Settings::is_network_mode() ? 'manage_network_options' : 'manage_options';
		/**
		 * Filters the capability required to manage the SMTP settings.
		 *
		 * @param string $capability Capability.
		 */
		return (string) apply_filters( 'holzmailer_capability', $default );
	}

	/** @return string URL of the settings page. */
	public static function page_url() {
		return HolzMailer_Settings::is_network_mode()
			? network_admin_url( 'settings.php?page=' . self::PAGE_SLUG )
			: admin_url( 'options-general.php?page=' . self::PAGE_SLUG );
	}

	/** Add the menu entry (replaces the former "SMTP Test" page). */
	public static function register_menu() {
		$title = __( 'HolzMailer – SMTP Settings', 'holzmailer' );
		$menu  = __( 'HolzMailer', 'holzmailer' );
		if ( HolzMailer_Settings::is_network_mode() ) {
			self::$hook = (string) add_submenu_page( 'settings.php', $title, $menu, self::capability(), self::PAGE_SLUG, array( __CLASS__, 'render_page' ) );
		} else {
			self::$hook = (string) add_options_page( $title, $menu, self::capability(), self::PAGE_SLUG, array( __CLASS__, 'render_page' ) );
		}
		if ( '' !== self::$hook ) {
			add_action( 'load-' . self::$hook, array( __CLASS__, 'handle_post' ) );
		}
	}

	/**
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		if ( current_user_can( self::capability() ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'holzmailer' ) . '</a>' );
		}
		return $links;
	}

	/* ------------------------------------------------------------------ *
	 * Request handling
	 * ------------------------------------------------------------------ */

	/** Actions of the settings page; each form carries its own nonce field "holzmailer_nonce_{action}". */
	const ACTIONS = array( 'save', 'test', 'conntest', 'import', 'clear_log' );

	/** Process POST requests before any output (PRG). */
	public static function handle_post() {
		// Send security headers for the settings page.
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'Referrer-Policy: same-origin' );

		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}

		// The action is identified by its nonce field, which is verified right here
		// (and again by the handler, which is the only place reading further form data).
		$action  = '';
		$present = false;
		foreach ( self::ACTIONS as $candidate ) {
			$field = 'holzmailer_nonce_' . $candidate;
			if ( isset( $_POST[ $field ] ) ) {
				$present = true;
				if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ), 'holzmailer_' . $candidate ) ) {
					$action = $candidate;
					break;
				}
			}
		}
		if ( '' === $action ) {
			if ( $present ) {
				wp_nonce_ays( '' ); // Invalid or expired nonce.
			}
			return;
		}
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'holzmailer' ), 403 );
		}

		switch ( $action ) {
			case 'save':
				self::handle_save();
				break;
			case 'test':
				self::handle_test();
				break;
			case 'conntest':
				self::handle_connection_test();
				break;
			case 'import':
				self::handle_import();
				break;
			case 'clear_log':
				self::handle_clear_log();
				break;
		}

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Verify the nonce of an action (dies with "link expired" on failure).
	 *
	 * @param string $action Action.
	 */
	private static function verify_nonce( $action ) {
		check_admin_referer( 'holzmailer_' . $action, 'holzmailer_nonce_' . $action );
	}

	/** Clear the event log. */
	private static function handle_clear_log() {
		self::verify_nonce( 'clear_log' );
		HolzMailer_Settings::clear_log();
		/* translators: 1: user login, 2: user ID */
		self::audit( __( 'Log cleared by user "%1$s" (ID %2$d).', 'holzmailer' ) );
		self::add_notice( 'success', __( 'The log has been cleared.', 'holzmailer' ) );
	}

	/** Save both accounts. */
	private static function handle_save() {
		check_admin_referer( 'holzmailer_save', 'holzmailer_nonce_save' );
		// Each value is validated individually in sanitize_account() / sanitize_notify().
		$input = isset( $_POST['holzmailer'] ) && is_array( $_POST['holzmailer'] ) ? map_deep( wp_unslash( $_POST['holzmailer'] ), array( __CLASS__, 'to_string' ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated per field (host, port, email, ...) in sanitize_account(); passwords must not be altered.
		$raw   = HolzMailer_Settings::get_raw();
		$new   = $raw;

		$errors = array();
		foreach ( HolzMailer_Settings::slots() as $slot ) {
			$slot_input = isset( $input[ $slot ] ) && is_array( $input[ $slot ] ) ? self::flatten_strings( $input[ $slot ] ) : array();
			$new['accounts'][ $slot ] = HolzMailer_Settings::sanitize_account( $slot, $slot_input, $raw['accounts'][ $slot ], $errors );
		}

		$notify_input  = isset( $input['notify'] ) && is_array( $input['notify'] ) ? self::flatten_strings( $input['notify'] ) : array();
		$new['notify'] = HolzMailer_Settings::sanitize_notify( $notify_input );
		if ( isset( $notify_input['interval'] ) && '' !== trim( $notify_input['interval'] ) && ( ! ctype_digit( trim( $notify_input['interval'] ) ) || (int) $notify_input['interval'] > 1440 ) ) {
			$errors[] = __( 'Notification: the interval must be between 0 and 1440 minutes.', 'holzmailer' );
		}

		if ( '' === $new['accounts']['primary']['host'] && ! empty( $new['accounts']['fallback']['enabled'] ) ) {
			$errors[] = __( 'A fallback account requires a primary account.', 'holzmailer' );
		}

		if ( ! empty( $errors ) ) {
			foreach ( $errors as $error ) {
				self::add_notice( 'error', $error );
			}
			self::add_notice( 'error', __( 'The settings have not been saved. Please correct the errors.', 'holzmailer' ) );
			// Re-populate the form (never the password).
			$form = array();
			foreach ( HolzMailer_Settings::slots() as $slot ) {
				$form[ $slot ] = $new['accounts'][ $slot ];
				unset( $form[ $slot ]['password'] );
				if ( isset( $input[ $slot ]['host'] ) && is_string( $input[ $slot ]['host'] ) ) {
					$form[ $slot ]['host'] = substr( sanitize_text_field( $input[ $slot ]['host'] ), 0, 253 );
				}
				foreach ( array( 'from_email', 'replyto_email' ) as $field ) {
					if ( isset( $input[ $slot ][ $field ] ) && is_string( $input[ $slot ][ $field ] ) ) {
						$form[ $slot ][ $field ] = substr( sanitize_text_field( $input[ $slot ][ $field ] ), 0, 254 );
					}
				}
			}
			$form['notify'] = $new['notify'];
			self::set_user_transient( 'form', $form );
			return;
		}

		HolzMailer_Settings::save_raw( $new );
		/* translators: 1: user login, 2: user ID */
		self::audit( __( 'SMTP settings changed by user "%1$s" (ID %2$d).', 'holzmailer' ) );
		self::add_notice( 'success', __( 'Settings saved.', 'holzmailer' ) );

		if ( 'none' === $new['accounts']['primary']['encryption'] && '' !== $new['accounts']['primary']['username'] ) {
			self::add_notice( 'warning', __( 'The primary account uses no forced encryption. Credentials may be transmitted in plain text if the server does not offer STARTTLS.', 'holzmailer' ) );
		}
		if ( ! empty( $new['accounts']['fallback']['enabled'] ) && 'none' === $new['accounts']['fallback']['encryption'] && '' !== $new['accounts']['fallback']['username'] ) {
			self::add_notice( 'warning', __( 'The fallback account uses no forced encryption. Credentials may be transmitted in plain text if the server does not offer STARTTLS.', 'holzmailer' ) );
		}
	}

	/** Send a test email. */
	private static function handle_test() {
		check_admin_referer( 'holzmailer_test', 'holzmailer_nonce_test' );
		// Simple per-user rate limit.
		$count = (int) self::get_user_transient( 'rate' );
		if ( $count >= self::TEST_RATE_LIMIT ) {
			self::add_notice( 'error', __( 'Too many test emails. Please wait a minute.', 'holzmailer' ) );
			return;
		}
		self::set_user_transient( 'rate', $count + 1, MINUTE_IN_SECONDS );

		$recipient = isset( $_POST['holzmailer_test_recipient'] ) ? sanitize_email( wp_unslash( $_POST['holzmailer_test_recipient'] ) ) : '';
		$mode      = isset( $_POST['holzmailer_test_account'] ) ? sanitize_key( wp_unslash( $_POST['holzmailer_test_account'] ) ) : 'auto';

		if ( '' === $recipient || ! is_email( $recipient ) ) {
			self::add_notice( 'error', __( 'Please enter a valid recipient email address.', 'holzmailer' ) );
			return;
		}
		if ( ! in_array( $mode, array( 'auto', 'primary', 'fallback' ), true ) ) {
			$mode = 'auto';
		}

		$slot = 'auto' === $mode ? null : $mode;
		if ( null !== $slot && null === HolzMailer_Settings::get_account( $slot ) ) {
			self::add_notice( 'error', sprintf(
				/* translators: %s: account label */
				__( '%s is not configured or not enabled.', 'holzmailer' ),
				HolzMailer_Settings::slot_label( $slot )
			) );
			return;
		}
		if ( null === $slot && null === HolzMailer_Settings::get_account( 'primary' ) ) {
			self::add_notice( 'error', __( 'No SMTP account is configured. WordPress would use the PHP mail() function.', 'holzmailer' ) );
			return;
		}

		$captured = '';
		$on_fail  = static function ( $error ) use ( &$captured ) {
			if ( is_wp_error( $error ) ) {
				$captured = $error->get_error_message();
			}
		};

		HolzMailer_Plugin::force_slot( $slot );
		HolzMailer_Plugin::set_diagnostic( true );
		HolzMailer_Plugin::set_last_report( array() );
		add_action( 'wp_mail_failed', $on_fail );
		try {
			$labels = array(
				'auto'     => __( 'Automatic (primary, fallback on error)', 'holzmailer' ),
				'primary'  => __( 'Primary SMTP account only', 'holzmailer' ),
				'fallback' => __( 'Fallback SMTP account only', 'holzmailer' ),
			);
			$sent = wp_mail(
				$recipient,
				/* translators: %s: site name */
				sprintf( __( '[%s] SMTP test email', 'holzmailer' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
				/* translators: %s: test mode */
				sprintf( __( "If you received this email, SMTP is configured correctly on your WordPress website.\n\nTest mode: %s", 'holzmailer' ), $labels[ $mode ] )
			);
		} finally {
			remove_action( 'wp_mail_failed', $on_fail );
			HolzMailer_Plugin::force_slot( null );
			HolzMailer_Plugin::set_diagnostic( false );
		}

		$report = HolzMailer_Plugin::get_last_report();
		$blocks = array();
		foreach ( $report as $r ) {
			$blocks[] = array(
				'title'        => HolzMailer_Settings::slot_label( $r['slot'] ),
				'ok'           => ! empty( $r['ok'] ),
				'summary'      => ! empty( $r['ok'] ) ? __( 'sent successfully', 'holzmailer' ) : ( isset( $r['summary'] ) ? $r['summary'] : $r['error'] ),
				'hint'         => isset( $r['hint'] ) ? $r['hint'] : '',
				'server_reply' => isset( $r['server_reply'] ) ? $r['server_reply'] : '',
				'raw_error'    => isset( $r['raw_error'] ) ? $r['raw_error'] : '',
				'steps'        => array(),
				'transcript'   => isset( $r['transcript'] ) ? $r['transcript'] : '',
			);
		}

		$notification = HolzMailer_Plugin::get_last_notification();
		HolzMailer_Plugin::set_last_notification( null );
		$extra        = array();
		if ( null !== $notification ) {
			$extra[] = $notification['sent']
				/* translators: %d: number of recipients */
				? sprintf( _n( 'Admin notification about the fallback sent to %d recipient.', 'Admin notification about the fallback sent to %d recipients.', $notification['recipients'], 'holzmailer' ), $notification['recipients'] )
				/* translators: %s: reason */
				: sprintf( __( 'Admin notification not sent: %s', 'holzmailer' ), $notification['reason'] );
		}

		if ( $sent ) {
			/* translators: %s: recipient */
			self::add_notice( 'success', sprintf( __( 'The test email was sent to %s.', 'holzmailer' ), $recipient ), $extra, $blocks );
		} else {
			$lines = array();
			if ( empty( $blocks ) && '' !== $captured ) {
				// The exception message is HTML-escaped (see the mailer); it is escaped again on output.
				$lines[] = HolzMailer_Settings::truncate( wp_strip_all_tags( wp_specialchars_decode( $captured, ENT_QUOTES ) ), 500 );
			}
			self::add_notice( 'error', __( 'The test email could not be sent.', 'holzmailer' ), $lines, $blocks );
		}
	}

	/** Step-by-step connection test without sending an email. */
	private static function handle_connection_test() {
		check_admin_referer( 'holzmailer_conntest', 'holzmailer_nonce_conntest' );
		$count = (int) self::get_user_transient( 'rate' );
		if ( $count >= self::TEST_RATE_LIMIT ) {
			self::add_notice( 'error', __( 'Too many tests. Please wait a minute.', 'holzmailer' ) );
			return;
		}
		self::set_user_transient( 'rate', $count + 1, MINUTE_IN_SECONDS );

		$slot = isset( $_POST['holzmailer_conntest_account'] ) ? sanitize_key( wp_unslash( $_POST['holzmailer_conntest_account'] ) ) : 'primary';
		if ( ! in_array( $slot, HolzMailer_Settings::slots(), true ) ) {
			$slot = 'primary';
		}
		$account = HolzMailer_Settings::get_account( $slot );
		if ( null === $account ) {
			self::add_notice( 'error', sprintf(
				/* translators: %s: account label */
				__( '%s is not configured or not enabled.', 'holzmailer' ),
				HolzMailer_Settings::slot_label( $slot )
			) );
			return;
		}

		require_once HOLZMAILER_DIR . 'includes/class-holzmailer-diagnostics.php';
		$result = HolzMailer_Diagnostics::connection_test( $account );
		$account['password'] = '';

		$block = array(
			'title'        => HolzMailer_Settings::slot_label( $slot ),
			'ok'           => $result['ok'],
			'summary'      => $result['ok'] ? __( 'All checks passed. The account is ready to send.', 'holzmailer' ) : ( $result['diagnosis'] ? $result['diagnosis']['summary'] : __( 'The connection test failed.', 'holzmailer' ) ),
			'hint'         => ( ! $result['ok'] && $result['diagnosis'] ) ? $result['diagnosis']['hint'] : '',
			'server_reply' => ( ! $result['ok'] && $result['diagnosis'] ) ? $result['diagnosis']['server_reply'] : '',
			'raw_error'    => '',
			'steps'        => $result['steps'],
			'transcript'   => $result['transcript'],
		);
		self::add_notice(
			$result['ok'] ? 'success' : 'error',
			$result['ok'] ? __( 'Connection test successful.', 'holzmailer' ) : __( 'Connection test failed.', 'holzmailer' ),
			array(),
			array( $block )
		);
	}

	/** Import the legacy wp-config.php constants into the primary account. */
	private static function handle_import() {
		self::verify_nonce( 'import' );
		$legacy = HolzMailer_Settings::legacy_account();
		if ( null === $legacy ) {
			self::add_notice( 'error', __( 'No valid WP_SMTP_* constants found in wp-config.php.', 'holzmailer' ) );
			return;
		}
		$raw     = HolzMailer_Settings::get_raw();
		$account = array_intersect_key( $legacy, HolzMailer_Settings::account_defaults() );
		if ( '' !== $legacy['password'] ) {
			$blob = HolzMailer_Crypto::encrypt( $legacy['password'], 'primary' );
			if ( false === $blob ) {
				self::add_notice( 'error', __( 'The password could not be encrypted because no secure encryption key is available. Define HOLZMAILER_KEY in wp-config.php.', 'holzmailer' ) );
				return;
			}
			$account['password'] = $blob;
		}
		$raw['accounts']['primary'] = $account;
		HolzMailer_Settings::save_raw( $raw );
		/* translators: 1: user login, 2: user ID */
		self::audit( __( 'SMTP settings imported from wp-config.php by user "%1$s" (ID %2$d).', 'holzmailer' ) );
		self::add_notice( 'success', __( 'The settings from wp-config.php have been imported. Please remove the WP_SMTP_* constants (especially WP_SMTP_PASSWORD) from wp-config.php now.', 'holzmailer' ) );
	}

	/**
	 * Write an audit entry naming the current user.
	 *
	 * @param string $format Format with %1$s (login) and %2$d (ID).
	 */
	private static function audit( $format ) {
		$user = wp_get_current_user();
		HolzMailer_Settings::log_event( 'change', sprintf( $format, $user->user_login, $user->ID ) );
	}

	/**
	 * map_deep() callback: scalars to string, everything else to ''.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function to_string( $value ) {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Keep only scalar string values (defence against array injection).
	 *
	 * @param array $input Input.
	 * @return array<string,string>
	 */
	private static function flatten_strings( array $input ) {
		$out = array();
		foreach ( $input as $key => $value ) {
			if ( is_string( $key ) && is_scalar( $value ) ) {
				$out[ $key ] = (string) $value;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Notices & per-user transients
	 * ------------------------------------------------------------------ */

	/**
	 * @param string   $type    success|error|warning|info.
	 * @param string   $message Message.
	 * @param string[] $details Additional lines.
	 */
	private static function add_notice( $type, $message, array $details = array(), array $blocks = array() ) {
		$notices = self::get_user_transient( 'notices' );
		if ( ! is_array( $notices ) ) {
			$notices = array();
		}
		$notices[] = array(
			'type'    => $type,
			'message' => $message,
			'details' => $details,
			'blocks'  => $blocks,
		);
		self::set_user_transient( 'notices', $notices );
	}

	/** @param string $name Name. @return string */
	private static function transient_key( $name ) {
		return 'holzmailer_' . $name . '_' . get_current_user_id();
	}

	/**
	 * @param string $name  Name.
	 * @param mixed  $value Value.
	 * @param int    $ttl   TTL.
	 */
	private static function set_user_transient( $name, $value, $ttl = 120 ) {
		if ( HolzMailer_Settings::is_network_mode() ) {
			set_site_transient( self::transient_key( $name ), $value, $ttl );
		} else {
			set_transient( self::transient_key( $name ), $value, $ttl );
		}
	}

	/** @param string $name Name. @return mixed */
	private static function get_user_transient( $name ) {
		return HolzMailer_Settings::is_network_mode() ? get_site_transient( self::transient_key( $name ) ) : get_transient( self::transient_key( $name ) );
	}

	/** @param string $name Name. @return mixed Value, deleted afterwards. */
	private static function pull_user_transient( $name ) {
		$value = self::get_user_transient( $name );
		if ( HolzMailer_Settings::is_network_mode() ) {
			delete_site_transient( self::transient_key( $name ) );
		} else {
			delete_transient( self::transient_key( $name ) );
		}
		return $value;
	}

	/* ------------------------------------------------------------------ *
	 * Rendering
	 * ------------------------------------------------------------------ */

	/** Render the settings page. */
	public static function render_page() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'holzmailer' ), 403 );
		}

		$raw     = HolzMailer_Settings::get_raw();
		$form    = self::pull_user_transient( 'form' );
		$notices = self::pull_user_transient( 'notices' );
		$user    = wp_get_current_user();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'HolzMailer – SMTP Settings', 'holzmailer' ); ?></h1>

			<?php
			if ( is_array( $notices ) ) {
				foreach ( $notices as $notice ) {
					if ( is_array( $notice ) ) {
						self::render_notice( $notice );
					}
				}
			}
			self::render_status_notices();
			?>

			<form method="post" action="<?php echo esc_url( self::page_url() ); ?>" autocomplete="off">
				<?php wp_nonce_field( 'holzmailer_save', 'holzmailer_nonce_save' ); ?>
				<?php
				foreach ( HolzMailer_Settings::slots() as $slot ) {
					$values = is_array( $form ) && isset( $form[ $slot ] ) ? array_merge( $raw['accounts'][ $slot ], $form[ $slot ] ) : $raw['accounts'][ $slot ];
					self::render_account( $slot, $values, $raw['accounts'][ $slot ] );
				}
				self::render_notify_settings( is_array( $form ) && isset( $form['notify'] ) ? $form['notify'] : $raw['notify'] );
				submit_button( __( 'Save Settings', 'holzmailer' ) );
				?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Send a Test Email', 'holzmailer' ); ?></h2>
			<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
				<?php wp_nonce_field( 'holzmailer_test', 'holzmailer_nonce_test' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="holzmailer_test_recipient"><?php esc_html_e( 'Recipient', 'holzmailer' ); ?></label></th>
						<td><input type="email" class="regular-text" name="holzmailer_test_recipient" id="holzmailer_test_recipient" required value="<?php echo esc_attr( $user->user_email ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="holzmailer_test_account"><?php esc_html_e( 'Account', 'holzmailer' ); ?></label></th>
						<td>
							<select name="holzmailer_test_account" id="holzmailer_test_account">
								<option value="auto"><?php esc_html_e( 'Automatic (primary, fallback on error)', 'holzmailer' ); ?></option>
								<option value="primary"><?php esc_html_e( 'Primary SMTP account only', 'holzmailer' ); ?></option>
								<option value="fallback"><?php esc_html_e( 'Fallback SMTP account only', 'holzmailer' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Test both accounts separately to make sure the fallback really works when it is needed.', 'holzmailer' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Send Test Email', 'holzmailer' ), 'secondary' ); ?>
			</form>

			<h2><?php esc_html_e( 'Check Connection', 'holzmailer' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Checks DNS, connection, encryption, certificate, login and sender address step by step. No email is sent.', 'holzmailer' ); ?></p>
			<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
				<?php wp_nonce_field( 'holzmailer_conntest', 'holzmailer_nonce_conntest' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="holzmailer_conntest_account"><?php esc_html_e( 'Account', 'holzmailer' ); ?></label></th>
						<td>
							<select name="holzmailer_conntest_account" id="holzmailer_conntest_account">
								<option value="primary"><?php echo esc_html( HolzMailer_Settings::slot_label( 'primary' ) ); ?></option>
								<option value="fallback"><?php echo esc_html( HolzMailer_Settings::slot_label( 'fallback' ) ); ?></option>
							</select>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Check Connection', 'holzmailer' ), 'secondary' ); ?>
			</form>

			<hr />

			<?php self::render_log(); ?>
		</div>
		<?php
	}

	/**
	 * Settings of the admin notification on failover.
	 *
	 * @param array $notify Notification settings.
	 */
	private static function render_notify_settings( array $notify ) {
		require_once HOLZMAILER_DIR . 'includes/class-holzmailer-notifier.php';
		$recipients = HolzMailer_Notifier::recipients();
		?>
		<h2><?php esc_html_e( 'Notification on Fallback', 'holzmailer' ); ?></h2>
		<p class="description"><?php esc_html_e( 'When the fallback account has to be used, an email with the error details of the primary account is sent to all administrators through the fallback account. The connection test never sends this notification.', 'holzmailer' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Notify administrators', 'holzmailer' ); ?></th>
				<td>
					<label for="holzmailer_notify_enabled">
						<input type="checkbox" name="holzmailer[notify][enabled]" id="holzmailer_notify_enabled" value="1" <?php checked( ! empty( $notify['enabled'] ) ); ?> />
						<?php esc_html_e( 'Send a notification when the fallback account is used', 'holzmailer' ); ?>
					</label>
					<p class="description">
						<?php
						if ( empty( $recipients ) ) {
							esc_html_e( 'Recipients: no administrator with a valid email address found.', 'holzmailer' );
						} else {
							/* translators: %s: list of email addresses */
							echo esc_html( sprintf( __( 'Recipients: %s', 'holzmailer' ), implode( ', ', $recipients ) ) );
						}
						?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="holzmailer_notify_interval"><?php esc_html_e( 'Maximum frequency', 'holzmailer' ); ?></label></th>
				<td>
					<?php
					printf(
						/* translators: %s: number input */
						esc_html__( 'At most once every %s minutes', 'holzmailer' ),
						'<input type="number" class="small-text" name="holzmailer[notify][interval]" id="holzmailer_notify_interval" value="' . esc_attr( (string) $notify['interval'] ) . '" min="0" max="1440" step="1" />'
					);
					?>
					<p class="description"><?php esc_html_e( '0 = notify on every use of the fallback. Further uses within the interval are counted and reported in the next notification.', 'holzmailer' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * @param string $slot   Slot.
	 * @param array  $values Values to display.
	 * @param array  $stored Stored values (for password status).
	 */
	private static function render_account( $slot, array $values, array $stored ) {
		$id = static function ( $field ) use ( $slot ) {
			return 'holzmailer_' . $slot . '_' . $field;
		};
		$name = static function ( $field ) use ( $slot ) {
			return 'holzmailer[' . $slot . '][' . $field . ']';
		};
		$is_fallback = 'fallback' === $slot;
		?>
		<h2><?php echo esc_html( HolzMailer_Settings::slot_label( $slot ) ); ?></h2>
		<p class="description">
			<?php
			if ( $is_fallback ) {
				esc_html_e( 'Used automatically only if sending via the primary account fails (e.g. server unreachable, authentication failed).', 'holzmailer' );
			} else {
				esc_html_e( 'All emails are sent via this account.', 'holzmailer' );
			}
			?>
		</p>
		<table class="form-table" role="presentation">
			<?php if ( $is_fallback ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Enable', 'holzmailer' ); ?></th>
				<td>
					<label for="<?php echo esc_attr( $id( 'enabled' ) ); ?>">
						<input type="checkbox" name="<?php echo esc_attr( $name( 'enabled' ) ); ?>" id="<?php echo esc_attr( $id( 'enabled' ) ); ?>" value="1" <?php checked( ! empty( $values['enabled'] ) ); ?> />
						<?php esc_html_e( 'Use this account as fallback', 'holzmailer' ); ?>
					</label>
				</td>
			</tr>
			<?php endif; ?>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $id( 'host' ) ); ?>"><?php esc_html_e( 'SMTP host', 'holzmailer' ); ?></label></th>
				<td>
					<input type="text" class="regular-text code" name="<?php echo esc_attr( $name( 'host' ) ); ?>" id="<?php echo esc_attr( $id( 'host' ) ); ?>" value="<?php echo esc_attr( $values['host'] ); ?>" placeholder="mail.example.com" maxlength="253" spellcheck="false" />
					<?php if ( ! $is_fallback ) : ?>
						<p class="description"><?php esc_html_e( 'Leave empty to disable SMTP (WordPress then uses PHP mail()).', 'holzmailer' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $id( 'encryption' ) ); ?>"><?php esc_html_e( 'Encryption', 'holzmailer' ); ?></label></th>
				<td>
					<select name="<?php echo esc_attr( $name( 'encryption' ) ); ?>" id="<?php echo esc_attr( $id( 'encryption' ) ); ?>">
						<option value="ssl" <?php selected( $values['encryption'], 'ssl' ); ?>><?php esc_html_e( 'SSL/TLS (implicit, usually port 465)', 'holzmailer' ); ?></option>
						<option value="tls" <?php selected( $values['encryption'], 'tls' ); ?>><?php esc_html_e( 'STARTTLS (usually port 587)', 'holzmailer' ); ?></option>
						<option value="none" <?php selected( $values['encryption'], 'none' ); ?>><?php esc_html_e( 'None (not recommended)', 'holzmailer' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $id( 'port' ) ); ?>"><?php esc_html_e( 'Port', 'holzmailer' ); ?></label></th>
				<td>
					<input type="number" class="small-text" name="<?php echo esc_attr( $name( 'port' ) ); ?>" id="<?php echo esc_attr( $id( 'port' ) ); ?>" value="<?php echo esc_attr( (string) $values['port'] ); ?>" min="1" max="65535" step="1" />
					<p class="description"><?php esc_html_e( 'Leave empty for the default port of the selected encryption.', 'holzmailer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $id( 'username' ) ); ?>"><?php esc_html_e( 'Username', 'holzmailer' ); ?></label></th>
				<td>
					<input type="text" class="regular-text" name="<?php echo esc_attr( $name( 'username' ) ); ?>" id="<?php echo esc_attr( $id( 'username' ) ); ?>" value="<?php echo esc_attr( $values['username'] ); ?>" autocomplete="off" spellcheck="false" maxlength="255" />
					<p class="description"><?php esc_html_e( 'Leave empty if the server does not require authentication.', 'holzmailer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $id( 'password' ) ); ?>"><?php esc_html_e( 'Password', 'holzmailer' ); ?></label></th>
				<td>
					<input type="password" class="regular-text" name="<?php echo esc_attr( $name( 'password' ) ); ?>" id="<?php echo esc_attr( $id( 'password' ) ); ?>" value="" autocomplete="new-password" maxlength="1024"
						placeholder="<?php echo '' !== $stored['password'] ? esc_attr__( '(unchanged)', 'holzmailer' ) : ''; ?>" />
					<?php self::render_password_status( $slot, $stored ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $id( 'from_email' ) ); ?>"><?php esc_html_e( 'From', 'holzmailer' ); ?></label></th>
				<td>
					<input type="text" class="regular-text" name="<?php echo esc_attr( $name( 'from_name' ) ); ?>" id="<?php echo esc_attr( $id( 'from_name' ) ); ?>" value="<?php echo esc_attr( $values['from_name'] ); ?>" placeholder="<?php esc_attr_e( 'Name (optional)', 'holzmailer' ); ?>" aria-label="<?php esc_attr_e( 'From name', 'holzmailer' ); ?>" maxlength="200" />
					<input type="email" class="regular-text" name="<?php echo esc_attr( $name( 'from_email' ) ); ?>" id="<?php echo esc_attr( $id( 'from_email' ) ); ?>" value="<?php echo esc_attr( $values['from_email'] ); ?>" placeholder="john.doe@example.com" maxlength="254" />
					<p class="description"><?php esc_html_e( 'Sender address for all emails sent via this account. Most SMTP servers only accept addresses belonging to the account.', 'holzmailer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $id( 'replyto_email' ) ); ?>"><?php esc_html_e( 'Reply-To', 'holzmailer' ); ?></label></th>
				<td>
					<input type="text" class="regular-text" name="<?php echo esc_attr( $name( 'replyto_name' ) ); ?>" id="<?php echo esc_attr( $id( 'replyto_name' ) ); ?>" value="<?php echo esc_attr( $values['replyto_name'] ); ?>" placeholder="<?php esc_attr_e( 'Name (optional)', 'holzmailer' ); ?>" aria-label="<?php esc_attr_e( 'Reply-To name', 'holzmailer' ); ?>" maxlength="200" />
					<input type="email" class="regular-text" name="<?php echo esc_attr( $name( 'replyto_email' ) ); ?>" id="<?php echo esc_attr( $id( 'replyto_email' ) ); ?>" value="<?php echo esc_attr( $values['replyto_email'] ); ?>" placeholder="jane.doe@example.com" maxlength="254" />
					<p class="description"><?php esc_html_e( 'Optional. Only used if the email does not already define a Reply-To address.', 'holzmailer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $id( 'timeout' ) ); ?>"><?php esc_html_e( 'Timeout', 'holzmailer' ); ?></label></th>
				<td>
					<input type="number" class="small-text" name="<?php echo esc_attr( $name( 'timeout' ) ); ?>" id="<?php echo esc_attr( $id( 'timeout' ) ); ?>" value="<?php echo esc_attr( (string) $values['timeout'] ); ?>" min="1" max="120" step="1" />
					<?php esc_html_e( 'seconds', 'holzmailer' ); ?>
					<p class="description"><?php esc_html_e( 'How long to wait for the server. A short timeout makes the switch to the fallback account faster.', 'holzmailer' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * @param string $slot   Slot.
	 * @param array  $stored Stored account.
	 */
	private static function render_password_status( $slot, array $stored ) {
		$field_id = 'holzmailer_' . $slot . '_delete_password';
		if ( '' === $stored['password'] ) {
			echo '<p class="description">' . esc_html__( 'No password stored. The password is stored encrypted and is never displayed again.', 'holzmailer' ) . '</p>';
			return;
		}
		$reencrypt = false;
		$ok        = null !== HolzMailer_Crypto::decrypt( $stored['password'], $slot, $reencrypt );
		if ( $ok ) {
			echo '<p class="description">' . esc_html__( 'A password is stored (encrypted). Leave the field empty to keep it.', 'holzmailer' ) . '</p>';
		} else {
			echo '<p class="description" style="color:#b32d2e;"><strong>' . esc_html__( 'The stored password cannot be decrypted (the encryption key has changed). Please enter the password again.', 'holzmailer' ) . '</strong></p>';
		}
		?>
		<label for="<?php echo esc_attr( $field_id ); ?>">
			<input type="checkbox" name="holzmailer[<?php echo esc_attr( $slot ); ?>][delete_password]" id="<?php echo esc_attr( $field_id ); ?>" value="1" />
			<?php esc_html_e( 'Delete stored password', 'holzmailer' ); ?>
		</label>
		<?php
	}

	/** Notices about key source, crypto availability and legacy constants. */
	private static function render_status_notices() {
		if ( ! HolzMailer_Crypto::is_available() ) {
			self::render_notice( array(
				'type'    => 'error',
				'message' => __( 'The PHP sodium extension is not available. Passwords cannot be stored.', 'holzmailer' ),
			) );
		}

		$source = HolzMailer_Crypto::key_source();
		if ( HolzMailer_Crypto::constant_too_short() ) {
			self::render_notice( array(
				'type'    => 'warning',
				/* translators: %d: minimum length */
				'message' => sprintf( __( 'HOLZMAILER_KEY is too short and is ignored. It must be at least %d characters long.', 'holzmailer' ), HolzMailer_Crypto::MIN_KEY_LENGTH ),
			) );
		}

		if ( HolzMailer_Crypto::SOURCE_CONSTANT === $source ) {
			self::render_notice( array(
				'type'    => 'info',
				'message' => '' !== HolzMailer_Crypto::legacy_constant_name()
					? sprintf(
						/* translators: %s: former constant name */
						__( 'Passwords are encrypted with the key %s from wp-config.php. This former name keeps working; you can rename it to HOLZMAILER_KEY (same value).', 'holzmailer' ),
						HolzMailer_Crypto::legacy_constant_name()
					)
					: __( 'Passwords are encrypted with the key HOLZMAILER_KEY from wp-config.php.', 'holzmailer' ),
			) );
		} else {
			$snippet = "define( 'HOLZMAILER_KEY', '" . HolzMailer_Crypto::generate_key() . "' );";
			echo '<div class="notice notice-' . ( HolzMailer_Crypto::SOURCE_SALTS === $source ? 'info' : 'error' ) . '">';
			echo '<p>';
			if ( HolzMailer_Crypto::SOURCE_SALTS === $source ) {
				esc_html_e( 'Passwords are currently encrypted with a key derived from the security salts in wp-config.php. If the salts are changed, the passwords must be entered again.', 'holzmailer' );
			} else {
				esc_html_e( 'No secure encryption key is available (the salts in wp-config.php are missing or still the defaults). Passwords cannot be stored.', 'holzmailer' );
			}
			echo '</p><p>';
			esc_html_e( 'Recommended: add a dedicated key to wp-config.php (a new random key is generated on every page load). Existing passwords are migrated automatically.', 'holzmailer' );
			echo '</p><p><code style="user-select:all;">' . esc_html( $snippet ) . '</code></p></div>';
		}

		if ( HolzMailer_Settings::legacy_constants_defined() ) {
			if ( ! HolzMailer_Settings::has_stored_primary() ) {
				?>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'The primary account is currently read from the WP_SMTP_* constants in wp-config.php. Import these settings to manage them here; the password will be stored encrypted.', 'holzmailer' ); ?></p>
					<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
						<?php wp_nonce_field( 'holzmailer_import', 'holzmailer_nonce_import' ); ?>
						<p><?php submit_button( __( 'Import settings from wp-config.php', 'holzmailer' ), 'secondary', 'submit', false ); ?></p>
					</form>
				</div>
				<?php
			} else {
				self::render_notice( array(
					'type'    => 'warning',
					'message' => __( 'WP_SMTP_* constants are still defined in wp-config.php but are ignored because settings are saved here. Please remove them, especially WP_SMTP_PASSWORD, which is stored in plain text.', 'holzmailer' ),
				) );
			}
		}
	}

	/** Render the failover / failure log. */
	private static function render_log() {
		$log = HolzMailer_Settings::get_log();
		?>
		<h2><?php esc_html_e( 'Log', 'holzmailer' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Switches to the fallback account, admin notifications, failed deliveries and configuration changes (most recent first). Passwords are never logged.', 'holzmailer' ); ?></p>
		<?php if ( empty( $log ) ) : ?>
			<p><?php esc_html_e( 'No entries.', 'holzmailer' ); ?></p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:1100px;">
				<thead>
					<tr>
						<th scope="col" style="width:170px;"><?php esc_html_e( 'Time', 'holzmailer' ); ?></th>
						<th scope="col" style="width:140px;"><?php esc_html_e( 'Event', 'holzmailer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Details', 'holzmailer' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $log as $entry ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), isset( $entry['time'] ) ? (int) $entry['time'] : 0 ) ); ?></td>
						<td>
							<?php
							$holzmailer_type = isset( $entry['type'] ) ? $entry['type'] : '';
							if ( 'failover' === $holzmailer_type ) {
								esc_html_e( 'Fallback used', 'holzmailer' );
							} elseif ( 'notice' === $holzmailer_type ) {
								esc_html_e( 'Notification', 'holzmailer' );
							} elseif ( 'change' === $holzmailer_type ) {
								esc_html_e( 'Configuration', 'holzmailer' );
							} else {
								esc_html_e( 'Delivery failed', 'holzmailer' );
							}
							?>
						</td>
						<td><?php echo esc_html( isset( $entry['message'] ) ? (string) $entry['message'] : '' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
				<?php wp_nonce_field( 'holzmailer_clear_log', 'holzmailer_nonce_clear_log' ); ?>
				<?php submit_button( __( 'Clear Log', 'holzmailer' ), 'secondary' ); ?>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * @param array $notice Notice (type, message, details).
	 */
	private static function render_notice( array $notice ) {
		$types = array( 'success', 'error', 'warning', 'info' );
		$type  = isset( $notice['type'] ) && in_array( $notice['type'], $types, true ) ? $notice['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( isset( $notice['message'] ) ? (string) $notice['message'] : '' ) . '</p>';
		if ( ! empty( $notice['details'] ) && is_array( $notice['details'] ) ) {
			echo '<ul style="list-style:disc;margin-left:2em;">';
			foreach ( $notice['details'] as $line ) {
				echo '<li>' . esc_html( (string) $line ) . '</li>';
			}
			echo '</ul>';
		}
		if ( ! empty( $notice['blocks'] ) && is_array( $notice['blocks'] ) ) {
			foreach ( $notice['blocks'] as $block ) {
				if ( is_array( $block ) ) {
					self::render_result_block( $block );
				}
			}
		}
		echo '</div>';
	}

	/**
	 * Detailed result of one account (test email or connection test).
	 *
	 * @param array $block Block.
	 */
	private static function render_result_block( array $block ) {
		$icons = array(
			'ok'   => array( '✔', '#008a20' ),
			'fail' => array( '✖', '#b32d2e' ),
			'warn' => array( '⚠', '#996800' ),
			'info' => array( 'ℹ', '#2271b1' ),
		);
		$ok = ! empty( $block['ok'] );
		echo '<div style="margin:.5em 0 1em;padding:.5em 1em;background:#f6f7f7;border-left:4px solid ' . ( $ok ? '#00a32a' : '#d63638' ) . ';">';
		echo '<p><strong>' . esc_html( (string) $block['title'] ) . ':</strong> ' . esc_html( (string) $block['summary'] ) . '</p>';

		if ( ! empty( $block['steps'] ) && is_array( $block['steps'] ) ) {
			echo '<table class="widefat striped" style="max-width:1000px;margin-bottom:.5em;"><tbody>';
			foreach ( $block['steps'] as $step ) {
				$status = isset( $step['status'], $icons[ $step['status'] ] ) ? $step['status'] : 'info';
				echo '<tr><td style="width:2em;color:' . esc_attr( $icons[ $status ][1] ) . ';font-weight:bold;" aria-label="' . esc_attr( $status ) . '">' . esc_html( $icons[ $status ][0] ) . '</td>';
				echo '<td style="width:14em;"><strong>' . esc_html( isset( $step['label'] ) ? (string) $step['label'] : '' ) . '</strong></td>';
				echo '<td>' . esc_html( isset( $step['detail'] ) ? (string) $step['detail'] : '' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( ! empty( $block['server_reply'] ) ) {
			echo '<p><strong>' . esc_html__( 'Server response:', 'holzmailer' ) . '</strong> <code>' . esc_html( (string) $block['server_reply'] ) . '</code></p>';
		} elseif ( ! empty( $block['raw_error'] ) && ! $ok ) {
			echo '<p><strong>' . esc_html__( 'Error message:', 'holzmailer' ) . '</strong> <code>' . esc_html( (string) $block['raw_error'] ) . '</code></p>';
		}
		if ( ! empty( $block['hint'] ) ) {
			echo '<p><strong>' . esc_html__( 'What to check:', 'holzmailer' ) . '</strong> ' . esc_html( (string) $block['hint'] ) . '</p>';
		}
		if ( ! empty( $block['transcript'] ) ) {
			echo '<details><summary>' . esc_html__( 'Technical details (SMTP log, passwords and message content removed)', 'holzmailer' ) . '</summary>';
			echo '<pre style="white-space:pre-wrap;max-height:400px;overflow:auto;background:#fff;padding:.5em;border:1px solid #dcdcde;">' . esc_html( (string) $block['transcript'] ) . '</pre></details>';
		}
		echo '</div>';
	}
}
