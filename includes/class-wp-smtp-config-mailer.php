<?php
/**
 * PHPMailer subclass with automatic failover to a second SMTP account.
 *
 * Loaded lazily, after WordPress' PHPMailer classes are available.
 *
 * @package WP_SMTP_Config
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PHPMailer\PHPMailer\Exception as WP_SMTP_Config_PHPMailer_Exception;

// Extend WP_PHPMailer (WP >= 6.8, translated error messages) when available.
if ( ! class_exists( 'WP_SMTP_Config_Mailer_Base', false ) ) {
	if ( class_exists( 'WP_PHPMailer', false ) ) {
		class_alias( 'WP_PHPMailer', 'WP_SMTP_Config_Mailer_Base' );
	} else {
		class_alias( 'PHPMailer\\PHPMailer\\PHPMailer', 'WP_SMTP_Config_Mailer_Base' );
	}
}

class WP_SMTP_Config_Mailer extends WP_SMTP_Config_Mailer_Base {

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
	 * @throws WP_SMTP_Config_PHPMailer_Exception When all accounts fail and exceptions are enabled.
	 */
	public function send() {
		$chain = WP_SMTP_Config_Plugin::account_chain();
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
				$msg      = __( 'The stored SMTP password could not be decrypted (encryption key changed?). Please enter the password again.', 'wp-smtp-config' );
				$report[] = array( 'slot' => $slot, 'ok' => false, 'error' => $msg );
				$last_exception = new WP_SMTP_Config_PHPMailer_Exception( $msg, self::STOP_CRITICAL );
				continue;
			}

			try {
				WP_SMTP_Config_Plugin::apply_account( $this, $account, true );
				$this->apply_reply_to( $caller_reply_to, $account );

				$result = $this->send_once();

				$report[] = array( 'slot' => $slot, 'ok' => true, 'error' => '' );
				$this->finish( $report );
				if ( $index > 0 ) {
					$this->log_failover( $report );
				}
				return $result;
			} catch ( WP_SMTP_Config_PHPMailer_Exception $e ) {
				$this->smtpClose();
				$this->Password = '';
				$error          = $this->clean_error( $e->getMessage(), $account );
				$report[]       = array( 'slot' => $slot, 'ok' => false, 'error' => $error );
				$last_exception = new WP_SMTP_Config_PHPMailer_Exception( $error, $e->getCode() );

				if ( ! $this->is_retryable( $e ) || $index === $count - 1 ) {
					break;
				}
			}
		}

		$this->finish( $report );

		$lines = array();
		foreach ( $report as $r ) {
			$lines[] = WP_SMTP_Config_Settings::slot_label( $r['slot'] ) . ': ' . $r['error'];
		}
		if ( ! WP_SMTP_Config_Plugin::is_forced() ) {
			WP_SMTP_Config_Settings::log_event( 'failure', implode( ' | ', $lines ) );
		}

		if ( count( $lines ) > 1 ) {
			$message = implode( ' | ', $lines );
		} else {
			$message = $last_exception ? $last_exception->getMessage() : __( 'Unknown error.', 'wp-smtp-config' );
		}
		$this->setError( $message );
		if ( $this->exceptions ) {
			throw new WP_SMTP_Config_PHPMailer_Exception( $message, $last_exception ? $last_exception->getCode() : self::STOP_CRITICAL );
		}
		return false;
	}

	/**
	 * One send attempt with the currently applied account; always throws on error.
	 *
	 * @return bool
	 * @throws WP_SMTP_Config_PHPMailer_Exception On error.
	 */
	private function send_once() {
		$this->mailHeader = '';
		try {
			if ( ! $this->preSend() ) {
				throw new WP_SMTP_Config_PHPMailer_Exception( $this->ErrorInfo, self::STOP_CRITICAL );
			}
			if ( ! $this->postSend() ) {
				throw new WP_SMTP_Config_PHPMailer_Exception( $this->ErrorInfo, self::STOP_CRITICAL );
			}
			return true;
		} catch ( WP_SMTP_Config_PHPMailer_Exception $e ) {
			$this->mailHeader = '';
			throw $e;
		}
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
	 * @param WP_SMTP_Config_PHPMailer_Exception $e Exception.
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
		return WP_SMTP_Config_Settings::truncate( wp_strip_all_tags( $message ), 500 );
	}

	/**
	 * Wipe credentials and store the report.
	 *
	 * @param array $report Report.
	 */
	private function finish( array $report ) {
		$this->Password = '';
		WP_SMTP_Config_Plugin::set_last_report( $report );
	}

	/**
	 * @param array $report Report.
	 */
	private function log_failover( array $report ) {
		$primary_error = isset( $report[0]['error'] ) ? $report[0]['error'] : '';
		WP_SMTP_Config_Settings::log_event(
			'failover',
			/* translators: %s: error message of the primary account */
			sprintf( __( 'Primary account failed, email sent via fallback account. Error: %s', 'wp-smtp-config' ), $primary_error )
		);

		/**
		 * Fires after an email was delivered through the fallback account.
		 *
		 * @param array $report Per-account results (slot, ok, error). Contains no secrets.
		 */
		do_action( 'wp_smtp_config_failover', $report );
	}
}
