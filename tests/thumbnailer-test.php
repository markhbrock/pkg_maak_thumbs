<?php

/**
 * Self-check for Thumbnailer. Needs PHP 8.1+ with Imagick and/or GD (WebP).
 * Runs every case with each available engine, in a temp folder. Exit code 1 on a failure.
 *
 * Run: php tests/thumbnailer-test.php
 */

\define('_JEXEC', 1);

require __DIR__ . '/../plugins/system/maak_thumbs/src/Thumbnailer.php';

use MaakIt\Plugin\System\MaakThumbs\Thumbnailer;

$failures = 0;

function check(bool $ok, string $message): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $message . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

/** A JPEG (or PNG) with four coloured quarters, so orientation and scaling can be checked. */
function fixture(string $path, int $w, int $h, int $orientation = 1): void
{
    if (class_exists(Imagick::class)) {
        $img = new Imagick();
        $img->newImage($w, $h, 'white');
        $draw = new ImagickDraw();
        foreach ([[0, 0, 'red'], [1, 0, 'lime'], [0, 1, 'blue']] as [$x, $y, $c]) {
            $draw->setFillColor($c);
            $draw->rectangle($x * $w / 2, $y * $h / 2, ($x + 1) * $w / 2 - 1, ($y + 1) * $h / 2 - 1);
        }
        $img->drawImage($draw);
        $img->setImageFormat(pathinfo($path, PATHINFO_EXTENSION) === 'png' ? 'png' : 'jpeg');
        $img->writeImage($path);

        if ($orientation !== 1) {
            // Imagick does not write the orientation tag. Insert a minimal EXIF block after the JPEG SOI marker.
            $tiff = "MM\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnNn', 0x0112, 3, 1, $orientation) . "\x00\x00" . pack('N', 0);
            $app1 = "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\x00\x00" . $tiff;
            $jpeg = file_get_contents($path);
            file_put_contents($path, substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2));
        }

        return;
    }

    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    imagefilledrectangle($img, 0, 0, intdiv($w, 2) - 1, intdiv($h, 2) - 1, imagecolorallocate($img, 255, 0, 0));
    imagefilledrectangle($img, intdiv($w, 2), 0, $w - 1, intdiv($h, 2) - 1, imagecolorallocate($img, 0, 255, 0));
    imagefilledrectangle($img, 0, intdiv($h, 2), intdiv($w, 2) - 1, $h - 1, imagecolorallocate($img, 0, 0, 255));
    pathinfo($path, PATHINFO_EXTENSION) === 'png' ? imagepng($img, $path) : imagejpeg($img, $path, 95);
}

/** The colour name of the pixel at (fx, fy) as fractions of a WebP file's size. */
function colourAt(string $webp, float $fx, float $fy): string
{
    $img = imagecreatefromwebp($webp);
    $rgb = imagecolorat($img, (int) (imagesx($img) * $fx), (int) (imagesy($img) * $fy));
    $c   = [($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255];

    return match (true) {
        min($c) > 200         => 'white',
        $c[0] > 200           => 'red',
        $c[1] > 200           => 'lime',
        $c[2] > 200           => 'blue',
        default               => implode(',', $c),
    };
}

function webpSize(string $file): array
{
    return array_slice(getimagesize($file) ?: [0, 0], 0, 2);
}

function rrmdir(string $dir): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

$engines = array_keys(array_filter(['imagick' => Thumbnailer::imagickWebp(), 'gd' => Thumbnailer::gdWebp() && function_exists('imagecreatefromjpeg')]));
check($engines !== [], 'at least one engine (Imagick or GD with WebP) is available: ' . implode(', ', $engines));
check(function_exists('imagecreatefromwebp'), 'GD can read WebP (needed by this test to check the copies)');

$orientationResults = [];

foreach ($engines as $engine) {
    echo PHP_EOL . "== $engine ==" . PHP_EOL;
    $root = sys_get_temp_dir() . "/maakthumbs-test-$engine-" . getmypid();
    mkdir("$root/images/sub dir", 0777, true);
    file_put_contents("$root/configuration.php", '<?php // secret');
    fixture("$root/images/photo.jpg", 3000, 2000);
    fixture("$root/images/person.jpg", 960, 640);
    fixture("$root/images/small.jpg", 500, 300);
    fixture("$root/images/sub dir/a b.jpg", 1600, 900);
    fixture("$root/images/alpha.png", 900, 600);
    file_put_contents("$root/images/corrupt.jpg", 'not an image');
    file_put_contents("$root/images/logo.svg", '<svg xmlns="http://www.w3.org/2000/svg"/>');
    symlink("$root/configuration.php", "$root/images/link.jpg");
    $checksums = [];
    foreach (glob("$root/images/*.*") as $f) {
        $checksums[$f] = md5_file($f);
    }

    $t = new Thumbnailer($root, ['engine' => $engine]);
    check($t->engine() === $engine, "engine is $engine");

    // Large photo: three configured widths, correct sizes, 3:2 kept.
    $r = $t->copies('/images/photo.jpg');
    check($r !== null && array_keys($r['srcset']) === [400, 800, 1200], 'photo 3000×2000 → 400, 800, 1200');
    check($r !== null && $r['width'] === 3000 && $r['height'] === 2000, 'photo reports its own width and height');
    $file = $r ? $root . $r['srcset'][800] : '';
    check(is_file($file) && webpSize($file) === [800, 533], 'photo 800w copy is 800×533 WebP');
    check(is_file($file) && colourAt($file, .1, .1) === 'red' && colourAt($file, .9, .9) === 'white', 'photo copy keeps the picture the right way round');
    check(str_starts_with($r['srcset'][400] ?? '', '/thumbs/photo-'), 'copy URL is in /thumbs');

    // Source narrower than the largest width: its own width is the largest copy.
    $r = $t->copies('images/person.jpg');
    check($r !== null && array_keys($r['srcset']) === [400, 800, 960], 'person 960×640 → 400, 800, 960');

    // Too small, wrong type, broken, missing, outside /images.
    check($t->copies('images/small.jpg') === null, 'source below minimum width → original');
    check($t->copies('images/logo.svg') === null, 'SVG → original');
    check($t->copies('images/corrupt.jpg') === null, 'corrupt file → original, no exception');
    check($t->copies('images/missing.jpg') === null, 'missing file → original');
    check($t->copies('images/../configuration.php') === null, '".." out of /images → original');
    check($t->copies('images/link.jpg') === null, 'symlink out of /images → original');
    check($t->copies('https://example.com/images/photo.jpg') === null, 'external URL → original');

    // Spaces, URL encoding, Joomla's #joomlaImage suffix, a base path.
    $a = $t->copies('/images/sub%20dir/a%20b.jpg');
    $b = $t->copies('images/sub dir/a b.jpg#joomlaImage://local-images/sub dir/a b.jpg?width=1600&height=900');
    $c = (new Thumbnailer($root, ['engine' => $engine]))->copies('/site/images/sub%20dir/a%20b.jpg', '/site');
    check($a !== null && $a === $b, 'space in name: encoded and #joomlaImage forms give the same copies');
    check($a !== null && str_contains($a['srcset'][400], '/thumbs/sub-dir/a-b-'), 'copy names are URL-safe');
    check($c !== null && str_starts_with($c['srcset'][400], '/site/thumbs/'), 'base path is kept in copy URLs');

    // Full URLs: only the site's own host (e.g. modules that print Uri::root() . $image).
    $h = new Thumbnailer($root, ['engine' => $engine, 'host' => 'example.test']);
    check($h->copies('https://example.test/images/photo.jpg') !== null, 'own host, full URL → copies');
    check($h->copies('//example.test/site/images/photo.jpg', '/site') !== null, 'own host, protocol-relative with base → copies');
    check($h->copies('https://other.test/images/photo.jpg') === null, 'other host → original');
    check($h->copies('https://example.test.evil.test/images/photo.jpg') === null, 'host that only starts with ours → original');
    check($h->copies('https://example.test@evil.test/images/photo.jpg') === null, 'user@host trick → original');
    check($t->copies('https://example.test/images/photo.jpg') === null, 'no host setting → full URL stays original');

    // PNG with transparency.
    $r = $t->copies('images/alpha.png');
    check($r !== null && is_file($root . $r['srcset'][400]), 'PNG → WebP copies');

    // Cache key: same file → same copies; new mtime or new quality → new names.
    $first = $t->copies('images/photo.jpg')['srcset'][400] ?? '';
    $mtime = filemtime($root . $first);
    clearstatcache();
    check(($t->copies('images/photo.jpg')['srcset'][400] ?? '') === $first && filemtime($root . $first) === $mtime, 'second call reuses the copies');
    touch("$root/images/photo.jpg", time() + 10);
    clearstatcache();
    check(($t->copies('images/photo.jpg')['srcset'][400] ?? $first) !== $first, 'replaced image (new mtime) → new copies');
    $q = (new Thumbnailer($root, ['engine' => $engine, 'quality' => 70]))->copies('images/photo.jpg');
    check($q !== null && $q['srcset'][400] !== ($t->copies('images/photo.jpg')['srcset'][400] ?? ''), 'other quality → new copies');

    // Budget: only N sources are converted per instance. Existing copies are still returned.
    fixture("$root/images/new1.jpg", 1000, 700);
    fixture("$root/images/new2.jpg", 1000, 700);
    $limited = new Thumbnailer($root, ['engine' => $engine, 'budget' => 1]);
    check($limited->copies('images/new1.jpg') !== null, 'budget 1: first new source is converted');
    check($limited->copies('images/new2.jpg') === null, 'budget 1: second new source → original');
    check($limited->copies('images/person.jpg') !== null, 'budget 1: existing copies still used');

    // Megapixel guard and a busy lock.
    check((new Thumbnailer($root, ['engine' => $engine, 'max_pixels' => 500_000]))->copies('images/new2.jpg') === null, 'source above the megapixel limit → original');
    fixture("$root/images/locked.jpg", 1000, 700);
    $probe = (new Thumbnailer($root, ['engine' => $engine]))->copies('images/new1.jpg')['srcset'][400];
    $lockDir = dirname($root . $probe);
    $hash = substr(md5('images/locked.jpg|' . filemtime("$root/images/locked.jpg") . '|85|1'), 0, 8);
    $lock = fopen("$lockDir/locked-$hash.lock", 'c');
    flock($lock, LOCK_EX);
    check((new Thumbnailer($root, ['engine' => $engine]))->copies('images/locked.jpg') === null, 'source locked by another request → original');
    flock($lock, LOCK_UN);
    fclose($lock);
    check((new Thumbnailer($root, ['engine' => $engine]))->copies('images/locked.jpg') !== null, 'after the lock is free → copies made');

    // Unsafe copy folder settings.
    foreach (['images', 'cache', '../x', 'a/b', ''] as $bad) {
        check((new Thumbnailer($root, ['engine' => $engine, 'folder' => $bad]))->copies('images/photo.jpg') === null, "copy folder \"$bad\" is refused");
    }

    // No temp or lock files left, index.html present, /images unchanged.
    $left = array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/thumbs", FilesystemIterator::SKIP_DOTS))), static fn ($f) => preg_match('/\.(tmp|lock)$/', $f->getFilename()));
    check($left === [], 'no .tmp or .lock files left in /thumbs');
    check(is_file("$root/thumbs/index.html"), '/thumbs/index.html exists');
    check(array_map('md5_file', array_combine(array_keys($checksums), array_keys($checksums))) === $checksums, 'files in /images unchanged (content)');

    // Sources, batch, stats, prune, clear (on a fresh folder so earlier cases do not count).
    $m = new Thumbnailer($root, ['engine' => $engine, 'folder' => 'copies']);
    $all = $m->sources();
    check(in_array('images/sub dir/a b.jpg', $all, true) && !in_array('images/logo.svg', $all, true) && $all === array_values(array_unique($all)), 'sources(): images incl. subfolders, no SVG');
    check(!in_array('images/photo.jpg', $m->sources(['images/photo*']), true), 'sources(): exclude pattern');
    $step = ['offset' => 0, 'done' => false]; $calls = 0;
    while (!$step['done'] && $calls < 100) { $step = $m->makeAll($step['offset'], 0.0); $calls++; }
    check($step['done'] && $calls === $step['total'] && $calls === count($all), "makeAll() with no time: one source per call, done after {$calls} calls");
    $stats = $m->stats();
    check($stats['sources'] === count($all) && $stats['copies'] > 0 && $stats['bytes'] > 0, "stats(): {$stats['sources']} sources, {$stats['copies']} copies, {$stats['bytes']} bytes");
    check($m->prune() === 0, 'prune() keeps all current copies');
    unlink("$root/images/new2.jpg");
    $narrow = new Thumbnailer($root, ['engine' => $engine, 'folder' => 'copies', 'widths' => [400, 800]]);
    $before = $narrow->stats()['copies'];
    $pruned = $narrow->prune();
    $r = $narrow->copies('images/photo.jpg');
    check($pruned > 0 && glob("$root/copies/new2-*") === [], "prune(): copies of a deleted source removed ($pruned removed)");
    check(glob("$root/copies/photo-*-1200.webp") === [] && $r !== null && is_file($root . str_replace('/thumbs/', '/copies/', $r['srcset'][800])), 'prune(): width no longer configured removed, current widths kept');
    touch("$root/copies/old.lock", time() - 7200);
    touch("$root/copies/new.lock");
    $narrow->prune();
    check(!is_file("$root/copies/old.lock") && is_file("$root/copies/new.lock"), 'prune(): old .lock removed, recent .lock kept');
    $cleared = $m->clear();
    check($cleared > 0 && $m->stats()['copies'] === 0 && is_file("$root/copies/index.html"), "clear(): all copies removed ($cleared), index.html kept");
    $m->clear(true);
    check(!is_dir("$root/copies"), 'clear(true): folder removed');
    symlink("$root/images", "$root/linked");
    check((new Thumbnailer($root, ['engine' => $engine, 'folder' => 'linked']))->clear(true) === 0 && is_file("$root/images/photo.jpg"), 'clear() refuses a symlinked copy folder');
    unlink("$root/linked");

    // EXIF orientation 1–8: remember the corners of each result, compared across engines below.
    if (class_exists(Imagick::class)) {
        $o = new Thumbnailer($root, ['engine' => $engine, 'min_width' => 1, 'widths' => [100]]);
        for ($n = 1; $n <= 8; $n++) {
            fixture("$root/images/orient-$n.jpg", 300, 200, $n);
            $r = $o->copies("images/orient-$n.jpg");
            $f = $r ? $root . end($r['srcset']) : '';
            $orientationResults[$engine][$n] = is_file($f) ? [webpSize($f), colourAt($f, .1, .1), colourAt($f, .9, .1), colourAt($f, .1, .9)] : null;
        }
        check((exif_read_data("$root/images/orient-6.jpg")['Orientation'] ?? 0) === 6, 'test fixture carries EXIF orientation 6');
        check(($orientationResults[$engine][6][0][1] ?? 0) > ($orientationResults[$engine][6][0][0] ?? 0), 'orientation 6 (landscape file) → portrait copy');
    }

    if ($t->errors !== []) {
        echo '     logged: ' . implode(' | ', $t->errors) . PHP_EOL;
    }

    rrmdir($root);
}

if (isset($orientationResults['imagick'], $orientationResults['gd'])) {
    echo PHP_EOL . '== GD vs Imagick ==' . PHP_EOL;
    for ($n = 1; $n <= 8; $n++) {
        check($orientationResults['gd'][$n] !== null && $orientationResults['gd'][$n] === $orientationResults['imagick'][$n], "orientation $n: GD matches Imagick");
    }
}

echo PHP_EOL . ($failures === 0 ? 'All checks passed.' : "$failures check(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
