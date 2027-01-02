<?php declare(strict_types=1);

namespace App\Command\Photo;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Image\HiddenPhoto\PublicPhotoImages;
use App\Criticalmass\Imagine\Rendition\ClosedPlaceImages;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Raeumt public/media/cache/gallery_photo_* auf: Jede Fassung, deren Name nicht
 * das aktuelle Bild eines oeffentlichen Fotos ist, wandert ins private
 * Verzeichnis (photo.hidden_directory). Das trifft Fassungen geloeschter,
 * deaktivierter und eingeschraenkter Fotos und solcher aus abgeschalteten
 * Staedten, die Fassungen alter Namen nach dem Drehen oder Zensieren (backupName) und verwaiste Dateien (F16, F17, F27),
 * ausserdem die unverschwommenen Fassungen von Fotos, die vor Gaesten
 * verschwimmen.
 *
 * Titelbilder von Staedten und Tourbilder folgen derselben Regel (ClosedPlaceImages).
 *
 * Die Namensliste je Filter ist nur eine Vorauswahl. Vor jedem Verschieben und,
 * beim Zurueckholen, auch danach gilt der Stand der Datenbank: Waehrend des Laufs
 * werden Fotos ein- und ausgeblendet.
 *
 * Es wird nichts geloescht: Fuer rund 1.000 Fotos ist die Liip-Fassung die
 * einzige erhaltene Kopie. Idempotent und mit --dry-run gefahrlos.
 */
#[AsCommand(
    name: 'criticalmass:photos:conceal-renditions',
    description: 'Move Liip renditions of non-public photos out of public/media/cache (and back for public ones)',
)]
class ConcealPhotoRenditionsCommand extends Command
{
    public function __construct(
        private readonly HiddenPhotoCache $hiddenPhotoCache,
        private readonly PublicPhotoImages $publicPhotoImages,
        private readonly ClosedPlaceImages $closedPlaceImages,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report what would be moved');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $failed = 0;
        $rows = [];

        foreach ($this->hiddenPhotoCache->publicGalleryFilterDirectories() as $filter => $directory) {
            $publicNames = $this->publicPhotoImages->names($filter);
            $candidates = 0;
            $moved = 0;

            foreach (new \DirectoryIterator($directory) as $file) {
                if (!$file->isFile() || $file->isLink() || isset($publicNames[$file->getFilename()])) {
                    continue;
                }

                ++$candidates;

                if ($dryRun) {
                    $output->writeln(sprintf('%s/%s', $filter, $file->getFilename()), OutputInterface::VERBOSITY_VERBOSE);

                    continue;
                }

                if ($this->publicPhotoImages->contains($file->getFilename(), $filter)) {
                    continue;
                }

                if ($this->hiddenPhotoCache->concealRendition($filter, $file->getFilename())) {
                    ++$moved;
                } else {
                    ++$failed;
                }
            }

            $rows[] = [$filter, $candidates, $dryRun ? '-' : $moved];
        }

        $io->table(['Filter', 'Not public', 'Moved'], $rows);

        // Gegenrichtung: Ein Foto, das ohne Doctrine (etwa per SQL) wieder
        // eingeblendet wurde, bekaeme seine Fassungen sonst nie zurueck — fuer
        // Fotos ohne Original waere es dann dauerhaft eine 404.
        $revealRows = [];

        foreach ($this->hiddenPhotoCache->privateGalleryFilterDirectories() as $filter => $directory) {
            $publicNames = $this->publicPhotoImages->names($filter);
            $candidates = 0;
            $moved = 0;

            foreach (new \DirectoryIterator($directory) as $file) {
                if (!$file->isFile() || $file->isLink() || !isset($publicNames[$file->getFilename()])) {
                    continue;
                }

                ++$candidates;

                if (!$dryRun && $this->reveal($filter, $file->getFilename())) {
                    ++$moved;
                }
            }

            $revealRows[] = [$filter, $candidates, $dryRun ? '-' : $moved];
        }

        $io->table(['Filter', 'Private but public photo', 'Moved back'], $revealRows);

        $io->writeln(sprintf($dryRun ? 'City and ride images to move: %d' : 'City and ride images moved: %d', $this->closedPlaceImages->syncAll(dryRun: $dryRun)));

        if ($failed > 0) {
            $io->error(sprintf('%d renditions could not be moved, see the log.', $failed));

            return Command::FAILURE;
        }

        $io->success($dryRun ? 'Dry run, nothing moved.' : 'Done.');

        return Command::SUCCESS;
    }

    private function reveal(string $filter, string $name): bool
    {
        if (!$this->publicPhotoImages->contains($name, $filter) || !$this->hiddenPhotoCache->revealRendition($filter, $name)) {
            return false;
        }

        // Wird das Foto genau dazwischen ausgeblendet, findet der
        // PhotoVisibilityListener die Datei womoeglich noch nicht unter public/.
        if (!$this->publicPhotoImages->contains($name, $filter)) {
            $this->hiddenPhotoCache->concealRendition($filter, $name);

            return false;
        }

        return true;
    }
}
