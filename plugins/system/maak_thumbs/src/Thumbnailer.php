<?php

/**
 * @package     MaakThumbs
 * @copyright   (C) 2026 Maak IT
 * @license     GNU General Public License version 2 or later
 */

namespace MaakIt\Plugin\System\MaakThumbs;

\defined('_JEXEC') or die;

/**
 * Makes WebP copies of images in /images at fixed widths.
 *
 * Plain PHP without Joomla calls, so tests/thumbnailer-test.php runs it directly.
 * No method throws: on any problem the result is null, the reason goes to $errors,
 * and the caller keeps the original <img>.
 */
final class Thumbnailer
{
    /** Change this when the resize code changes, so old copies are replaced. */
    private const VERSION = 1;

    private const TYPES = ['jpg', 'jpeg', 'png', 'webp'];

    /** Folder names the copy folder must never use. */
    private const RESERVED = [
        'administrator', 'api', 'cache', 'cli', 'components', 'images', 'includes', 'installation',
        'language', 'layouts', 'libraries', 'media', 'modules', 'plugins', 'templates', 'tmp',
    ];

    /** @var string[] Reasons why a source was skipped, for the log and the status tab. */
    public array $errors = [];

    /** Sources converted by this instance (for the progress of "Make copies now"). */
    public int $made = 0;

    private string $root;

    private string $imagesDir;

    /** @var int[] Ascending, unique. */
    private array $widths;

    private int $quality;

    private int $minWidth;

    private string $folder;

    private string $engine;

    private int $maxPixels;

    /** Sources this instance may still convert. Existing copies do not count. */
    private int $budget;

    /** The site's own host[:port]; full URLs on other hosts are never touched. */
    private string $host;

    /**
     * @param string $root     Site root (JPATH_ROOT).
     * @param array  $settings widths (int[]|string), quality, min_width, folder,
     *                         engine (auto|imagick|gd), max_pixels, budget.
     */
    public function __construct(string $root, array $settings = [])
    {
        $this->root      = rtrim($root, '/');
        $this->imagesDir = (string) realpath($this->root . '/images');

        $widths = $settings['widths'] ?? [400, 800, 1200];
        $widths = \is_array($widths) ? $widths : explode(',', (string) $widths);
        $widths = array_filter(array_map('intval', $widths), static fn (int $w): bool => $w > 0);
        sort($widths);
        $this->widths = array_values(array_unique($widths));

        $this->quality  = max(1, min(100, (int) ($settings['quality'] ?? 85)));
        $this->minWidth = max(1, (int) ($settings['min_width'] ?? 600));
        $this->folder   = (string) ($settings['folder'] ?? 'thumbs');
        $this->budget   = (int) ($settings['budget'] ?? PHP_INT_MAX);
        $this->host     = strtolower((string) ($settings['host'] ?? ''));

        $engine = $settings['engine'] ?? 'auto';

        if ($engine === 'auto') {
            $engine = self::imagickWebp() ? 'imagick' : 'gd';
        }

        $this->engine = $engine;

        // Imagick keeps pixels outside PHP's memory_limit. GD does not, so GD also gets a memory check.
        $this->maxPixels = (int) ($settings['max_pixels'] ?? 50_000_000);
    }

    /**
     * An instance from the plugin settings (as saved in #__extensions.params).
     */
    public static function fromParams(string $root, array $params, int $budget = PHP_INT_MAX): self
    {
        return new self($root, [
            'widths'    => (string) ($params['widths'] ?? '400,800,1200'),
            'quality'   => (int) ($params['quality'] ?? 85),
            'min_width' => (int) ($params['min_width'] ?? 600),
            'folder'    => (string) ($params['folder'] ?? 'thumbs'),
            'budget'    => $budget,
            'host'      => (string) ($params['host'] ?? ''),
        ]);
    }

    /**
     * The "Excluded paths" setting as a list of fnmatch patterns.
     *
     * @return string[]
     */
    public static function patterns(string $lines): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $lines))));
    }

    /**
     * The image library, for status displays: "Imagick 3.8.1", "GD", or "" (no WebP).
     */
    public static function library(): string
    {
        return match (true) {
            self::imagickWebp() => 'Imagick ' . phpversion('imagick'),
            self::gdWebp()      => 'GD',
            default             => '',
        };
    }

    public static function imagickWebp(): bool
    {
        return class_exists(\Imagick::class) && \in_array('WEBP', \Imagick::queryFormats('WEBP'), true);
    }

    public static function gdWebp(): bool
    {
        return \function_exists('imagewebp');
    }

    public function engine(): string
    {
        return $this->engine;
    }

    /**
     * The copies of one image, made now if needed and the budget allows it.
     *
     * @param string $src  An <img> src or an intro/full image value: "/images/a b.jpg",
     *                     "images/a%20b.jpg", "images/a.jpg#joomlaImage://...".
     * @param string $base Site base path for URLs (Uri::root(true)), e.g. "" or "/sub".
     *
     * @return array{width:int, height:int, srcset:array<int,string>}|null Null: keep the original.
     */
    public function copies(string $src, string $base = ''): ?array
    {
        try {
            return $this->doCopies($src, rtrim($base, '/'));
        } catch (\Throwable $e) {
            $this->errors[] = $src . ': ' . $e->getMessage();

            return null;
        }
    }

    /**
     * The relative path ("images/...") of a src, or null when it is not a local image of a supported type.
     */
    public function relativePath(string $src, string $base = ''): ?string
    {
        $path = preg_replace('/[#?].*$/s', '', trim($src));
        $path = rawurldecode((string) $path);

        // A full URL counts only on the site's own host (host[:port], exact match).
        if (preg_match('~^(?:https?:)?//([^/]*)(.*)$~is', $path, $m)) {
            if ($this->host === '' || strcasecmp($m[1], $this->host) !== 0) {
                return null;
            }

            $path = $m[2];
        }

        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, \strlen($base));
        }

        $path = ltrim($path, '/');

        if (!str_starts_with($path, 'images/') || str_contains($path, "\0")) {
            return null;
        }

        return \in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::TYPES, true) ? $path : null;
    }

    /**
     * The copy folder as an absolute path, or null when the setting is not safe.
     */
    public function folderPath(): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $this->folder) || \in_array(strtolower($this->folder), self::RESERVED, true)) {
            return null;
        }

        return $this->root . '/' . $this->folder;
    }

    /**
     * All source images in /images, relative ("images/..."), sorted. Symlinked folders are not followed.
     *
     * @param string[] $exclude fnmatch patterns on the relative path.
     *
     * @return string[]
     */
    public function sources(array $exclude = []): array
    {
        if ($this->imagesDir === '') {
            return [];
        }

        $out = [];
        $all = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->imagesDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        foreach ($all as $file) {
            if (!$file->isFile() || !\in_array(strtolower($file->getExtension()), self::TYPES, true)) {
                continue;
            }

            $rel = 'images/' . substr($file->getPathname(), \strlen($this->imagesDir) + 1);

            foreach ($exclude as $pattern) {
                if (fnmatch($pattern, $rel)) {
                    continue 2;
                }
            }

            $out[] = $rel;
        }

        sort($out);

        return $out;
    }

    /**
     * Make the copies of all sources, from $offset on, until $seconds have passed.
     * Call again with the returned offset until done is true.
     *
     * @param string[] $exclude
     *
     * @return array{offset:int, total:int, made:int, done:bool}
     */
    public function makeAll(int $offset, float $seconds, array $exclude = []): array
    {
        $sources = $this->sources($exclude);
        $total   = \count($sources);
        $start   = microtime(true);
        $i       = max(0, $offset);

        // At least one source per call, so a slow source cannot stop the progress.
        for (; $i < $total && ($i === $offset || microtime(true) - $start < $seconds); $i++) {
            $this->copies($sources[$i]);
        }

        return ['offset' => $i, 'total' => $total, 'made' => $this->made, 'done' => $i >= $total];
    }

    /**
     * Delete copies that no current source needs: deleted or replaced sources, old settings, widths
     * no longer used. Also old .tmp/.lock files (older than an hour) and empty folders.
     *
     * @return int Number of deleted copies.
     */
    public function prune(): int
    {
        $folder = $this->safeFolder();

        if ($folder === null) {
            return 0;
        }

        $keep = [];

        foreach ($this->sources() as $rel) {
            $plan = $this->plan($rel);

            foreach ($plan['targets'] ?? [] as $w) {
                $keep["$folder/{$plan['stem']}-$w.webp"] = true;
            }
        }

        $deleted = 0;

        foreach ($this->walk($folder) as $path => $info) {
            if ($info->isDir()) {
                @rmdir($path); // only works when empty

                continue;
            }

            $ext = strtolower($info->getExtension());

            if ($ext === 'webp' && !isset($keep[$path])) {
                $deleted += (int) @unlink($path);
            } elseif (($ext === 'tmp' || $ext === 'lock') && $info->getMTime() < time() - 3600) {
                @unlink($path);
            }
        }

        return $deleted;
    }

    /**
     * Delete all copies. The folder and its index.html stay unless $folderToo.
     *
     * @return int Number of deleted copies.
     */
    public function clear(bool $folderToo = false): int
    {
        $folder = $this->safeFolder();

        if ($folder === null) {
            return 0;
        }

        $deleted = 0;

        foreach ($this->walk($folder) as $path => $info) {
            if ($info->isDir()) {
                @rmdir($path);
            } elseif ($folderToo || $path !== "$folder/index.html") {
                $deleted += (int) (@unlink($path) && $info->getExtension() === 'webp');
            }
        }

        if ($folderToo) {
            @rmdir($folder);
        }

        return $deleted;
    }

    /**
     * @return array{sources:int, copies:int, bytes:int}
     */
    public function stats(): array
    {
        $copies = 0;
        $bytes  = 0;
        $folder = $this->safeFolder();

        foreach ($folder !== null ? $this->walk($folder) : [] as $info) {
            if ($info->isFile() && strtolower($info->getExtension()) === 'webp') {
                $copies++;
                $bytes += $info->getSize();
            }
        }

        return ['sources' => \count($this->sources()), 'copies' => $copies, 'bytes' => $bytes];
    }

    private function doCopies(string $src, string $base): ?array
    {
        $rel  = $this->relativePath($src, $base);
        $plan = $rel !== null ? $this->plan($rel) : null;

        if ($plan === null) {
            return null;
        }

        ['file' => $file, 'width' => $width, 'height' => $height, 'stem' => $stem, 'targets' => $targets] = $plan;

        $dir     = $this->root . '/' . $this->folder . '/' . \dirname($stem);
        $name    = basename($stem);
        $missing = array_filter($targets, static fn (int $w): bool => !is_file("$dir/$name-$w.webp"));

        if ($missing !== []) {
            if ($this->budget < 1 || !$this->make($file, $dir, $name, $missing, $width, $height)) {
                return null;
            }

            $this->budget--;
            $this->made++;
        }

        $url    = $base . '/' . $this->folder . '/' . implode('/', array_map('rawurlencode', explode('/', $stem)));
        $srcset = [];

        foreach ($targets as $w) {
            $srcset[$w] = "$url-$w.webp";
        }

        return ['width' => $width, 'height' => $height, 'srcset' => $srcset];
    }

    /**
     * What a source gets: its file, size, copy name (stem, relative to the copy folder) and widths.
     * Null when it gets no copies.
     *
     * @return array{file:string, width:int, height:int, stem:string, targets:int[]}|null
     */
    private function plan(string $rel): ?array
    {
        if ($this->widths === []) {
            return null;
        }

        if ($this->folderPath() === null) {
            $this->errors[] = 'Unsafe copy folder: ' . $this->folder;

            return null;
        }

        // Path safety: the real file must sit inside /images (no "..", no symlink out).
        $file = realpath($this->root . '/' . $rel);

        if ($file === false || $this->imagesDir === '' || !str_starts_with($file, $this->imagesDir . '/') || !is_file($file)) {
            return null;
        }

        $info = @getimagesize($file);

        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            $this->errors[] = $rel . ': not a readable image';

            return null;
        }

        [$width, $height] = $info;

        if ($width < $this->minWidth) {
            return null;
        }

        if ($width * $height > $this->maxPixels) {
            $this->errors[] = $rel . ": too large ({$width}×{$height})";

            return null;
        }

        $hash = substr(md5($rel . '|' . filemtime($file) . '|' . $this->quality . '|' . self::VERSION), 0, 8);

        return [
            'file'    => $file,
            'width'   => $width,
            'height'  => $height,
            'stem'    => $this->stem($rel) . '-' . $hash,
            'targets' => $this->targets($width),
        ];
    }

    /**
     * The copy folder when it is safe to delete in: a valid name, and a real folder (not a symlink).
     */
    private function safeFolder(): ?string
    {
        $folder = $this->folderPath();

        return $folder !== null && is_dir($folder) && !is_link($folder) ? $folder : null;
    }

    /**
     * Files and folders below $dir, deepest first, keyed by path. Symlinks are not followed.
     *
     * @return iterable<string, \SplFileInfo>
     */
    private function walk(string $dir): iterable
    {
        return new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );
    }

    /**
     * Configured widths below the source width. When the source is not wider than the
     * largest width, the source width itself is the largest copy. Never upscale.
     *
     * @return int[]
     */
    private function targets(int $width): array
    {
        $targets = array_values(array_filter($this->widths, static fn (int $w): bool => $w < $width));

        if ($width <= end($this->widths)) {
            $targets[] = $width;
        }

        return $targets;
    }

    /**
     * "images/news/A b.jpg" → "news/A-b": safe names in a tree like /images. The hash
     * in the file name keeps two sources apart that get the same safe name.
     */
    private function stem(string $rel): string
    {
        $path  = substr($rel, \strlen('images/'));
        $parts = explode('/', \dirname($path));
        $parts = array_filter($parts, static fn (string $p): bool => $p !== '.' && $p !== '');
        $parts[] = pathinfo($path, PATHINFO_FILENAME);

        return implode('/', array_map(
            static fn (string $p): string => trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $p), '-.') ?: 'x',
            $parts
        ));
    }

    /**
     * Decode the source once and write all missing widths. A lock per source stops two
     * requests from doing the same work: the second one gives up and keeps the original.
     *
     * @param int[] $widths
     */
    private function make(string $file, string $dir, string $name, array $widths, int $width, int $height): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $this->errors[] = "Cannot create $dir";

            return false;
        }

        $this->guardFolder();

        $lock = @fopen("$dir/$name.lock", 'c');

        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return false;
        }

        try {
            $write = function (string $target, callable $save): bool {
                $tmp = $target . '.' . getmypid() . '.tmp';

                if (!$save($tmp) || !@rename($tmp, $target)) {
                    @unlink($tmp);

                    return false;
                }

                return true;
            };

            return $this->engine === 'imagick'
                ? $this->makeImagick($file, $dir, $name, $widths, $write)
                : $this->makeGd($file, $dir, $name, $widths, $width, $height, $write);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink("$dir/$name.lock");
        }
    }

    private function makeImagick(string $file, string $dir, string $name, array $widths, callable $write): bool
    {
        $image = new \Imagick($file);
        $image->autoOrient();

        if ($image->getImageColorspace() === \Imagick::COLORSPACE_CMYK) {
            $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
        }

        $image->stripImage();

        foreach ($widths as $w) {
            $copy = clone $image;

            if ($copy->getImageWidth() > $w) {
                $copy->resizeImage($w, 0, \Imagick::FILTER_LANCZOS, 1);
            }

            $copy->setImageFormat('webp');
            $copy->setImageCompressionQuality($this->quality);
            $ok = $write("$dir/$name-$w.webp", static fn (string $tmp): bool => $copy->writeImage('webp:' . $tmp));
            $copy->clear();

            if (!$ok) {
                $this->errors[] = "$name-$w.webp: write failed";

                return false;
            }
        }

        $image->clear();

        return true;
    }

    private function makeGd(string $file, string $dir, string $name, array $widths, int $width, int $height, callable $write): bool
    {
        // ponytail: rough GD estimate (≈5 bytes per pixel for source + copy); raise memory_limit or use Imagick for more.
        $limit = $this->bytes((string) ini_get('memory_limit'));

        if ($limit > 0 && memory_get_usage() + $width * $height * 5 > $limit) {
            $this->errors[] = "$name: too large for GD memory ({$width}×{$height})";

            return false;
        }

        $source = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => @imagecreatefromjpeg($file),
            'png'         => @imagecreatefrompng($file),
            'webp'        => @imagecreatefromwebp($file),
            default       => false,
        };

        if ($source === false) {
            $this->errors[] = "$name: GD cannot read the source";

            return false;
        }

        $source = $this->orientGd($source, $file);
        $srcW   = imagesx($source);
        $srcH   = imagesy($source);

        foreach ($widths as $w) {
            $w    = min($w, $srcW);
            $h    = max(1, (int) round($srcH * $w / $srcW));
            $copy = imagecreatetruecolor($w, $h);
            imagealphablending($copy, false);
            imagesavealpha($copy, true);
            imagecopyresampled($copy, $source, 0, 0, 0, 0, $w, $h, $srcW, $srcH);
            $ok = $write("$dir/$name-$w.webp", fn (string $tmp): bool => imagewebp($copy, $tmp, $this->quality));

            if (!$ok) {
                $this->errors[] = "$name-$w.webp: write failed";

                return false;
            }
        }


        return true;
    }

    /**
     * GD ignores the EXIF orientation. Rotate/flip as Imagick::autoOrient() does.
     */
    private function orientGd(\GdImage $image, string $file): \GdImage
    {
        if (!\function_exists('exif_read_data') || !preg_match('/\.jpe?g$/i', $file)) {
            return $image;
        }

        $orientation = (int) (@exif_read_data($file)['Orientation'] ?? 1);

        // Turn first (imagerotate turns counter-clockwise), then mirror. The order matters for 5 and 7.
        $angle = match ($orientation) {
            3, 4    => 180,
            5, 6    => -90,
            7, 8    => 90,
            default => 0,
        };

        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0) ?: $image;
        }

        if (\in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /**
     * Write index.html in the copy folder once, so the web server shows no file list.
     */
    private function guardFolder(): void
    {
        $index = $this->root . '/' . $this->folder . '/index.html';

        if (!is_file($index)) {
            @file_put_contents($index, '<!DOCTYPE html><title></title>');
        }
    }

    private function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtolower(substr(trim($value), -1))) {
            'g'     => $number << 30,
            'm'     => $number << 20,
            'k'     => $number << 10,
            default => $number,
        };
    }
}
