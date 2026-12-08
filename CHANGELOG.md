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
- HTML rewrite (`ImgRewriter`): adds `srcset`, `sizes`, `width`/`height`, `loading`, `decoding` to local `<img>` tags.
  Keeps an existing `sizes`. Skips tags with `srcset`, `data-original`, class `no-thumb` or an excluded class or path.
  The first image in the main content gets `fetchpriority="high"` and no lazy loading.
- Scope: component output (after dispatch) and module output are rewritten separately. Menu assignment,
  view toggles, module images, images in article text, third-party components. Feeds are never touched.
- Sizes: blog and featured pages use the menu item's "# Columns" (or the inherited value); leading
  articles are full width. New settings "Columns from" and "Maximum content width". Rules per menu item
  for exceptions; the preset names show their sizes value. Empty default sizes = full width.
- At most 5 new sources are converted per request.
- `tests/rewriter-test.php`: self-check for the HTML rewrite.
- Images in article text with a width set by the editor (attribute or style in px) get
  `sizes="(max-width: Wpx) 100vw, Wpx"`.
- On save (`onContentAfterSave`, admin and frontend editing): copies of the intro and full image are made
  at once, without the per-request limit. A problem shows a warning; the save always succeeds.
- `build.sh` also checks language keys used in PHP.
