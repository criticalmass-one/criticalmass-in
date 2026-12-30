<?php declare(strict_types=1);

namespace App\Command\Photo;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Visibility\ContentPlace;
use App\Entity\Photo;
use App\Repository\PhotoRepository;
use Doctrine\ORM\EntityManagerInterface;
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
 * deaktivierter und eingeschraenkter Fotos und solcher aus abgeschalteten Staedten, die Fassungen alter Namen nach dem
 * Drehen oder Zensieren (backupName) und verwaiste Dateien (F16, F17, F27).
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
        private readonly EntityManagerInterface $entityManager,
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
        $publicNames = $this->publicImageNames();
        $failed = 0;
        $rows = [];

        foreach ($this->hiddenPhotoCache->publicGalleryFilterDirectories() as $filter => $directory) {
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
            $candidates = 0;
            $moved = 0;

            foreach (new \DirectoryIterator($directory) as $file) {
                if (!$file->isFile() || $file->isLink() || !isset($publicNames[$file->getFilename()])) {
                    continue;
                }

                ++$candidates;

                if (!$dryRun && $this->hiddenPhotoCache->revealRendition($filter, $file->getFilename())) {
                    ++$moved;
                }
            }

            $revealRows[] = [$filter, $candidates, $dryRun ? '-' : $moved];
        }

        $io->table(['Filter', 'Private but public photo', 'Moved back'], $revealRows);

        if ($failed > 0) {
            $io->error(sprintf('%d renditions could not be moved, see the log.', $failed));

            return Command::FAILURE;
        }

        $io->success($dryRun ? 'Dry run, nothing moved.' : 'Done.');

        return Command::SUCCESS;
    }

    /**
     * @return array<string, true>
     */
    private function publicImageNames(): array
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('p.imageName')
            ->from(Photo::class, 'p')
            ->leftJoin('p.ride', 'r')
            ->where('p.enabled = true')
            ->andWhere('p.deleted = false')
            ->andWhere('p.imageName IS NOT NULL')
            ->andWhere(ContentPlace::openCondition(Photo::class, 'p'));

        PhotoRepository::excludeRestrictedRides($builder, 'r');

        $names = [];

        foreach ($builder->getQuery()->toIterable([], \Doctrine\ORM\AbstractQuery::HYDRATE_SCALAR) as $row) {
            $names[(string) $row['imageName']] = true;
        }

        return $names;
    }
}
