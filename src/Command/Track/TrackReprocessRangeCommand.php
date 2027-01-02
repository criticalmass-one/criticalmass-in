<?php declare(strict_types=1);

namespace App\Command\Track;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\Util\ConsoleText;
use App\Entity\Track;
use App\Event\Track\TrackTrimmedEvent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Rechnet beschnittene Tracks neu: Polylinien, Punktliste, Start/Ende,
 * Strecke und Schaetzung — dasselbe, was beim Beschneiden passiert.
 *
 * Gedacht fuer Tracks, deren Beschneiden auf halbem Weg scheiterte (bis
 * 09.12.2026 endete jedes Beschneiden in einem 500er, nachdem der neue
 * Bereich schon gespeichert war). Mit --stale sucht der Befehl solche
 * Tracks selbst: beschnitten, aber die gespeicherte Strecke passt nicht
 * zum Bereich.
 */
#[AsCommand(
    name: 'criticalmass:track:reprocess-range',
    description: 'Recalculate polylines, times and distance of trimmed tracks',
)]
class TrackReprocessRangeCommand extends Command
{
    private const float TOLERANCE_KM = 0.05;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly GpxServiceInterface $gpxService,
        private readonly EventDispatcherInterface $eventDispatcher,
        #[Autowire('%upload_destination.track%')]
        private readonly string $trackDirectory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('ids', InputArgument::IS_ARRAY, 'Track ids to reprocess')
            ->addOption('stale', null, InputOption::VALUE_NONE, 'Find trimmed tracks whose stored distance does not match their range')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        $tracks = [];

        foreach ($input->getArgument('ids') as $id) {
            $track = $this->entityManager->find(Track::class, (int) $id);

            if (null === $track) {
                $io->error(sprintf('Track %s not found', $id));

                return Command::FAILURE;
            }

            if (null !== $reason = $this->unusableReason($track)) {
                $io->warning(sprintf('Track %d skipped: %s', $track->getId(), $reason));

                continue;
            }

            $tracks[] = $track;
        }

        if ($input->getOption('stale')) {
            $tracks = array_merge($tracks, $this->findStale($io));
        }

        if (!$tracks) {
            $io->success('Nothing to do.');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($tracks as $track) {
            $calculated = $this->gpxService->calculateDistance($track);
            $rows[] = [
                $track->getId(),
                sprintf('%d–%d / %d', $track->getStartPoint(), $track->getEndPoint(), $track->getPoints()),
                sprintf('%.2f', $track->getDistance()),
                sprintf('%.2f', $calculated),
            ];
        }

        $io->table(['Track', 'Range / points', 'Stored km', 'Range km'], $rows);

        if ($dryRun) {
            $io->note(sprintf('Dry run: %d track(s) would be reprocessed.', count($tracks)));

            return Command::SUCCESS;
        }

        foreach ($tracks as $track) {
            // Wie beim Beschneiden im Browser: alles oder nichts.
            $this->entityManager->wrapInTransaction(function () use ($track): void {
                $this->eventDispatcher->dispatch(new TrackTrimmedEvent($track), TrackTrimmedEvent::NAME);
            });

            $io->writeln(sprintf('Track %d: %.2f km, %s – %s', $track->getId(), $track->getDistance(), $track->getStartDateTime()?->format('Y-m-d H:i'), $track->getEndDateTime()?->format('Y-m-d H:i')));
        }

        $io->success(sprintf('%d track(s) reprocessed.', count($tracks)));

        return Command::SUCCESS;
    }

    /**
     * @return list<Track>
     */
    private function findStale(SymfonyStyle $io): array
    {
        /** @var list<Track> $trimmed */
        $trimmed = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Track::class, 't')
            ->where('t.deleted = false')
            ->andWhere('t.trackFilename IS NOT NULL')
            ->andWhere('t.startPoint > 0 OR t.endPoint < t.points - 1')
            ->orderBy('t.id')
            ->getQuery()
            ->getResult();

        $stale = [];
        $skipped = 0;

        foreach ($trimmed as $track) {
            // Ohne lesbare Datei ergaebe der Bereich 0 km und wuerde eine
            // gespeicherte Strecke ueberschreiben, die sich nicht mehr pruefen
            // laesst (31 Tracks von 2014/15 ohne Dateinamen, 1203, 1206).
            if (null !== $this->unusableReason($track)) {
                ++$skipped;

                continue;
            }

            try {
                $calculated = $this->gpxService->calculateDistance($track);
            } catch (\Throwable $exception) {
                $io->warning(sprintf('Track %d skipped: %s', $track->getId(), ConsoleText::plain($exception->getMessage())));

                continue;
            }

            if (abs($calculated - (float) $track->getDistance()) > self::TOLERANCE_KM) {
                $stale[] = $track;
            }
        }

        $io->writeln(sprintf('%d trimmed track(s) checked, %d stale, %d skipped without usable GPX file or range.', count($trimmed), count($stale), $skipped));

        return $stale;
    }

    private function unusableReason(Track $track): ?string
    {
        $filename = (string) $track->getTrackFilename();

        if ('' === $filename) {
            return 'no GPX file name';
        }

        if (!is_file(sprintf('%s/%s', $this->trackDirectory, $filename))) {
            return sprintf('GPX file %s missing', $filename);
        }

        if ($track->getStartPoint() > $track->getEndPoint()) {
            return sprintf('range %d–%d is inverted', $track->getStartPoint(), $track->getEndPoint());
        }

        return null;
    }
}
