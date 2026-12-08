# Changelog

Each version has two parts:

- **Highlights**: short paragraphs for site admins, in plain language. They answer "what does this
  update give me, and do I need to do anything?". This text is also used for the Joomla update
  changelog, the GitHub release and a blog post.
- **Technical changes**: the full list for developers ([Keep a Changelog](https://keepachangelog.com/)).

Work in progress goes under `[Unreleased]`. A release renames it to the version and date.
Groups under Technical changes: `#### Added`, `#### Changed`, `#### Fixed`, `#### Removed`, `#### Security`.

## [Unreleased]

## [1.0.1] - 2026-12-08

### Highlights

Images that a module or template writes with the full site address (`https://www.example.com/images/...`)
now also get small copies. Before, only addresses that start with `/images/` got them. Images on other
websites are never changed.

### Technical changes
#### Fixed
- `Thumbnailer::relativePath()` accepts a full or protocol-relative URL when its host (and port) is exactly the
  site's own host from `Uri::root()`. Other hosts, longer host names and `user@host` forms stay untouched. The
  console commands have no host and do not need one.

## [1.0.0] - 2026-12-08

### Highlights

Overview pages now load small, sharp WebP copies of your images instead of the large originals.
Editors upload images as before. The site makes the copies itself, and the original files never change.
A news overview loads a fraction of the data it loaded before.

The copies follow your layout. Blog and featured pages use the number of columns of their menu item,
so each screen gets a copy of the right width. An image in the article text with a width set by
the editor gets a copy of that width.

Infographics stay readable: a click on a large article image opens the original file at full size.
Each article can switch this on or off with the new field "Enlarge on click".

When an editor saves an article, the copies are made at once, so visitors never wait for them.
You choose where the plugin works (menu items, page types, modules) in System - Maak Thumbs.

The System tab shows which image library the server uses and how much disk space the copies take.
After you install the plugin, click "Make copies now" once: all images get their copies, and the
first visitors do not wait. "Remove unused copies" cleans up copies of deleted or replaced images.
The same actions also run from the command line (`php cli/joomla.php maakthumbs:generate`, `:prune`,
`:status`), for example in a weekly cron job.

### Technical changes
#### Added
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
- Full view: the full image of an article links to the original file when it is wider than the largest copy
  (setting "Article image click": off / link to original). Article field "Enlarge on click" (auto / yes / no)
  in Images and Links.
- System tab: status (image library, number of sources and copies, disk use, copy folder writable) and the
  buttons Make copies now (in slices of about 8 seconds, with progress), Remove unused copies and Clear all
  copies, through `com_ajax` (admin, CSRF token, `core.manage` on `com_plugins`).
- `Thumbnailer`: `sources()`, `makeAll()`, `prune()` (also removes copies of widths no longer used and old
  `.tmp`/`.lock` files), `clear()` (refuses a symlinked folder), `stats()`.
- `plg_console_maak_thumbs`: `maakthumbs:generate`, `maakthumbs:prune`, `maakthumbs:status`. They use the saved
  settings of the system plugin, also when it is disabled. Exit code 1 without WebP support or with an unsafe
  copy folder. System tab: a note with the commands.
- `Thumbnailer::fromParams()`, `patterns()`, `library()`: shared by both plugins and the status field.
- Install: both plugins are enabled on first install. (An update does not enable a plugin that an admin disabled.)
- Uninstall option: with "Delete copy folder", uninstalling the package removes the copy folder.
- Sizes tab: a visible "How sizes works" note (px, vw, conditions, calc, with an example) and help text
  under the custom sizes field.
