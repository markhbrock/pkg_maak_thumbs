# Maak Thumbs

Joomla package that makes small WebP copies of site images and adds `srcset` and `sizes` to the HTML.

- Editors upload images as usual. The site makes the copies.
- The original files in `/images` never change.
- The admin sets the scope, widths and quality in **System - Maak Thumbs**.
- No database tables. No template edits.

Requires Joomla 5.x or 6.x and PHP 8.1+. Imagick gives the best quality. GD is the fallback.

> Status: in development (v0.x). See issue #1 for the v1 steps.

## Command line

```bash
php cli/joomla.php maakthumbs:generate   # make the missing copies (after a large upload)
php cli/joomla.php maakthumbs:prune      # remove unused copies (weekly cron job)
php cli/joomla.php maakthumbs:status     # library, numbers, disk use
```

## Build

```bash
./build.sh    # writes dist/pkg_maak_thumbs-<version>.zip
```

The build fails when a language key is missing in en-GB or nl-NL.

## Test

```bash
php tests/thumbnailer-test.php    # needs PHP 8.1+ with Imagick and/or GD (WebP)
php tests/rewriter-test.php
```

The test makes its own images in a temp folder. It runs every case with each available engine and compares GD with Imagick for all 8 EXIF orientations.

## Release

1. Set the same `<version>` in `pkg_maak_thumbs.xml` and in both plugin manifests.
2. In `CHANGELOG.md`, add `## [x.y.z] - YYYY-MM-DD` under `## [Unreleased]` and move the entries to it.
3. Run `./build.sh`. For a version with a CHANGELOG section, it also writes `changelog.xml` and `updates.xml` (with the SHA-512 of the zip).
4. Commit, merge to `main`, then publish the zip that this build made:
   ```bash
   sed -n '/^## \[x.y.z\]/,/^### Technical/p' CHANGELOG.md | sed '1d;$d' > /tmp/notes.md
   gh release create vx.y.z dist/pkg_maak_thumbs-x.y.z.zip --target main --title "Maak Thumbs x.y.z" --notes-file /tmp/notes.md
   ```
   Do not run `./build.sh` again between steps 3 and 4: a new zip has a new SHA-512.

Sites find the update through `updates.xml` on `main`. Joomla shows the Highlights under System → Update → Extensions → Changelog.

## License

GNU General Public License version 2 or later. See `LICENSE`.
