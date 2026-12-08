# Changelog

## [0.1.0] — 2026-12-08
### Added
- Package skeleton: `pkg_maak_thumbs` with `plg_system_maak_thumbs`.
- Settings tabs: General, Scope, Sizes, Full view, Exclusions, System (en-GB, nl-NL).
- Install script: checks Joomla 5.0+ and PHP 8.1+, enables the plugin on first install.
- `build.sh`: builds the package zip and checks the language files.
- Copy engine (`Thumbnailer`): WebP copies at the configured widths with Imagick (Lanczos) or GD.
  EXIF orientation, metadata stripped, no upscaling, a copy at the source's own width when it is narrower
  than the largest width. Cache key from path, file time and quality. Lock and atomic write per source.
  Guards: path must stay inside `/images`, megapixel limit, GD memory check, unsafe copy folder names refused.
- `tests/thumbnailer-test.php`: self-check for the copy engine.
