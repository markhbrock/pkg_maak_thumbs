<?php

/**
 * @package     MaakThumbs
 * @copyright   (C) 2026 Maak IT
 * @license     GNU General Public License version 2 or later
 */

namespace MaakIt\Plugin\System\MaakThumbs\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;

/**
 * Makes responsive WebP copies of site images and adds srcset/sizes to the HTML.
 * Files in /images never change.
 */
final class MaakThumbs extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        // Engine, rewrite and on-save events come in the next steps.
        return [];
    }
}
