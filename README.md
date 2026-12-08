# Maak Thumbs

Joomla package that makes small WebP copies of site images and adds `srcset` and `sizes` to the HTML.

- Editors upload images as usual. The site makes the copies.
- The original files in `/images` never change.
- The admin sets the scope, widths and quality in **System - Maak Thumbs**.
- No database tables. No template edits.

Requires Joomla 5.x or 6.x and PHP 8.1+. Imagick gives the best quality. GD is the fallback.

> Status: in development (v0.x). See issue #1 for the v1 steps.

## Build

```bash
./build.sh    # writes dist/pkg_maak_thumbs-<version>.zip
```

The build fails when a language key is missing in en-GB or nl-NL.

## License

GNU General Public License version 2 or later. See `LICENSE`.
