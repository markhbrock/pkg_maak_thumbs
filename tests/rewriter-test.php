<?php

/**
 * Self-check for ImgRewriter (with a real Thumbnailer in a temp folder).
 * Needs PHP 8.1+ with Imagick and/or GD (WebP). Exit code 1 on a failure.
 *
 * Run: php tests/rewriter-test.php
 */

\define('_JEXEC', 1);

require __DIR__ . '/../plugins/system/maak_thumbs/src/Thumbnailer.php';
require __DIR__ . '/../plugins/system/maak_thumbs/src/ImgRewriter.php';

use MaakIt\Plugin\System\MaakThumbs\ImgRewriter;
use MaakIt\Plugin\System\MaakThumbs\Thumbnailer;

$failures = 0;

function check(bool $ok, string $message, string $got = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $message . ($ok || $got === '' ? '' : PHP_EOL . "     got: $got") . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

function jpeg(string $path, int $w, int $h): void
{
    $img = imagecreatetruecolor($w, $h);
    imagejpeg($img, $path, 80);
}

$root = sys_get_temp_dir() . '/maakthumbs-rewriter-' . getmypid();
mkdir("$root/images/logos", 0777, true);
jpeg("$root/images/photo.jpg", 2000, 1000);
jpeg("$root/images/a b.jpg", 960, 640);
jpeg("$root/images/small.jpg", 300, 200);
jpeg("$root/images/logos/logo.jpg", 1000, 500);

$new = static fn (): ImgRewriter => new ImgRewriter(new Thumbnailer($root), '', ['images/logos/*'], ['keep-me']);
$rw  = $new();
$S   = '(min-width: 992px) 34vw, 100vw';

// Basic rewrite.
$out = $rw->rewrite('<p>x</p><img src="/images/photo.jpg" alt="A $1 \\ photo"><p>y</p>', $S);
preg_match('/srcset="([^"]*)"/', $out, $srcset);
check(str_starts_with($out, '<p>x</p><img ') && str_ends_with($out, '><p>y</p>'), 'HTML around the tag is unchanged', $out);
check(preg_match('#^/thumbs/photo-[0-9a-f]{8}-400\.webp 400w, \S+-800\.webp 800w, \S+-1200\.webp 1200w$#', $srcset[1] ?? '') === 1, 'srcset lists 400w, 800w, 1200w', $out);
check(preg_match('#src="/thumbs/photo-[0-9a-f]{8}-800\.webp"#', $out) === 1, 'src is the middle width', $out);
check(str_contains($out, 'sizes="(min-width: 992px) 34vw, 100vw"'), 'sizes added', $out);
check(str_contains($out, 'width="2000" height="1000"'), 'width/height of the original added', $out);
check(str_contains($out, 'loading="lazy"') && str_contains($out, 'decoding="async"'), 'loading="lazy" and decoding="async" added', $out);
check(str_contains($out, 'alt="A $1 \\ photo"'), 'alt with $ and \\ unchanged', $out);

// Existing attributes are kept, not doubled.
$out = $rw->rewrite('<img src="images/photo.jpg" sizes="130px" width="130" height="65" loading="eager" decoding="sync" />', $S);
check(str_contains($out, 'sizes="130px"') && substr_count($out, 'sizes=') === 1, 'existing sizes kept', $out);
check(substr_count($out, 'width=') === 1 && substr_count($out, 'loading=') === 1 && substr_count($out, 'decoding=') === 1, 'existing width/loading/decoding kept', $out);
check(str_ends_with($out, ' />'), 'self-closing tag stays self-closing', $out);

// Skips: tag stays byte for byte.
foreach ([
    'existing srcset'  => '<img src="/images/photo.jpg" srcset="/x.jpg 1x">',
    'data-original'    => '<img src="/images/photo.jpg" data-original="/images/photo.jpg">',
    'class no-thumb'   => '<img class="a no-thumb" src="/images/photo.jpg">',
    'excluded class'   => '<img class="keep-me" src="/images/photo.jpg">',
    'excluded path'    => '<img src="/images/logos/logo.jpg">',
    'small source'     => '<img src="/images/small.jpg">',
    'external image'   => '<img src="https://example.com/images/photo.jpg">',
    'no src'           => '<img alt="x">',
    'SVG'              => '<img src="/images/x.svg">',
] as $case => $tag) {
    check($rw->rewrite($tag, $S) === $tag, "$case → tag unchanged", $rw->rewrite($tag, $S));
}

// Skip marker from onContentPrepare: removed, nothing else changes.
check($rw->rewrite('<img ' . ImgRewriter::SKIP . ' src="/images/photo.jpg">', $S) === '<img src="/images/photo.jpg">', 'skip mark removed, tag otherwise unchanged');

// Inline image with a width set by the editor: sizes from that width. The mark never stays.
$out = $rw->rewrite('<img ' . ImgRewriter::INLINE . ' src="/images/photo.jpg" width="386" height="193">', $S);
check(str_contains($out, 'sizes="(max-width: 386px) 100vw, 386px"') && !str_contains($out, 'data-maak'), 'inline width="386" → sizes from that width, mark removed', $out);
$out = $rw->rewrite('<img ' . ImgRewriter::INLINE . ' src="/images/photo.jpg" style="float: left; width: 250px;">', $S);
check(str_contains($out, 'sizes="(max-width: 250px) 100vw, 250px"'), 'inline style width: 250px → sizes from that width', $out);
$out = $rw->rewrite('<img ' . ImgRewriter::INLINE . ' src="/images/photo.jpg" width="50%">', $S);
check(str_contains($out, 'sizes="' . $S . '"'), 'inline width in % → page sizes', $out);
$out = $rw->rewrite('<img src="/images/photo.jpg" width="386">', $S);
check(str_contains($out, 'sizes="' . $S . '"'), 'width without inline mark (e.g. intro image) → page sizes', $out);
check($rw->rewrite('<img ' . ImgRewriter::INLINE . ' src="/images/small.jpg">', $S) === '<img src="/images/small.jpg">', 'inline image without copies: only the mark is removed');

// Other spellings of the same image.
check(str_contains($rw->rewrite("<IMG SRC='/images/a%20b.jpg'>", $S), '960w'), 'upper case, single quotes, %20 in name');
check(str_contains($rw->rewrite('<img src="images/a b.jpg#joomlaImage://local-images/a b.jpg?width=960&amp;height=640">', $S), '960w'), '#joomlaImage suffix with &amp;');

// Priority: only the first rewritten image, lazy loading removed there.
$rw           = $new();
$rw->priority = true;
$out          = $rw->rewrite('<img src="/images/photo.jpg" loading="lazy"><img src="/images/a b.jpg">', $S);
$tags         = preg_match_all('/<img[^>]*>/', $out, $m) ? $m[0] : [];
check(!str_contains($tags[0] ?? '', 'loading=') && str_contains($tags[0] ?? '', 'fetchpriority="high"'), 'first image: fetchpriority="high", no lazy loading', $tags[0] ?? '');
check(str_contains($tags[1] ?? '', 'loading="lazy"') && !str_contains($tags[1] ?? '', 'fetchpriority'), 'next image: lazy, no fetchpriority', $tags[1] ?? '');

$rw           = $new();
$rw->priority = true;
$first        = '<img src="/images/small.jpg" loading="lazy">';
$out          = $rw->rewrite($first . '<img src="/images/photo.jpg">', $S);
check(str_starts_with($out, $first), 'first image without copies: unchanged, but it takes the priority slot', $out);
check(!str_contains($out, 'fetchpriority'), 'a later image does not get fetchpriority', $out);

// Link to the original (full view).
$L   = 'Open the image at full size';
$fig = '<figure class="item-image"><img src="images/photo.jpg#joomlaImage://local-images/photo.jpg?width=2000&amp;height=1000" alt="x"></figure>';
$out = $rw->linkOriginal($fig, 'images/photo.jpg#joomlaImage://local-images/photo.jpg?width=2000&height=1000', $L);
check($out === '<figure class="item-image"><a href="/images/photo.jpg" class="maak-thumbs-original" aria-label="' . $L . '" style="cursor: zoom-in"><img src="images/photo.jpg#joomlaImage://local-images/photo.jpg?width=2000&amp;height=1000" alt="x"></a></figure>', 'full image gets a link to the original', $out);
check(str_contains($rw->rewrite($out, $S), 'srcset=') && str_contains($rw->rewrite($out, $S), 'href="/images/photo.jpg"'), 'rewrite after linking: copies inside, link to the original kept');
$linked = '<a href="/x"><img src="/images/photo.jpg"></a>';
check($rw->linkOriginal($linked, 'images/photo.jpg', $L) === $linked, 'image already in a link → unchanged');
check($rw->linkOriginal('<img src="/images/a b.jpg">', 'images/photo.jpg', $L) === '<img src="/images/a b.jpg">', 'other image → unchanged');
check(str_contains($rw->linkOriginal('<img src="/images/a%20b.jpg">', 'images/a b.jpg', $L), 'href="/images/a%20b.jpg"'), 'space in name → encoded href');

// No <img>: same string back.
$html = '<div class="x">no images here</div>';
check($rw->rewrite($html, $S) === $html, 'HTML without <img> unchanged');

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($root);

echo PHP_EOL . ($failures === 0 ? 'All checks passed.' : "$failures check(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
