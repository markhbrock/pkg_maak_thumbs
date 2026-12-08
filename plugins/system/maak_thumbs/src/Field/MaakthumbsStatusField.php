<?php

/**
 * @package     MaakThumbs
 * @copyright   (C) 2026 Maak IT
 * @license     GNU General Public License version 2 or later
 */

namespace MaakIt\Plugin\System\MaakThumbs\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use MaakIt\Plugin\System\MaakThumbs\Thumbnailer;

/**
 * System tab: image library, counts and disk use, and the buttons Make copies now /
 * Remove unused copies / Clear all copies (com_ajax, see MaakThumbs::ajax()).
 */
final class MaakthumbsStatusField extends FormField
{
    protected $type = 'MaakthumbsStatus';

    /** Strings for the button script (full keys, so build.sh can check them). */
    private const JS_KEYS = [
        'PLG_SYSTEM_MAAK_THUMBS_CONFIRM_CLEAR',
        'PLG_SYSTEM_MAAK_THUMBS_PROGRESS',
        'PLG_SYSTEM_MAAK_THUMBS_DONE_MAKE',
        'PLG_SYSTEM_MAAK_THUMBS_DONE_PRUNE',
        'PLG_SYSTEM_MAAK_THUMBS_DONE_CLEAR',
        'PLG_SYSTEM_MAAK_THUMBS_FAILED',
    ];

    protected function getInput(): string
    {
        $folder = (string) ($this->form->getValue('folder', 'params') ?: 'thumbs');
        $thumbs = new Thumbnailer(JPATH_ROOT, [
            'folder' => $folder,
            'widths' => (string) ($this->form->getValue('widths', 'params') ?: '400,800,1200'),
        ]);
        $stats  = $thumbs->stats();
        $path   = $thumbs->folderPath();
        $ok     = $path !== null && (is_dir($path) ? is_writable($path) : is_writable(JPATH_ROOT));
        $library = Thumbnailer::library();
        $engine  = match (true) {
            str_starts_with($library, 'Imagick') => [true, Text::sprintf('PLG_SYSTEM_MAAK_THUMBS_ENGINE_IMAGICK', substr($library, 8))],
            $library === 'GD'                    => [true, Text::_('PLG_SYSTEM_MAAK_THUMBS_ENGINE_GD')],
            default                              => [false, Text::_('PLG_SYSTEM_MAAK_THUMBS_ENGINE_NONE')],
        };

        foreach (self::JS_KEYS as $key) {
            Text::script($key);
        }

        Factory::getApplication()->getDocument()->getWebAssetManager()->addInlineScript($this->script(), [], ['type' => 'module'], ['core']);

        $e    = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $rows = [
            Text::_('PLG_SYSTEM_MAAK_THUMBS_STATUS_ENGINE') => ($engine[0] ? '' : '⚠ ') . $engine[1],
            Text::_('PLG_SYSTEM_MAAK_THUMBS_STATUS_SOURCES') => (string) $stats['sources'],
            Text::_('PLG_SYSTEM_MAAK_THUMBS_STATUS_COPIES')  => (string) $stats['copies'],
            Text::_('PLG_SYSTEM_MAAK_THUMBS_STATUS_DISK')    => HTMLHelper::_('number.bytes', $stats['bytes']),
            Text::_('PLG_SYSTEM_MAAK_THUMBS_STATUS_FOLDER')  => '/' . $folder . ($ok ? '' : ' ⚠ ' . Text::_('PLG_SYSTEM_MAAK_THUMBS_STATUS_NOT_WRITABLE')),
        ];

        $html = '<div class="maakthumbs-status" data-url="' . $e(Route::_('index.php?option=com_ajax&group=system&plugin=maakthumbs&format=json', false))
            . '" data-token="' . $e(Session::getFormToken()) . '"><table class="table table-sm w-auto mb-2"><tbody>';

        foreach ($rows as $label => $value) {
            $html .= '<tr><th scope="row" class="fw-normal pe-4">' . $e($label) . '</th><td>' . $e($value) . '</td></tr>';
        }

        $html .= '</tbody></table><p class="form-text">' . $e(Text::_('PLG_SYSTEM_MAAK_THUMBS_STATUS_NOTE')) . '</p>'
            . '<div class="d-flex flex-wrap gap-2">'
            . '<button type="button" class="btn btn-primary" data-maakthumbs-action="generate">' . $e(Text::_('PLG_SYSTEM_MAAK_THUMBS_MAKE_NOW')) . '</button>'
            . '<button type="button" class="btn btn-outline-secondary" data-maakthumbs-action="prune">' . $e(Text::_('PLG_SYSTEM_MAAK_THUMBS_PRUNE')) . '</button>'
            . '<button type="button" class="btn btn-outline-danger" data-maakthumbs-action="clear">' . $e(Text::_('PLG_SYSTEM_MAAK_THUMBS_CLEAR')) . '</button>'
            . '</div><p class="maakthumbs-result mt-2 mb-0" role="status" aria-live="polite"></p></div>';

        return $html;
    }

    /**
     * Button handler. "Make copies now" calls the server again with the next offset until all
     * sources are done, so no single request runs into the PHP time limit.
     */
    private function script(): string
    {
        return <<<'JS'
const t = (key, ...args) => args.reduce((s, a) => s.replace(/%[ds]/, a), Joomla.Text._('PLG_SYSTEM_MAAK_THUMBS_' + key));
document.querySelectorAll('.maakthumbs-status [data-maakthumbs-action]').forEach((button) => {
  button.addEventListener('click', async () => {
    const box = button.closest('.maakthumbs-status');
    const out = box.querySelector('.maakthumbs-result');
    const action = button.dataset.maakthumbsAction;
    if (action === 'clear' && !window.confirm(t('CONFIRM_CLEAR'))) return;
    box.querySelectorAll('button').forEach((b) => { b.disabled = true; });
    let offset = 0;
    let made = 0;
    try {
      for (;;) {
        const body = new FormData();
        body.append('action', action);
        body.append('offset', offset);
        body.append(box.dataset.token, '1');
        const response = await fetch(box.dataset.url, { method: 'POST', body });
        const json = await response.json();
        if (!json.success) throw new Error(json.message || response.status);
        const data = json.data;
        if (action === 'prune') { out.textContent = t('DONE_PRUNE', data.count); break; }
        if (action === 'clear') { out.textContent = t('DONE_CLEAR', data.count); break; }
        made += data.made;
        offset = data.offset;
        out.textContent = data.done ? t('DONE_MAKE', made) : t('PROGRESS', data.offset, data.total);
        if (data.done) break;
      }
    } catch (error) {
      out.textContent = t('FAILED', error.message);
    }
    box.querySelectorAll('button').forEach((b) => { b.disabled = false; });
  });
});
JS;
    }
}
