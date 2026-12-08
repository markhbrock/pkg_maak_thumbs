<?php

/**
 * @package     MaakThumbs
 * @copyright   (C) 2026 Maak IT
 * @license     GNU General Public License version 2 or later
 */

namespace MaakIt\Plugin\System\MaakThumbs\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Event\Content\ContentPrepareEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use MaakIt\Plugin\System\MaakThumbs\ImgRewriter;
use MaakIt\Plugin\System\MaakThumbs\Thumbnailer;

/**
 * Makes responsive WebP copies of site images and adds srcset/sizes to the HTML.
 * Files in /images never change.
 *
 * The component output and each module are rewritten separately. In the final page HTML the
 * origin of an image is lost, and the Scope settings need it.
 */
final class MaakThumbs extends CMSPlugin implements SubscriberInterface
{
    /** New sources converted per request. The rest keep the original until a later request. */
    private const BUDGET = 5;

    /** Checkbox defaults when the settings were never saved. Keep in step with maak_thumbs.xml. */
    private const DEFAULTS = [
        'views'  => ['blog', 'featured', 'category', 'article'],
        'output' => ['modules', 'inline'],
    ];

    protected $autoloadLanguage = true;

    private ?bool $active = null;

    /** True after the component ran. Content prepared later belongs to modules (e.g. mod_articles). */
    private bool $dispatched = false;

    private ?ImgRewriter $rewriter = null;

    /** The article of a single-article page, from onContentPrepare. Its full image may get a link. */
    private ?object $article = null;

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterDispatch'      => 'rewriteComponent',
            'onAfterRenderModule'  => 'rewriteModule',
            'onContentPrepare'     => 'prepareArticle',
            'onContentPrepareForm' => 'prepareForm',
            'onContentAfterSave'   => 'makeCopiesOnSave',
            'onAjaxMaakthumbs'     => 'ajax',
        ];
    }

    public function rewriteComponent(): void
    {
        $this->dispatched = true;

        if (!$this->active() || !$this->componentEnabled()) {
            return;
        }

        $doc  = $this->getApplication()->getDocument();
        $html = $doc->getBuffer('component');

        if (!\is_string($html) || stripos($html, '<img') === false) {
            return;
        }

        $rewriter           = $this->rewriter();
        $rewriter->priority = true;
        $doc->setBuffer($this->rewriteSegments($html), ['type' => 'component']);
        $rewriter->priority = false;
    }

    public function rewriteModule(Event $event): void
    {
        $module = $event->getArgument('subject');

        if (!\is_object($module) || empty($module->content) || !$this->active() || !$this->has('output', 'modules')) {
            return;
        }

        $module->content = $this->rewriter()->rewrite((string) $module->content, $this->defaultSizes());
    }

    /**
     * Remember the article of a single-article page (for the link to the original), and mark the
     * images in its text. "Images in article text" on: their width attribute gives their sizes.
     * Off: the component pass skips them. The pass removes the mark, so it never reaches the browser.
     */
    public function prepareArticle(ContentPrepareEvent $event): void
    {
        $item = $event->getItem();

        if ($this->dispatched || !str_starts_with($event->getContext(), 'com_content.') || !$this->active() || !$this->componentEnabled()) {
            return;
        }

        if ($event->getContext() === 'com_content.article' && $this->getApplication()->getInput()->getCmd('view') === 'article') {
            $this->article ??= $item;
        }

        if (!empty($item->text)) {
            $mark       = $this->has('output', 'inline') ? ImgRewriter::INLINE : ImgRewriter::SKIP;
            $item->text = (string) preg_replace('/<img\b/i', '<img ' . $mark, $item->text);
        }
    }

    /**
     * Make the copies of the intro and full image when an article is saved, so visitors never wait.
     * No per-request limit here. A problem gives a warning; the save itself always succeeds.
     */
    public function makeCopiesOnSave(AfterSaveEvent $event): void
    {
        if (!(int) $this->params->get('on_save', 1) || !\in_array($event->getContext(), ['com_content.article', 'com_content.form'], true)) {
            return;
        }

        $images = json_decode((string) ($event->getItem()->images ?? ''), true);

        if (!\is_array($images)) {
            return;
        }

        $thumbs = $this->thumbnailer(PHP_INT_MAX);

        foreach (['image_intro', 'image_fulltext'] as $key) {
            if (!empty($images[$key])) {
                $thumbs->copies((string) $images[$key]);
            }
        }

        if ($thumbs->errors !== []) {
            $this->getApplication()->enqueueMessage(Text::sprintf('PLG_SYSTEM_MAAK_THUMBS_SAVE_ERRORS', implode('; ', array_unique($thumbs->errors))), 'warning');
        }
    }

    /**
     * Buttons on the System tab (com_ajax, admin only). "generate" works in slices of about 8 seconds;
     * the browser calls again with the returned offset. Uses the saved settings.
     */
    public function ajax(AjaxEvent $event): void
    {
        $app   = $this->getApplication();
        $input = $app->getInput();

        if (!$app->isClient('administrator') || !Session::checkToken() || !$app->getIdentity()->authorise('core.manage', 'com_plugins')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $thumbs = $this->thumbnailer(PHP_INT_MAX);

        $event->updateEventResult(match ($input->getCmd('action')) {
            'generate' => $thumbs->makeAll($input->getInt('offset'), 8.0, $this->excludePaths()),
            'prune'    => ['count' => $thumbs->prune()],
            'clear'    => ['count' => $thumbs->clear()],
            default    => throw new \InvalidArgumentException('Unknown action', 400),
        });
    }

    /**
     * Article form: add "Enlarge on click" to the full image. Plugin form: show the sizes value
     * of each preset and of an empty default.
     */
    public function prepareForm(PrepareFormEvent $event): void
    {
        $form = $event->getForm();
        $data = (object) $event->getData();

        if ($form->getName() === 'com_content.article') {
            $form->load('<form><fields name="images"><fieldset name="image-full">
                <field name="maakthumbs_enlarge" type="list" default="" label="PLG_SYSTEM_MAAK_THUMBS_ENLARGE_LABEL"
                       description="PLG_SYSTEM_MAAK_THUMBS_ENLARGE_DESC">
                    <option value="">PLG_SYSTEM_MAAK_THUMBS_ENLARGE_AUTO</option>
                    <option value="1">JYES</option>
                    <option value="0">JNO</option>
                </field></fieldset></fields></form>');

            return;
        }

        if ($form->getName() !== 'com_plugins.plugin' || ($data->element ?? '') !== 'maak_thumbs') {
            return;
        }

        $form->setFieldAttribute('sizes_default', 'hint', $this->columnSizes(1), 'params');

        foreach ($form->getXml()->xpath('//field[@name="sizes_rules"]/form/field[@name="layout"]/option') as $option) {
            if (preg_match('/^col(\d)$|^full$/', (string) $option['value'], $m)) {
                $option[0] = Text::_(trim((string) $option)) . ': ' . $this->columnSizes((int) ($m[1] ?? 1));
            }
        }
    }

    /**
     * Blog and featured pages: leading items are full width, the other items use the "# Columns"
     * setting of the menu item (or its inherited value). Other pages use one sizes value.
     *
     * ponytail: finds the containers by the core class names "blog-items" / "items-leading". An
     * override without them gets the column sizes for all images; add a rule per menu item then.
     */
    private function rewriteSegments(string $html): string
    {
        $html     = $this->linkFullImage($html);
        $rewriter = $this->rewriter();
        $default  = $this->defaultSizes();
        $rule     = $this->ruleSizes();
        $columns  = $this->blogColumns();

        if ($rule !== null || $columns === null) {
            return $rewriter->rewrite($html, $rule ?? $default);
        }

        preg_match_all('/<div\b[^>]*\bclass\s*=\s*"[^"]*\bblog-items\b[^"]*"[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE);

        $out   = '';
        $pos   = 0;
        $sizes = $default;

        foreach ($m[0] as [$tag, $offset]) {
            $out  .= $rewriter->rewrite(substr($html, $pos, $offset - $pos), $sizes);
            $sizes = $this->columnSizes(str_contains($tag, 'items-leading') ? 1 : $columns);
            $pos   = $offset;
        }

        return $out . $rewriter->rewrite(substr($html, $pos), $sizes);
    }

    /**
     * Single article: put a link to the original around the full image. "Enlarge on click" in the
     * article decides; on "Auto" the plugin setting decides, and only for images wider than the
     * largest copy (only those lose detail).
     */
    private function linkFullImage(string $html): string
    {
        $images = json_decode((string) ($this->article->images ?? ''), true);
        $src    = \is_array($images) ? (string) ($images['image_fulltext'] ?? '') : '';

        if ($src === '') {
            return $html;
        }

        $link = match ((string) ($images['maakthumbs_enlarge'] ?? '')) {
            '1'     => true,
            '0'     => false,
            default => $this->params->get('full_view', 'link') === 'link' && $this->widerThanCopies($src),
        };

        return $link ? $this->rewriter()->linkOriginal($html, $src, Text::_('PLG_SYSTEM_MAAK_THUMBS_OPEN_ORIGINAL')) : $html;
    }

    private function widerThanCopies(string $src): bool
    {
        $rel    = $this->thumbnailer(0)->relativePath($src, rtrim(Uri::root(true), '/'));
        $size   = $rel !== null ? @getimagesize(JPATH_ROOT . '/' . $rel) : false;
        $widths = array_map('intval', explode(',', (string) $this->params->get('widths', '400,800,1200')));

        return $size !== false && $size[0] > max($widths);
    }

    /**
     * The sizes value for N equal columns, from the "Columns from" breakpoint and the optional
     * maximum content width. 1 column = full width.
     */
    private function columnSizes(int $columns): string
    {
        $columns = max(1, $columns);
        $from    = max(1, (int) $this->params->get('columns_from', 992));
        $max     = max(0, (int) $this->params->get('max_width', 0));
        $parts   = [];

        if ($max > 0) {
            $parts[] = "(min-width: {$max}px) " . (int) ceil($max / $columns) . 'px';
        }

        if ($columns > 1) {
            $parts[] = "(min-width: {$from}px) " . (int) ceil(100 / $columns) . 'vw';
        }

        $parts[] = '100vw';

        return implode(', ', $parts);
    }

    private function defaultSizes(): string
    {
        return trim((string) $this->params->get('sizes_default', '')) ?: $this->columnSizes(1);
    }

    /**
     * The sizes of a rule for the active menu item, or null when there is none.
     */
    private function ruleSizes(): ?string
    {
        $id = (int) ($this->getApplication()->getMenu()->getActive()->id ?? 0);

        foreach ((array) $this->params->get('sizes_rules', []) as $rule) {
            $rule = (array) $rule;

            if ($id === 0 || (int) ($rule['menuitem'] ?? 0) !== $id) {
                continue;
            }

            $layout = (string) ($rule['layout'] ?? 'full');

            if ($layout === 'custom') {
                return trim((string) ($rule['sizes'] ?? '')) ?: $this->defaultSizes();
            }

            return $this->columnSizes($layout === 'full' ? 1 : (int) substr($layout, 3));
        }

        return null;
    }

    /**
     * "# Columns" of the current blog or featured page (menu item value, or the inherited one),
     * or null on other pages.
     */
    private function blogColumns(): ?int
    {
        $input = $this->getApplication()->getInput();
        $view  = $input->getCmd('view');

        if ($input->getCmd('option') !== 'com_content'
            || !($view === 'featured' || ($view === 'category' && str_contains((string) $input->getString('layout'), 'blog')))) {
            return null;
        }

        return max(1, (int) $this->getApplication()->getParams()->get('num_columns', 1));
    }

    /**
     * Site, HTML document, and the menu assignment allows the active menu item.
     */
    private function active(): bool
    {
        if ($this->active !== null) {
            return $this->active;
        }

        $app = $this->getApplication();

        if (!$app->isClient('site') || !$app->getDocument() instanceof HtmlDocument) {
            return $this->active = false;
        }

        $assignment = (int) $this->params->get('assignment', 0);
        $selected   = \in_array((int) ($app->getMenu()->getActive()->id ?? 0), array_map('intval', (array) $this->params->get('menuitems', [])), true);

        return $this->active = match ($assignment) {
            1       => $selected,
            -1      => !$selected,
            default => true,
        };
    }

    /**
     * The view toggles for com_content; "Third-party components" for anything else.
     */
    private function componentEnabled(): bool
    {
        $input = $this->getApplication()->getInput();

        if ($input->getCmd('option') !== 'com_content') {
            return $this->has('output', 'components');
        }

        $view = match ($input->getCmd('view')) {
            'featured' => 'featured',
            'article'  => 'article',
            'category' => str_contains((string) $input->getString('layout'), 'blog') ? 'blog' : 'category',
            default    => null,
        };

        return $view !== null && $this->has('views', $view);
    }

    private function has(string $param, string $value): bool
    {
        $set = $this->params->get($param);

        // ponytail: never saved → defaults. With all boxes unticked Joomla saves nothing, so that also means defaults.
        return \in_array($value, $set === null ? self::DEFAULTS[$param] : (array) $set, true);
    }

    private function thumbnailer(int $budget): Thumbnailer
    {
        return new Thumbnailer(JPATH_ROOT, [
            'widths'    => (string) $this->params->get('widths', '400,800,1200'),
            'quality'   => (int) $this->params->get('quality', 85),
            'min_width' => (int) $this->params->get('min_width', 600),
            'folder'    => (string) $this->params->get('folder', 'thumbs'),
            'budget'    => $budget,
        ]);
    }

    /**
     * @return string[]
     */
    private function excludePaths(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $this->params->get('exclude_paths', '')))));
    }

    private function rewriter(): ImgRewriter
    {
        return $this->rewriter ??= new ImgRewriter(
            $this->thumbnailer(self::BUDGET),
            rtrim(Uri::root(true), '/'),
            $this->excludePaths(),
            array_filter(array_map('trim', explode(',', (string) $this->params->get('exclude_classes', '')))),
        );
    }
}
