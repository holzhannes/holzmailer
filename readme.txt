=== HolzMailer – SMTP with Fallback ===
Contributors: holzhannes
Tags: smtp, email, mail, fallback, wp_mail
Requires at least: 5.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight SMTP mailer with a fallback server. Small, readable codebase, no external APIs, no tracking, no upsells.

== Description ==

HolzMailer sends all WordPress email through your own SMTP server. If that server is unavailable or rejects the connection, the message is sent again through a second (fallback) SMTP account, so important mail still gets delivered.

= Why "HolzMailer"? =

The name comes from the author's nickname, Holzhannes ("Holz" is German for wood). Like a good piece of wood, the plugin is meant to be:

* Simple – it does the one thing that matters, sending mail via SMTP, without dozens of extra features.
* Solid – the fallback account keeps mail flowing when the primary server fails.

= Based on WP SMTP Config =

HolzMailer is a further development of the plugin "WP SMTP Config" (https://wordpress.org/plugins/wp-smtp-config/), whose last release was version 1.2.0. The author of HolzMailer contributed to WP SMTP Config and continues the idea as a separate plugin under the GPL. Main changes compared to the original:

* Settings are managed in the WordPress admin instead of wp-config.php.
* A second SMTP account can be configured as a fallback.

HolzMailer is not affiliated with or endorsed by the authors of WP SMTP Config.

= Features =

* Primary and fallback SMTP account – the fallback takes over automatically within the same send attempt
* Settings page in the WordPress admin (network admin on multisite)
* Passwords stored encrypted (libsodium) and never shown again in the admin
* Test email and connection test (DNS, TLS, certificate, login, sender address) without sending mail
* Clear error messages with the server response and a hint what to check
* Email notification to administrators when the fallback is used (throttled)
* Small log of fallback uses, failed deliveries and configuration changes
* One-click import of existing WP SMTP Config settings from wp-config.php
* No external services, no tracking, no upsells

= Password security =

* Passwords are encrypted with XChaCha20-Poly1305 (libsodium, authenticated encryption) and are
  never shown again in the admin (write-only field).
* The key is not stored in the database. Recommended: define a dedicated key in wp-config.php:
  `define( 'HOLZMAILER_KEY', '...at least 32 random characters...' );`
  The settings page shows a freshly generated key. Without it, the key is derived from AUTH_KEY and
  SECURE_AUTH_KEY. Switching to HOLZMAILER_KEY later migrates stored passwords automatically.
* The password is put into PHPMailer only immediately before the SMTP transaction and wiped
  afterwards, so other plugins' phpmailer_init callbacks never see it.
* If you change or lose the key, re-enter the passwords.

= For developers =

* Filter `holzmailer_capability` – capability required for the settings page.
* Filter `holzmailer_notification_recipients` – recipients of the fallback notification.
* Action `holzmailer_failover` – fires after an email was delivered through the fallback account.

= Upgrading from "WoodMailer", "SMTP Mailer with fallback" or "WP SMTP Config" =

The plugin folder is now `holzmailer`. Install and activate it, then deactivate and delete the old
plugin. On activation all settings, the encrypted passwords and the log are taken over
automatically. An existing `WP_SMTP_CONFIG_KEY`, `SMTP_MAILER_FB_KEY`,
`SMTP_MAILER_WITH_FALLBACK_KEY` or `WOODMAILER_KEY` keeps working; you may rename it to `HOLZMAILER_KEY` (same value).
Existing `WP_SMTP_*` constants from WP SMTP Config 1.x are used until settings are saved in the
admin; the settings page offers a one-click import.

== Installation ==

1. Upload the `holzmailer` folder to `/wp-content/plugins/` or install the plugin from the plugin directory.
2. Activate the plugin (network-activate on multisite to manage it network-wide).
3. Optional but recommended: add `HOLZMAILER_KEY` to wp-config.php.
4. Go to Settings -> HolzMailer, enter the accounts, send test emails and run the connection test for both accounts.

== Changelog ==

= 2.6.0 =
* Renamed to "HolzMailer – SMTP with Fallback" (slug and text domain `holzmailer`), because WordPress.org
  does not allow plugin names that begin with "woo"; prefixes are now `holzmailer_` / `HolzMailer_` / `HOLZMAILER_`.
* Automatic migration from WoodMailer 2.5, SMTP Mailer with fallback 2.3/2.4 and WP SMTP Config.

= 2.5.2 =
* Translation files are no longer shipped in the plugin package; translations are provided by translate.wordpress.org.

= 2.5.1 =
* Readme: complete feature list.

= 2.5.0 =
* Renamed to "WoodMailer – SMTP with Fallback" (slug and text domain `woodmailer`); prefixes are now
  `woodmailer_` / `WoodMailer_` / `WOODMAILER_`.
* Automatic migration from "SMTP Mailer with fallback" 2.3/2.4 and "WP SMTP Config"; former key
  constants are still accepted.

= 2.4.0 =
* Slug and text domain `smtp-mailer-with-fallback`; GitHub workflows for Plugin Check and deployment.

= 2.3.1 =
* Plugin Check: full prefix for global variables, transients, nonces and form fields.

= 2.3.0 =
* Renamed to "SMTP Mailer with fallback" (slug `smtp-mailer-fb`) for WordPress.org.
* Plugin Check fixes: nonce verification before reading any form data, escaped exception message,
  translators comment, no Update URI header, no manual textdomain loading, tested up to 7.1.

= 2.2.0 =
* New: email notification to all administrators when the fallback account is used, sent through the
  fallback account, with cause, server response and hint of the primary account's failure.
* New: settings for the notification (on/off, maximum frequency); throttled failovers are counted
  and reported in the next notification. The automatic test email bypasses the throttle so the
  notification can be tested; the connection test never sends it.

= 2.1.0 =
* New: detailed error diagnostics with cause, server response and hint (also in the log).
* New: step-by-step connection test (no email is sent) incl. certificate details.
* New: redacted SMTP log for test emails (credentials, base64 credentials and message content removed).
* Fix: a silent server (e.g. STARTTLS selected on port 465) blocked sending for up to 300 seconds
  because PHPMailer's internal SMTP time limit ignored the configured timeout.

= 2.0.0 =
* Settings are managed in the WordPress admin instead of wp-config.php constants.
* New: fallback SMTP account with automatic failover.
* New: encrypted password storage (libsodium), write-only password field.
* New: configurable timeout, per-account test email, event and audit log.
* New: German translation.
* Security: OWASP Top 10:2025 review (see SECURITY.md).
* Requires WordPress 5.5 and PHP 7.4.

= 1.3.0 =
* Code rework, copy button for settings, fixed default sending address.

= 1.2.0 =
* Fixed network admin page, added Reply-To, security validations.

= 1.1.1 =
* Fixed bug with port configuration

= 1.1.0 =
* Added config for custom from address

= 1.0 =
* Initial release
