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

# A release (the version has a section in CHANGELOG.md) also writes the files the update server reads:
# changelog.xml (all versions) and updates.xml (this version, with the zip's SHA-512).
grep -q "^## \[$version\]" CHANGELOG.md || exit 0
python3 - "$version" "dist/pkg_maak_thumbs-$version.zip" <<'PY'
import hashlib, html, re, sys

version, zipfile = sys.argv[1:]
repo = 'https://github.com/markhbrock/pkg_maak_thumbs'
raw = 'https://raw.githubusercontent.com/markhbrock/pkg_maak_thumbs/main'
groups = {'Added': 'addition', 'Changed': 'change', 'Fixed': 'fix', 'Removed': 'remove', 'Security': 'security'}

def inline(text):
    # One line of HTML: Joomla's parser turns each text chunk of an <item> into its own item.
    text = html.escape(' '.join(text.split()), quote=False)
    text = re.sub(r'`([^`]+)`', r'<code>\1</code>', text)
    text = re.sub(r'\*\*([^*]+)\*\*', r'<strong>\1</strong>', text)
    return re.sub(r'\[([^\]]+)\]\(([^)]+)\)', r'<a href="\2">\1</a>', text)

def item(text):
    return '            <item><![CDATA[' + inline(text) + ']]></item>'

out = ['<?xml version="1.0" encoding="utf-8"?>', '<changelogs>']
for ver, body in re.findall(r'^## \[(\d+\.\d+\.\d+)\][^\n]*\n(.*?)(?=^## |\Z)', open('CHANGELOG.md').read(), re.M | re.S):
    highlights = body.split('### Highlights', 1)[-1].split('### Technical changes', 1)[0]
    sections = {'note': [p for p in re.split(r'\n\s*\n', highlights.strip()) if p.strip()]}
    for name, part in re.findall(r'^#### (\w+)\n(.*?)(?=^####|^###|\Z)', body, re.M | re.S):
        sections[groups[name]] = re.findall(r'^- (.*?)(?=^- |\Z)', part, re.M | re.S)
    out += ['    <changelog>', '        <element>pkg_maak_thumbs</element>', '        <type>package</type>',
            f'        <version>{ver}</version>']
    for tag, items in sections.items():
        out += [f'        <{tag}>'] + [item(i) for i in items] + [f'        </{tag}>']
    out.append('    </changelog>')
open('changelog.xml', 'w').write('\n'.join(out + ['</changelogs>']) + '\n')

sha = hashlib.sha512(open(zipfile, 'rb').read()).hexdigest()
open('updates.xml', 'w').write(f"""<?xml version="1.0" encoding="utf-8"?>
<updates>
    <update>
        <name>Maak Thumbs</name>
        <description>Responsive WebP copies of site images</description>
        <element>pkg_maak_thumbs</element>
        <type>package</type>
        <version>{version}</version>
        <client>site</client>
        <infourl title="Maak Thumbs {version}">{repo}/releases/tag/v{version}</infourl>
        <downloads>
            <downloadurl type="full" format="zip">{repo}/releases/download/v{version}/pkg_maak_thumbs-{version}.zip</downloadurl>
        </downloads>
        <sha512>{sha}</sha512>
        <changelogurl>{raw}/changelog.xml</changelogurl>
        <targetplatform name="joomla" version="(5|6)\\..*"/>
        <php_minimum>8.1</php_minimum>
    </update>
</updates>
""")
print('changelog.xml, updates.xml')
PY
