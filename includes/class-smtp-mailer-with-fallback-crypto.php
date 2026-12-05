<?php
/**
 * Authenticated encryption for stored SMTP passwords.
 *
 * Passwords are encrypted with XChaCha20-Poly1305 (libsodium, AEAD). The key is
 * never stored in the database: it is derived either from the dedicated
 * constant SMTP_MAILER_WITH_FALLBACK_KEY (recommended) or from the AUTH_KEY /
 * SECURE_AUTH_KEY salts in wp-config.php. A database dump alone is therefore
 * not sufficient to recover a password.
 *
 * Each ciphertext is bound to its account slot (primary/fallback) through the
 * associated data, so blobs cannot be swapped between slots unnoticed.
 *
 * @package SMTP_Mailer_With_Fallback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SMTP_Mailer_With_Fallback_Crypto {

	/** Prefix of the current ciphertext format. */
	const PREFIX = 'wpsc1:';

	/** Key derivation context (domain separation). */
	const CONTEXT = 'wp-smtp-config|smtp-password|v1';

	/** Accepted key constants, current name first. */
	const KEY_CONSTANTS = array( 'SMTP_MAILER_WITH_FALLBACK_KEY', 'SMTP_MAILER_FB_KEY', 'WP_SMTP_CONFIG_KEY' );

	/** Minimum length of SMTP_MAILER_WITH_FALLBACK_KEY. */
	const MIN_KEY_LENGTH = 32;

	/** Key source identifiers. */
	const SOURCE_CONSTANT = 'constant';
	const SOURCE_SALTS    = 'salts';
	const SOURCE_NONE     = 'none';

	/**
	 * Is the sodium AEAD primitive available (native ext/sodium or sodium_compat bundled with WP)?
	 *
	 * @return bool
	 */
	public static function is_available() {
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& function_exists( 'sodium_crypto_generichash' );
	}

	/**
	 * Which key source is currently used.
	 *
	 * @return string One of the SOURCE_* constants.
	 */
	public static function key_source() {
		if ( null !== self::constant_material() ) {
			return self::SOURCE_CONSTANT;
		}
		if ( null !== self::salt_material() ) {
			return self::SOURCE_SALTS;
		}
		return self::SOURCE_NONE;
	}

	/**
	 * True if SMTP_MAILER_WITH_FALLBACK_KEY is defined but too short to be used.
	 *
	 * @return bool
	 */
	public static function constant_too_short() {
		foreach ( self::KEY_CONSTANTS as $name ) {
			if ( defined( $name ) ) {
				return null === self::constant_material();
			}
		}
		return false;
	}

	/**
	 * Encrypt a password for a given slot.
	 *
	 * @param string $plaintext Password.
	 * @param string $slot      Account slot ('primary' or 'fallback').
	 * @return string|false Encoded ciphertext, or false if no key / no crypto is available.
	 */
	public static function encrypt( $plaintext, $slot ) {
		if ( ! self::is_available() ) {
			return false;
		}
		$key = self::derive_key( self::current_material() );
		if ( null === $key ) {
			return false;
		}

		try {
			$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
			$box   = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
				(string) $plaintext,
				self::aad( $slot ),
				$nonce,
				$key
			);
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			self::wipe( $key );
		}

		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored password.
	 *
	 * Tries the current key first. If SMTP_MAILER_WITH_FALLBACK_KEY was added after the
	 * password had been stored with the salt-derived key, the salt key is tried
	 * as well and $needs_reencrypt is set so the caller can upgrade the blob.
	 *
	 * @param string $encoded         Stored value.
	 * @param string $slot            Account slot.
	 * @param bool   $needs_reencrypt Set to true when the value should be re-encrypted with the current key.
	 * @return string|null Plaintext password, or null on failure (tampered, wrong key, ...).
	 */
	public static function decrypt( $encoded, $slot, &$needs_reencrypt = false ) {
		$needs_reencrypt = false;

		if ( ! is_string( $encoded ) || '' === $encoded || 0 !== strpos( $encoded, self::PREFIX ) || ! self::is_available() ) {
			return null;
		}

		$raw = base64_decode( substr( $encoded, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$nlen = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if ( false === $raw || strlen( $raw ) <= $nlen + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES ) {
			return null;
		}
		$nonce = substr( $raw, 0, $nlen );
		$box   = substr( $raw, $nlen );

		$plain = self::try_decrypt( $box, $slot, $nonce, self::current_material() );
		if ( null !== $plain ) {
			return $plain;
		}

		// Key upgrade path: stored with salts, constant added later.
		if ( self::SOURCE_CONSTANT === self::key_source() ) {
			$plain = self::try_decrypt( $box, $slot, $nonce, self::salt_material() );
			if ( null !== $plain ) {
				$needs_reencrypt = true;
				return $plain;
			}
		}

		return null;
	}

	/**
	 * Generate a random value suitable for SMTP_MAILER_WITH_FALLBACK_KEY.
	 *
	 * @return string
	 */
	public static function generate_key() {
		return rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/* --------------------------------------------------------------------- */

	/**
	 * @param string      $box      Ciphertext incl. tag.
	 * @param string      $slot     Slot.
	 * @param string      $nonce    Nonce.
	 * @param string|null $material Key material.
	 * @return string|null
	 */
	private static function try_decrypt( $box, $slot, $nonce, $material ) {
		$key = self::derive_key( $material );
		if ( null === $key ) {
			return null;
		}
		try {
			$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $box, self::aad( $slot ), $nonce, $key );
		} catch ( \Throwable $e ) {
			$plain = false;
		} finally {
			self::wipe( $key );
		}
		return ( false === $plain ) ? null : $plain;
	}

	/**
	 * @param string|null $material Key material.
	 * @return string|null 32-byte key.
	 */
	private static function derive_key( $material ) {
		if ( null === $material ) {
			return null;
		}
		// Two-step BLAKE2b: hash the material, then use it as key for the context string (domain separation).
		$ikm = sodium_crypto_generichash( $material, '', 32 );
		$key = sodium_crypto_generichash( self::CONTEXT, $ikm, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES );
		self::wipe( $ikm );
		return $key;
	}

	/** @return string|null */
	private static function current_material() {
		$material = self::constant_material();
		return ( null !== $material ) ? $material : self::salt_material();
	}

	/** @return string|null */
	private static function constant_material() {
		// Former names: SMTP_MAILER_FB_KEY (2.3.x), WP_SMTP_CONFIG_KEY (up to 2.2). Same value -> same key.
		foreach ( self::KEY_CONSTANTS as $name ) {
			if ( defined( $name ) ) {
				$value = constant( $name );
				if ( is_string( $value ) && strlen( $value ) >= self::MIN_KEY_LENGTH ) {
					return 'constant|' . $value;
				}
			}
		}
		return null;
	}

	/**
	 * Name of the former key constant in use, or '' if the current name (or none) is used.
	 *
	 * @return string
	 */
	public static function legacy_constant_name() {
		if ( defined( 'SMTP_MAILER_WITH_FALLBACK_KEY' ) || null === self::constant_material() ) {
			return '';
		}
		foreach ( array_slice( self::KEY_CONSTANTS, 1 ) as $name ) {
			if ( defined( $name ) ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Material from the wp-config.php salts. Rejects missing or placeholder salts,
	 * because wp_salt() would otherwise fall back to values stored in the database.
	 *
	 * @return string|null
	 */
	private static function salt_material() {
		$parts = array();
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY' ) as $name ) {
			if ( ! defined( $name ) ) {
				return null;
			}
			$value = constant( $name );
			if ( ! is_string( $value ) || strlen( $value ) < 32 || false !== strpos( $value, 'put your unique phrase here' ) ) {
				return null;
			}
			$parts[] = $value;
		}
		return 'salts|' . implode( '|', $parts );
	}

	/** @param string $aad_slot Slot. @return string */
	private static function aad( $aad_slot ) {
		return 'wp-smtp-config|' . (string) $aad_slot;
	}

	/** @param string $secret Secret to wipe from memory (best effort). */
	private static function wipe( &$secret ) {
		if ( is_string( $secret ) && function_exists( 'sodium_memzero' ) ) {
			try {
				sodium_memzero( $secret );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// sodium_compat may not support memzero; ignore.
			}
		}
		$secret = null;
	}
}
