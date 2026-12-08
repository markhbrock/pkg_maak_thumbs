<?php

/**
 * @package     MaakThumbs
 * @copyright   (C) 2026 Maak IT
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use MaakIt\Plugin\System\MaakThumbs\Extension\MaakThumbs;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $plugin = new MaakThumbs(
                    $container->get(DispatcherInterface::class),
                    (array) PluginHelper::getPlugin('system', 'maak_thumbs')
                );
                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            }
        );
    }
};
