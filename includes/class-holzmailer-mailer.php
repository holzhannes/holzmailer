<?php
/**
 * PHPMailer subclass with automatic failover to a second SMTP account.
 *
 * Loaded lazily, after WordPress' PHPMailer classes are available.
 *
 * @package HolzMailer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PHPMailer\PHPMailer\Exception as HolzMailer_PHPMailer_Exception;

// Extend WP_PHPMailer (WP >= 6.8, translated error messages) when available.
if ( ! class_exists( 'HolzMailer_Mailer_Base', false ) ) {
	if ( class_exists( 'WP_PHPMailer', false ) ) {
		class_alias( 'WP_PHPMailer', 'HolzMailer_Mailer_Base' );
	} else {
		class_alias( 'PHPMailer\\PHPMailer\\PHPMailer', 'HolzMailer_Mailer_Base' );
	}
}

class HolzMailer_Mailer extends HolzMailer_Mailer_Base {

	/**
	 * Send the message, trying the primary and then the fallback account.
	 *
	 * Security notes:
	 * - The SMTP password is set right before the SMTP transaction and wiped
	 *   afterwards, so phpmailer_init callbacks of other plugins never see it.
	 * - Failover only happens for transport errors. If the server already
	 *   accepted the message for some recipients ("recipients failed"), no
	 *   retry is made to avoid duplicate delivery.
	 *
	 * @return bool
	 * @throws HolzMailer_PHPMailer_Exception When all accounts fail and exceptions are enabled.
	 */
	public function send() {
		$chain = HolzMailer_Plugin::account_chain();
		if ( empty( $chain ) ) {
			return parent::send();
		}

		$caller_reply_to = $this->getReplyToAddresses();
		$report          = array();
		$last_exception  = null;
		$count           = count( $chain );

		foreach ( array_values( $chain ) as $index => $account ) {
			$slot = $account['slot'];

			if ( ! empty( $account['password_error'] ) ) {
				$msg      = __( 'The stored SMTP password could not be decrypted (encryption key changed?). Please enter the password again.', 'holzmailer' );
				$report[] = array( 'slot' => $slot, 'ok' => false, 'error' => $msg, 'summary' => $msg, 'hint' => '', 'server_reply' => '', 'category' => 'password', 'transcript' => '' );
				$last_exception = new HolzMailer_PHPMailer_Exception( $msg, self::STOP_CRITICAL );
				continue;
			}

			$transcript = new HolzMailer_Transcript( $account['username'], $account['password'] );
			try {
				HolzMailer_Plugin::apply_account( $this, $account, true );
				$this->apply_reply_to( $caller_reply_to, $account );
				// Capture the (redacted) SMTP dialogue for diagnostics. Level 3 = server replies + connection
				// status; at level 4 PHPMailer would no longer hide credentials itself.
				$this->SMTPDebug   = 3;
				$this->Debugoutput = array( $transcript, 'capture' );

				$result = $this->send_once();
				$this->stop_capture();

				$report[] = array( 'slot' => $slot, 'ok' => true, 'error' => '', 'transcript' => $this->keep_transcript( $transcript ) );
				$this->finish( $report );
				if ( $index > 0 ) {
					$this->log_failover( $report );
					// Failover in normal operation or the automatic admin test: inform the administrators.
					// (Forced single-account tests never reach this point with $index > 0;
					// the connection test does not send through this class at all.)
					HolzMailer_Plugin::set_last_notification(
						HolzMailer_Notifier::maybe_notify( $report, HolzMailer_Plugin::is_diagnostic() )
					);
				}
				return $result;
			} catch ( HolzMailer_PHPMailer_Exception $e ) {
				$this->smtpClose();
				$this->stop_capture();
				$this->Password = '';
				$raw_error      = $this->clean_error( $e->getMessage(), $account );
				$diagnosis      = HolzMailer_Diagnostics::analyze( $raw_error, $transcript->text(), $account );
				$error          = $diagnosis['summary'] . ( '' !== $diagnosis['server_reply'] ? ' [' . $diagnosis['server_reply'] . ']' : ' [' . $raw_error . ']' );
				$report[]       = array(
					'slot'         => $slot,
					'ok'           => false,
					'error'        => $error,
					'raw_error'    => $raw_error,
					'summary'      => $diagnosis['summary'],
					'hint'         => $diagnosis['hint'],
					'server_reply' => $diagnosis['server_reply'],
					'category'     => $diagnosis['category'],
					'transcript'   => $this->keep_transcript( $transcript ),
				);
				$last_exception = new HolzMailer_PHPMailer_Exception( $error, $e->getCode() );

				if ( ! $this->is_retryable( $e ) || $index === $count - 1 ) {
					break;
				}
			}
		}

		$this->finish( $report );

		$lines     = array();
		$log_lines = array();
		foreach ( $report as $r ) {
			$lines[]     = HolzMailer_Settings::slot_label( $r['slot'] ) . ': ' . $r['error'];
			$log_lines[] = HolzMailer_Settings::slot_label( $r['slot'] ) . ': ' . $r['error'] . ( ! empty( $r['hint'] ) ? ' ' . __( 'Hint:', 'holzmailer' ) . ' ' . $r['hint'] : '' );
		}
		if ( ! HolzMailer_Plugin::is_forced() ) {
			HolzMailer_Settings::log_event( 'failure', implode( ' | ', $log_lines ) );
		}

		if ( count( $lines ) > 1 ) {
			$message = implode( ' | ', $lines );
		} else {
			$message = $last_exception ? $last_exception->getMessage() : __( 'Unknown error.', 'holzmailer' );
		}
		$this->setError( $message );
		if ( $this->exceptions ) {
			$code = $last_exception ? (int) $last_exception->getCode() : (int) self::STOP_CRITICAL;
			throw new HolzMailer_PHPMailer_Exception( esc_html( $message ), (int) $code );
		}
		return false;
	}

	/**
	 * One send attempt with the currently applied account; always throws on error.
	 *
	 * @return bool
	 * @throws HolzMailer_PHPMailer_Exception On error.
	 */
	private function send_once() {
		$this->mailHeader = '';
		try {
			if ( ! $this->preSend() ) {
				throw new HolzMailer_PHPMailer_Exception( $this->ErrorInfo, self::STOP_CRITICAL );
			}
			if ( ! $this->postSend() ) {
				throw new HolzMailer_PHPMailer_Exception( $this->ErrorInfo, self::STOP_CRITICAL );
			}
			return true;
		} catch ( HolzMailer_PHPMailer_Exception $e ) {
			$this->mailHeader = '';
			throw $e;
		}
	}

	/** Stop capturing debug output (the mailer instance is reused by wp_mail()). */
	private function stop_capture() {
		$this->SMTPDebug   = 0;
		$this->Debugoutput = 'error_log';
	}

	/**
	 * Transcripts are only kept in the report while the admin test function runs.
	 *
	 * @param HolzMailer_Transcript $transcript Transcript.
	 * @return string
	 */
	private function keep_transcript( $transcript ) {
		return HolzMailer_Plugin::is_diagnostic() ? $transcript->text() : '';
	}

	/**
	 * Keep Reply-To addresses set by the caller; otherwise use the account's Reply-To.
	 *
	 * @param array $caller_reply_to Reply-To addresses present before send().
	 * @param array $account         Account.
	 */
	private function apply_reply_to( array $caller_reply_to, array $account ) {
		$this->clearReplyTos();
		if ( ! empty( $caller_reply_to ) ) {
			foreach ( $caller_reply_to as $entry ) {
				$this->addReplyTo( $entry[0], isset( $entry[1] ) ? $entry[1] : '' );
			}
		} elseif ( '' !== $account['replyto_email'] ) {
			$this->addReplyTo( $account['replyto_email'], $account['replyto_name'] );
		}
	}

	/**
	 * Decide whether the error justifies trying the next account.
	 *
	 * @param HolzMailer_PHPMailer_Exception $e Exception.
	 * @return bool
	 */
	private function is_retryable( $e ) {
		$message = $e->getMessage();
		// Message already accepted for some recipients -> no retry (duplicates).
		// Problems with the message itself -> another server will not help.
		foreach ( array( 'recipients_failed', 'provide_address', 'empty_message', 'invalid_address', 'file_access', 'file_open', 'encoding', 'signing' ) as $key ) {
			$text = static::lang( $key );
			if ( '' !== $text && 0 === strpos( $message, $text ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Remove secrets from error messages (defence in depth) and shorten them.
	 *
	 * @param string $message Message.
	 * @param array  $account Account.
	 * @return string
	 */
	private function clean_error( $message, array $account ) {
		$message = (string) $message;
		if ( '' !== $account['password'] && strlen( $account['password'] ) >= 4 ) {
			$message = str_replace( $account['password'], '********', $message );
		}
		return HolzMailer_Settings::truncate( wp_strip_all_tags( $message ), 500 );
	}

	/**
	 * Wipe credentials and store the report.
	 *
	 * @param array $report Report.
	 */
	private function finish( array $report ) {
		$this->Password = '';
		HolzMailer_Plugin::set_last_report( $report );
	}

	/**
	 * @param array $report Report.
	 */
	private function log_failover( array $report ) {
		$primary_error = isset( $report[0]['error'] ) ? $report[0]['error'] : '';
		if ( ! empty( $report[0]['hint'] ) ) {
			$primary_error .= ' ' . __( 'Hint:', 'holzmailer' ) . ' ' . $report[0]['hint'];
		}
		HolzMailer_Settings::log_event(
			'failover',
			/* translators: %s: error message of the primary account */
			sprintf( __( 'Primary account failed, email sent via fallback account. Error: %s', 'holzmailer' ), $primary_error )
		);

		/**
		 * Fires after an email was delivered through the fallback account.
		 *
		 * @param array $report Per-account results (slot, ok, error). Contains no secrets.
		 */
		do_action( 'holzmailer_failover', $report );
	}
}
