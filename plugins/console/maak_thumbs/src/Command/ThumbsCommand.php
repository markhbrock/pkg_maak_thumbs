<?php

/**
 * @package     MaakThumbs
 * @copyright   (C) 2026 Maak IT
 * @license     GNU General Public License version 2 or later
 */

namespace MaakIt\Plugin\Console\MaakThumbs\Command;

\defined('_JEXEC') or die;

use Joomla\Console\Command\AbstractCommand;
use Joomla\Database\DatabaseInterface;
use MaakIt\Plugin\System\MaakThumbs\Thumbnailer;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * One class for the three commands; they share the settings of the system plugin.
 * Works also when the system plugin is disabled (e.g. to make copies before switching it on).
 */
final class ThumbsCommand extends AbstractCommand
{
    public const ACTIONS = [
        'generate' => 'Make the missing image copies for all images in /images',
        'prune'    => 'Remove copies that no image needs any more (deleted or replaced images, old settings)',
        'status'   => 'Show the image library, the number of images and copies, and their disk use',
    ];

    public function __construct(private string $action, private DatabaseInterface $db)
    {
        parent::__construct('maakthumbs:' . $action);
    }

    protected function configure(): void
    {
        $this->setDescription(self::ACTIONS[$this->action]);
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $params = $this->params();
        $thumbs = Thumbnailer::fromParams(JPATH_ROOT, $params);

        if (Thumbnailer::library() === '') {
            $io->error('No WebP support on this server (Imagick or GD with WebP is needed).');

            return 1;
        }

        if ($thumbs->folderPath() === null) {
            $io->error('The copy folder setting is not safe: ' . ($params['folder'] ?? ''));

            return 1;
        }

        if ($this->action === 'generate') {
            $exclude = Thumbnailer::patterns((string) ($params['exclude_paths'] ?? ''));
            $step    = ['offset' => 0, 'done' => false];

            // Slices of 10 seconds, only to show progress; the CLI has no time limit.
            while (!$step['done']) {
                $step = $thumbs->makeAll($step['offset'], 10.0, $exclude);
                $io->writeln(\sprintf('%d of %d images done', $step['offset'], $step['total']));
            }

            foreach (array_unique($thumbs->errors) as $error) {
                $io->warning($error);
            }

            $io->success(\sprintf('%d images got new copies.', $thumbs->made));
        } elseif ($this->action === 'prune') {
            $io->success(\sprintf('%d unused copies removed.', $thumbs->prune()));
        } else {
            $stats = $thumbs->stats();
            $io->definitionList(
                ['Image library' => Thumbnailer::library()],
                ['Source images' => $stats['sources']],
                ['Copies' => $stats['copies']],
                ['Disk use' => round($stats['bytes'] / 1048576, 1) . ' MB'],
                ['Copy folder' => '/' . ($params['folder'] ?? 'thumbs')]
            );
        }

        return 0;
    }

    /**
     * The saved settings of the system plugin.
     */
    private function params(): array
    {
        $db    = $this->db;
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('maak_thumbs'));

        return json_decode((string) $db->setQuery($query)->loadResult(), true) ?: [];
    }
}
