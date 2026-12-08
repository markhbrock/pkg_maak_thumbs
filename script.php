<?php

/**
 * @package     MaakThumbs
 * @copyright   (C) 2026 Maak IT
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScript;
use Joomla\Database\DatabaseInterface;

class Pkg_Maak_ThumbsInstallerScript extends InstallerScript
{
    protected $minimumPhp = '8.1.0';

    protected $minimumJoomla = '5.0.0';

    /**
     * Uninstall: delete the copy folder when the setting "On uninstall" says so. Runs before
     * the plugin files are removed, so the plugin's own code does the deleting safely.
     */
    public function preflight($type, $parent)
    {
        if ($type !== 'uninstall') {
            return parent::preflight($type, $parent);
        }

        $db     = Factory::getContainer()->get(DatabaseInterface::class);
        $params = json_decode((string) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('maak_thumbs'))
        )->loadResult(), true) ?: [];
        $engine = JPATH_PLUGINS . '/system/maak_thumbs/src/Thumbnailer.php';

        if ((int) ($params['uninstall_delete'] ?? 0) === 1 && is_file($engine)) {
            require_once $engine;
            (new \MaakIt\Plugin\System\MaakThumbs\Thumbnailer(JPATH_ROOT, ['folder' => (string) ($params['folder'] ?? 'thumbs')]))->clear(true);
        }

        return true;
    }

    /**
     * Enable both plugins on first install, so the package works without configuration.
     */
    public function postflight(string $type, InstallerAdapter $parent): void
    {
        if ($type !== 'install') {
            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->whereIn($db->quoteName('folder'), ['system', 'console'], \Joomla\Database\ParameterType::STRING)
            ->where($db->quoteName('element') . ' = ' . $db->quote('maak_thumbs'));
        $db->setQuery($query)->execute();
    }
}
