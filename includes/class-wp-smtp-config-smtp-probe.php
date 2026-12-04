<?php
/**
 * SMTP client used by the connection test; exposes the peer certificate.
 *
 * @package WP_SMTP_Config
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_SMTP_Config_SMTP_Probe extends PHPMailer\PHPMailer\SMTP {

	/**
	 * Peer certificate of the current TLS connection (requires capture_peer_cert).
	 *
	 * @return mixed|null OpenSSLCertificate/resource or null.
	 */
	public function wpsc_peer_certificate() {
		if ( ! is_resource( $this->smtp_conn ) ) {
			return null;
		}
		$params = stream_context_get_params( $this->smtp_conn );
		return isset( $params['options']['ssl']['peer_certificate'] ) ? $params['options']['ssl']['peer_certificate'] : null;
	}
}
