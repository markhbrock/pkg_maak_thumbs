<?php

/**
 * @package     MaakThumbs
 * @copyright   (C) 2026 Maak IT
 * @license     GNU General Public License version 2 or later
 */

namespace MaakIt\Plugin\System\MaakThumbs;

\defined('_JEXEC') or die;

/**
 * Adds srcset/sizes to <img> tags of local images. Only the tags change; the rest of the HTML
 * stays byte for byte. A tag that cannot get copies stays exactly as it was.
 *
 * Plain PHP without Joomla calls, so tests/rewriter-test.php runs it directly.
 */
final class ImgRewriter
{
    /** Attribute that onContentPrepare puts on inline images when "Images in article text" is off. */
    public const SKIP = 'data-maak-thumbs-skip';

    /** Attribute that onContentPrepare puts on the other inline images: their width attribute is the shown width. */
    public const INLINE = 'data-maak-thumbs-inline';

    /** Give the next <img> fetchpriority="high" and no lazy loading (when it is rewritten). */
    public bool $priority = false;

    /**
     * @param string[] $excludePaths   fnmatch patterns on the relative path, e.g. "images/logos/*".
     * @param string[] $excludeClasses Classes besides "no-thumb" that keep the original.
     */
    public function __construct(
        private Thumbnailer $thumbs,
        private string $base = '',
        private array $excludePaths = [],
        private array $excludeClasses = [],
    ) {
        $this->excludeClasses[] = 'no-thumb';
    }

    public function rewrite(string $html, string $sizes): string
    {
        if (stripos($html, '<img') === false) {
            return $html;
        }

        return (string) preg_replace_callback('/<img\b[^>]*>/i', fn (array $m): string => $this->tag($m[0], $sizes), $html);
    }

    /**
     * Put a link to the original file around the first <img> of that file that is not in a link yet.
     * Use it before rewrite(): the rewrite then changes only the tag inside the link.
     */
    public function linkOriginal(string $html, string $src, string $label): string
    {
        $rel = $this->thumbs->relativePath($src, $this->base);

        if ($rel === null || !preg_match_all('/<img\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }

        foreach ($m[0] as [$tag, $offset]) {
            $tagSrc = html_entity_decode($this->attributes($tag)['src'] ?? '', ENT_QUOTES | ENT_HTML5);

            if ($this->thumbs->relativePath($tagSrc, $this->base) !== $rel) {
                continue;
            }

            // Already inside <a>…</a>: leave it.
            if (preg_match('/<a\b(?:(?!<\/a>).)*$/is', substr($html, 0, $offset))) {
                return $html;
            }

            $href = $this->base . '/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
            $open = '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_HTML5) . '" class="maak-thumbs-original"'
                . ' aria-label="' . htmlspecialchars($label, ENT_QUOTES | ENT_HTML5) . '" style="cursor: zoom-in">';

            return substr($html, 0, $offset) . $open . $tag . '</a>' . substr($html, $offset + \strlen($tag));
        }

        return $html;
    }

    private function tag(string $tag, string $sizes): string
    {
        // The first <img> takes the priority slot, also when it keeps the original:
        // a later image must not get fetchpriority="high".
        $priority       = $this->priority;
        $this->priority = false;
        $attrs          = $this->attributes($tag);

        if (isset($attrs[self::SKIP])) {
            return $this->strip($tag, self::SKIP);
        }

        $inline = isset($attrs[self::INLINE]);
        $tag    = $inline ? $this->strip($tag, self::INLINE) : $tag;

        if (isset($attrs['srcset']) || isset($attrs['data-original']) || !isset($attrs['src'])) {
            return $tag;
        }

        if (array_intersect(preg_split('/\s+/', $attrs['class'] ?? '', -1, PREG_SPLIT_NO_EMPTY), $this->excludeClasses) !== []) {
            return $tag;
        }

        $src = html_entity_decode($attrs['src'], ENT_QUOTES | ENT_HTML5);
        $rel = $this->thumbs->relativePath($src, $this->base);

        if ($rel === null) {
            return $tag;
        }

        foreach ($this->excludePaths as $pattern) {
            if (fnmatch($pattern, $rel)) {
                return $tag;
            }
        }

        $copies = $this->thumbs->copies($src, $this->base);

        if ($copies === null) {
            return $tag;
        }

        $widths = array_keys($copies['srcset']);
        $middle = $copies['srcset'][$widths[intdiv(\count($widths), 2)]];
        $srcset = implode(', ', array_map(static fn (int $w, string $url): string => "$url {$w}w", $widths, $copies['srcset']));

        $add = ['srcset' => $srcset];

        // An existing sizes attribute (e.g. a fixed-size module image) wins over the page rule.
        if (!isset($attrs['sizes'])) {
            $add['sizes'] = ($inline ? $this->shownSizes($attrs) : null) ?? $sizes;
        }

        if (!isset($attrs['width']) && !isset($attrs['height'])) {
            $add['width']  = (string) $copies['width'];
            $add['height'] = (string) $copies['height'];
        }

        if ($priority) {
            $tag = (string) preg_replace('/\sloading\s*=\s*("lazy"|\'lazy\'|lazy)(?=[\s\/>])/i', '', $tag, 1);

            if (!isset($attrs['fetchpriority'])) {
                $add['fetchpriority'] = 'high';
            }
        } elseif (!isset($attrs['loading'])) {
            $add['loading'] = 'lazy';
        }

        if (!isset($attrs['decoding'])) {
            $add['decoding'] = 'async';
        }

        $tag   = (string) preg_replace('/(\ssrc\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '$1"' . $this->escape($middle) . '"', $tag, 1);
        $extra = '';

        foreach ($add as $name => $value) {
            $extra .= ' ' . $name . '="' . $this->escape($value) . '"';
        }

        return (string) preg_replace('/\s*\/?>$/', $extra . '$0', $tag, 1);
    }

    /**
     * The sizes of an image in article text with a width set by the editor (attribute or style in px):
     * that width, or the full screen width on screens narrower than it.
     */
    private function shownSizes(array $attrs): ?string
    {
        if (preg_match('/^\s*(\d+)\s*(px)?\s*$/i', $attrs['width'] ?? '', $m)
            || preg_match('/(?:^|;)\s*width\s*:\s*(\d+)px/i', html_entity_decode($attrs['style'] ?? ''), $m)) {
            $width = (int) $m[1];

            return $width > 0 ? "(max-width: {$width}px) 100vw, {$width}px" : null;
        }

        return null;
    }

    private function strip(string $tag, string $attribute): string
    {
        return (string) preg_replace('/\s' . $attribute . '(?=[\s\/>])/i', '', $tag, 1);
    }

    /**
     * @return array<string,string> Lower-case attribute names to raw (still entity-encoded) values.
     */
    private function attributes(string $tag): array
    {
        preg_match_all('/([^\s=\/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+)))?/', substr($tag, 4, -1), $m, PREG_SET_ORDER);
        $attrs = [];

        foreach ($m as $a) {
            $attrs[strtolower($a[1])] ??= ($a[2] ?? '') . ($a[3] ?? '') . ($a[4] ?? '');
        }

        return $attrs;
    }

    private function escape(string $value): string
    {
        // $ and \ are special in preg_replace replacements.
        return addcslashes(htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), '\\$');
    }
}
