#!/usr/bin/env bash
# Build dist/pkg_maak_thumbs-<version>.zip. Fails on a missing language key or a client name.
set -euo pipefail
cd "$(dirname "$0")"

version=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' pkg_maak_thumbs.xml)
plugins="system console"

# Every language key used in a manifest or in PHP must exist in every language file of its extension.
fail=0
for group in $plugins; do
    dir=plugins/$group/maak_thumbs
    prefix="PLG_$(echo "$group" | tr a-z A-Z)_MAAK_THUMBS"
    for ini in "$dir"/language/*/plg_"$group"_maak_thumbs.ini; do
        for key in $(grep -rohE "$prefix(_[A-Z0-9]+)*" "$dir"/maak_thumbs.xml "$dir"/src | sort -u); do
            grep -q "^$key=" "$ini" || { echo "missing $key in $ini"; fail=1; }
        done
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
for group in $plugins; do
    (cd plugins/$group/maak_thumbs && zip -rq "$tmp/pkg/packages/plg_${group}_maak_thumbs.zip" . -x '*.DS_Store')
done
cp -r pkg_maak_thumbs.xml script.php language "$tmp/pkg/"
rm -f "dist/pkg_maak_thumbs-$version.zip"
(cd "$tmp/pkg" && zip -rq "$OLDPWD/dist/pkg_maak_thumbs-$version.zip" .)
echo "dist/pkg_maak_thumbs-$version.zip"
