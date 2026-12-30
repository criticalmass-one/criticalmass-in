<?php declare(strict_types=1);

namespace App\Command\Upload;

use App\Criticalmass\Image\HiddenPhoto\PhotoFilePurger;
use App\Criticalmass\Upload\TrackFilePurger;
use App\Entity\Photo;
use App\Entity\Track;
use App\Repository\PhotoRepository;
use App\Repository\TrackRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Loescht Dateien und Geodaten entfernter Tracks und Fotos nach vier Wochen (#1713).
 * Fuer den naechtlichen Cron; beliebig oft wiederholbar.
 *
 * Betroffen ist nur, was einen `removedAt` traegt: geloescht (von wem auch immer) oder
 * vom Eigentuemer ausgeblendet. Alles andere Unsichtbare behaelt seine Dateien und wird
 * nur gezaehlt.
 */
#[AsCommand(
    name: 'criticalmass:removed-content:purge',
    description: 'Delete files and geodata of tracks and photos removed more than four weeks ago',
)]
class PurgeRemovedContentCommand extends Command
{
    public const int RETENTION_DAYS = 28;

    private const int EXAMPLE_COUNT = 10;

    public function __construct(
        private readonly TrackRepository $trackRepository,
        private readonly PhotoRepository $photoRepository,
        private readonly TrackFilePurger $trackFilePurger,
        private readonly PhotoFilePurger $photoFilePurger,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be deleted');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $removedBefore = new \DateTime('@' . (time() - self::RETENTION_DAYS * 86400));

        $rows = [];
        $files = 0;
        $done = 0;
        $failed = [];

        foreach ([Track::class => 'track', Photo::class => 'photo'] as $class => $label) {
            $repository = Track::class === $class ? $this->trackRepository : $this->photoRepository;

            foreach ([true, false] as $deleted) {
                $ids = $repository->findIdsRemovedBefore($removedBefore, $deleted);

                $rows[] = [$label, $deleted ? 'deleted' : 'hidden by owner', count($ids), implode(', ', array_slice($ids, 0, self::EXAMPLE_COUNT))];

                if ($dryRun) {
                    $done += count($ids);

                    continue;
                }

                foreach ($ids as $id) {
                    $removed = $this->purge($class, $id, $removedBefore);

                    if (null === $removed) {
                        $failed[] = sprintf('%s %d', $label, $id);

                        continue;
                    }

                    ++$done;
                    $files += $removed;
                }
            }

            $rows[] = [$label, 'not visible, no removal time (kept)', $repository->countHiddenWithoutRemovalTime(), ''];
        }

        $io->table(['Type', 'State', 'Count', 'Example ids'], $rows);

        if ([] !== $failed) {
            $io->error(sprintf('Incomplete, will be retried: %s', implode(', ', $failed)));
        }

        $io->success($dryRun
            ? sprintf('Would purge %d item(s) removed before %s.', $done, $removedBefore->format('Y-m-d H:i'))
            : sprintf('Purged %d item(s), %d file(s).', $done, $files));

        return [] === $failed ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Sperrt die Zeile und prueft noch einmal: Seit dem Sammeln der Nummern kann der
     * Eigentuemer den Inhalt wieder eingeblendet haben.
     *
     * @param class-string<Track>|class-string<Photo> $class
     *
     * @return int|null Anzahl geloeschter Dateien, null: unvollstaendig
     */
    private function purge(string $class, int $id, \DateTime $removedBefore): ?int
    {
        $removed = $this->entityManager->wrapInTransaction(function () use ($class, $id, $removedBefore): ?int {
            // Nicht ueber find(): Dessen Joins vertragen in PostgreSQL kein FOR UPDATE.
            $this->entityManager->getConnection()->executeQuery(
                sprintf('SELECT id FROM %s WHERE id = :id FOR UPDATE', $this->entityManager->getClassMetadata($class)->getTableName()),
                ['id' => $id],
            );
            $content = $this->entityManager->find($class, $id);

            if (null === $content || $content->isPurged() || null === $content->getRemovedAt() || $content->getRemovedAt() >= $removedBefore) {
                return 0;
            }

            return $content instanceof Track ? $this->trackFilePurger->purgeExpired($content) : $this->photoFilePurger->purgeExpired($content);
        });

        // Haelt den Speicher flach und liest jede Zeile frisch unter der Sperre.
        $this->entityManager->clear();

        return $removed;
    }
}
