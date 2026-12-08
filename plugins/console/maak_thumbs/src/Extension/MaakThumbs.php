<?php

/**
 * @package     MaakThumbs
 * @copyright   (C) 2026 Maak IT
 * @license     GNU General Public License version 2 or later
 */

namespace MaakIt\Plugin\Console\MaakThumbs\Extension;

\defined('_JEXEC') or die;

use Joomla\Application\ApplicationEvents;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;
use MaakIt\Plugin\Console\MaakThumbs\Command\ThumbsCommand;

/**
 * Adds maakthumbs:generate, maakthumbs:prune and maakthumbs:status to cli/joomla.php.
 */
final class MaakThumbs extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    public static function getSubscribedEvents(): array
    {
        return [ApplicationEvents::BEFORE_EXECUTE => 'registerCommands'];
    }

    public function registerCommands(): void
    {
        foreach (array_keys(ThumbsCommand::ACTIONS) as $action) {
            $this->getApplication()->addCommand(new ThumbsCommand($action, $this->getDatabase()));
        }
    }
}
