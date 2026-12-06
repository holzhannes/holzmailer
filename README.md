# WoodMailer – SMTP with Fallback

Lightweight WordPress SMTP mailer with a fallback server. Small, readable codebase, no external APIs,
no tracking, no upsells.

- WordPress.org: https://wordpress.org/plugins/woodmailer/ (after approval)
- Documentation and changelog: [readme.txt](readme.txt)
- Security review (OWASP Top 10:2025): [SECURITY.md](SECURITY.md)

Further development of [WP SMTP Config](https://wordpress.org/plugins/wp-smtp-config/) 1.2.0 by
Daniel Schröder. Not affiliated with or endorsed by its authors. Licensed under GPL-2.0-or-later.

## Release

1. Bump `Version` in `woodmailer.php` and `Stable tag` in `readme.txt`, add a changelog entry.
2. Commit, then create a GitHub release with the tag `X.Y.Z` (no `v` prefix).
3. The workflow `.github/workflows/deploy.yml` publishes it to WordPress.org.
