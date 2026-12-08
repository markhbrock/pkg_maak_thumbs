#!/usr/bin/env bash
# Build dist/pkg_maak_thumbs-<version>.zip. Fails on a missing language key or a client name.
set -euo pipefail
cd "$(dirname "$0")"

version=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' pkg_maak_thumbs.xml)
plugin=plugins/system/maak_thumbs

# Every PLG_/PKG_ key used in a manifest must exist in every language file of its extension.
fail=0
for ini in "$plugin"/language/*/plg_system_maak_thumbs.ini; do
    for key in $(grep -rohE 'PLG_SYSTEM_MAAK_THUMBS(_[A-Z0-9]+)*' "$plugin"/maak_thumbs.xml "$plugin"/src | sort -u); do
        grep -q "^$key=" "$ini" || { echo "missing $key in $ini"; fail=1; }
    done
done
for ini in language/*/pkg_maak_thumbs.sys.ini; do
    for key in $(grep -ohE 'PKG_MAAK_THUMBS(_[A-Z0-9]+)*' pkg_maak_thumbs.xml | sort -u); do
        grep -q "^$key=" "$ini" || { echo "missing $key in $ini"; fail=1; }
    done
done
# This repo is public: no client names. Extend the pattern in .client-names (not committed).
if [ -f .client-names ] && git grep --untracked -qiEf .client-names -- . ':!.client-names'; then
    git grep --untracked -niEf .client-names -- . ':!.client-names'; fail=1
fi
[ "$fail" = 0 ] || exit 1

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/pkg/packages" dist
(cd "$plugin" && zip -rq "$tmp/pkg/packages/plg_system_maak_thumbs.zip" . -x '*.DS_Store')
cp -r pkg_maak_thumbs.xml script.php language "$tmp/pkg/"
rm -f "dist/pkg_maak_thumbs-$version.zip"
(cd "$tmp/pkg" && zip -rq "$OLDPWD/dist/pkg_maak_thumbs-$version.zip" .)
echo "dist/pkg_maak_thumbs-$version.zip"
