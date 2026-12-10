# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Preparation for the first public release (v1.0.0) on GitHub and Packagist.

### Added

- GitHub Actions workflow (`.github/workflows/tests.yml`) for public CI: lint
  and PHPUnit across PHP 8.1 to 8.6, plus PHP-CS-Fixer and Psalm.
- PHP 8.6 in the CI test matrix (GitHub and Gitea).
- README guidance on trusting a private-CA mirror on the host and in Docker,
  with a note that none of it is needed when the mirror serves a
  publicly-trusted certificate.

### Changed

- The PHP-CS-Fixer config enables `setUnsupportedPhpVersionAllowed(true)`, so
  `composer check` runs end to end on PHP versions newer than PHP-CS-Fixer
  supports (currently 8.6) instead of stopping before Psalm and the tests.

## [0.1.1] - 2026-07-04

### Fixed

- Resolve the global `COMPOSER_HOME` via Composer's own configuration
  (`Config::get('home')`) rather than re-deriving it from environment variables.
  The hand-rolled lookup fell back to `~/.composer` whenever `XDG_CONFIG_HOME`
  was unset, but Composer defaults to `~/.config/composer` on Linux. A
  globally-installed plugin therefore read the wrong path, found no
  configuration, and stayed inert, most visibly inside a container with the
  host's Composer home mounted at `~/.config/composer`. Added regression
  coverage for the global-config lookup.

## [0.1.0] - 2026-07-04

Initial release.
