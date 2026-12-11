# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.0] - 2026-12-11

First public release, on GitHub and Packagist. Earlier versions were private
pre-releases.

### Added

- `fallback` option (or `COMPOSER_MIRROR_FALLBACK`), off by default. When on, a
  mirror outage no longer stops `composer update` or `composer require`: the
  plugin warns, and packages come from `packagist.org` instead. Leave it off if
  the mirror also hosts private packages. `composer audit` still fails during an
  outage, as Composer normally does.

### Fixed

- The README claimed that projects kept resolving through `packagist.org` while
  the mirror was down, which was not true. They now can, with `fallback` on.
- The README suggested Private Packagist as a mirror, despite warning against
  hosts with private packages.

## [1.0.0] - 2026-12-10

### Added

- GitHub Actions workflow (`.github/workflows/tests.yml`) for public CI: lint
  and PHPUnit across PHP 8.1 to 8.6, plus PHP-CS-Fixer and Psalm.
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
