# SMTP Mailer with fallback

WordPress plugin: send all WordPress email through an SMTP server, configured in the admin, with an
automatic **fallback SMTP account**, encrypted password storage, detailed error diagnostics,
connection test and admin notification when the fallback is used.

- WordPress.org: https://wordpress.org/plugins/smtp-mailer-with-fallback/ (after approval)
- Documentation and changelog: [readme.txt](readme.txt)
- Security review (OWASP Top 10:2025): [SECURITY.md](SECURITY.md)

Fork of [WP SMTP Config](https://wordpress.org/plugins/wp-smtp-config/) 1.2 by Daniel Schröder.
Licensed under GPL-2.0-or-later.

## Release

1. Bump `Version` in `smtp-mailer-with-fallback.php` and `Stable tag` in `readme.txt`, add a changelog entry.
2. Commit, then create a GitHub release with the tag `X.Y.Z` (no `v` prefix).
3. The workflow `.github/workflows/deploy.yml` publishes it to WordPress.org.
