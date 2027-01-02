<?php declare(strict_types=1);

namespace App\Command\Track;

use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\MassTrackImport\Matching\GpxTrackReader;
use App\Criticalmass\MassTrackImport\Matching\MatchResult;
use App\Criticalmass\MassTrackImport\Matching\TrackPolylineReferenceRouteProvider;
use App\Criticalmass\MassTrackImport\Matching\TrackRideMatcher;
use App\Criticalmass\MassTrackImport\TrackDecider\TrackDeciderInterface;
use App\Criticalmass\Util\ConsoleText;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Misst die Track-Zuordnung an den vorhandenen Tracks: Zu jedem ist die Tour bekannt.
 *
 * Jede Datei geht ungekürzt — mit An- und Abfahrt, wie sie hochgeladen wurde — durch den
 * Zuordner, ohne sich selbst als Vergleichsstrecke. Der Befehl schreibt nichts.
 */
#[AsCommand(name: 'criticalmass:tracks:evaluate-matching', description: 'Misst die Track-Zuordnung an den vorhandenen Tracks (nur lesend)')]
class EvaluateTrackMatchingCommand extends Command
{
    private const string CORRECT = 'richtig';
    private const string WRONG = 'falsch';
    private const string REVIEW_RIGHT = 'Prüfung, richtiger Vorschlag';
    private const string REVIEW_OTHER = 'Prüfung, anderer/kein Vorschlag';
    private const string DISCARDED = 'aussortiert';
    private const string UNREADABLE = 'nicht lesbar';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly GpxServiceInterface $gpxService,
        private readonly GpxTrackReader $reader,
        private readonly TrackRideMatcher $matcher,
        private readonly TrackPolylineReferenceRouteProvider $referenceRouteProvider,
        private readonly TrackDeciderInterface $legacyDecider,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele Tracks')
            ->addOption('track', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Nur diese Track-IDs, mit Einzelheiten')
            ->addOption('legacy', null, InputOption::VALUE_NONE, 'Den bisherigen TrackDecider zum Vergleich mitlaufen lassen');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $manager = $this->entityManager;
        $verbose = [] !== $input->getOption('track');
        $legacy = (bool) $input->getOption('legacy');

        $ids = $this->trackIds($input);
        $io->progressStart(count($ids));

        /** @var array<string, array<string, int>> $byGroup */
        $byGroup = [];
        $legacyTotals = [];
        $wrong = [];
        /** @var array<string, list<int>> $idsByOutcome */
        $idsByOutcome = [];

        foreach ($ids as $position => $id) {
            $track = $manager->find(Track::class, $id);

            if (!$track instanceof Track || null === $track->getRide()) {
                continue;
            }

            $rideId = $track->getRide()->getId();
            $source = (int) $track->getStravaActivityId() > 0 ? 'strava' : (string) $track->getSource();
            $year = $track->getRide()->getDateTime()?->format('Y') ?? '?';

            try {
                $gpxFile = $this->gpxService->loadFromTrack($track);
                $points = $this->reader->points($gpxFile);

                if (count($points) < 2) {
                    throw new \RuntimeException('Keine Punkte mit Zeit und Lage.');
                }

                $result = $this->matcher->match($points, $this->reader->name($gpxFile), $this->reader->sport($gpxFile), [(int) $track->getId()]);
                $outcome = $this->outcome($result, (int) $rideId);
            } catch (\Throwable) {
                $outcome = self::UNREADABLE;
                $result = null;
                $points = [];
            }

            $idsByOutcome[$outcome][] = (int) $track->getId();

            foreach (['gesamt', 'Quelle ' . $source, 'Jahr ' . $year] as $group) {
                $byGroup[$group][$outcome] = ($byGroup[$group][$outcome] ?? 0) + 1;
            }

            if (self::WRONG === $outcome && null !== $result?->best()) {
                $best = $result->best();
                $wrong[] = [$track->getId(), $rideId, $best->ride->getId(), round($best->score, 2), null !== $best->meetingPointDistance ? (int) $best->meetingPointDistance : '-', $best->sharedRouteKilometers];
            }

            if ($legacy && [] !== $points) {
                $legacyOutcome = $this->legacyOutcome($track, $points, (int) $rideId);
                $legacyTotals[$legacyOutcome] = ($legacyTotals[$legacyOutcome] ?? 0) + 1;
            }

            if ($verbose && null !== $result) {
                $io->writeln(sprintf('Track %d (Tour %d): %s', $track->getId(), $rideId, $result->status));
                $io->writeln('  ' . $this->describeApproach($track, $points));

                foreach ($result->matches as $match) {
                    $io->writeln(sprintf(
                        '  Tour %d %s: Wert %.2f, Treffpunkt %s m um %s, danach %.1f km/%d min, gemeinsam %.1f km%s',
                        $match->ride->getId(),
                        ConsoleText::escaped($match->ride->getTitle()),
                        $match->score,
                        null !== $match->meetingPointDistance ? (string) (int) $match->meetingPointDistance : '-',
                        null !== $match->meetingPointTimestamp ? gmdate('H:i', $match->meetingPointTimestamp) . ' UTC' : '-',
                        $match->kilometersAfterMeetingPoint,
                        $match->minutesAfterMeetingPoint,
                        $match->sharedRouteKilometers,
                        $match->cityCenterFallback ? ', Stadtmitte' : '',
                    ));
                }
            }

            $io->progressAdvance();

            if (0 === $position % 25) {
                $manager->clear();
                $this->referenceRouteProvider->reset();
            }
        }

        $io->progressFinish();

        $columns = [self::CORRECT, self::WRONG, self::REVIEW_RIGHT, self::REVIEW_OTHER, self::DISCARDED, self::UNREADABLE];
        $rows = [];

        ksort($byGroup);

        foreach ($byGroup as $group => $counts) {
            $total = array_sum($counts);
            $row = [$group, $total];

            foreach ($columns as $column) {
                $count = $counts[$column] ?? 0;
                $row[] = sprintf('%d (%.1f %%)', $count, $total > 0 ? 100 * $count / $total : 0);
            }

            $rows[] = $row;
        }

        $io->table(['Gruppe', 'Tracks', ...$columns], $rows);

        if ($legacy) {
            $io->section('Bisheriger TrackDecider');
            $io->table(array_keys($legacyTotals), [array_values($legacyTotals)]);
        }

        if ([] !== $wrong) {
            $io->section('Falsch zugeordnet');
            $io->table(['Track', 'richtige Tour', 'gewählte Tour', 'Wert', 'Treffpunkt m', 'gemeinsam km'], $wrong);
        }

        foreach ([self::REVIEW_OTHER, self::DISCARDED, self::UNREADABLE] as $outcome) {
            if ([] !== ($idsByOutcome[$outcome] ?? [])) {
                $io->section($outcome);
                $io->writeln(implode(' ', $idsByOutcome[$outcome]));
            }
        }

        return Command::SUCCESS;
    }

    /**
     * Wann und wie nah kam der Track dem Treffpunkt der Tour, an der er hängt?
     *
     * @param list<\App\Criticalmass\MassTrackImport\Matching\TrackPoint> $points
     */
    private function describeApproach(Track $track, array $points): string
    {
        $ride = $track->getRide();
        $latitude = $ride?->getLatitude() ?? $ride?->getCity()?->getLatitude();
        $longitude = $ride?->getLongitude() ?? $ride?->getCity()?->getLongitude();

        if (null === $ride || null === $latitude || null === $longitude || [] === $points) {
            return 'eigene Tour ohne Ort';
        }

        $closest = null;
        $closestDistance = PHP_FLOAT_MAX;

        foreach ($points as $point) {
            $distance = TrackRideMatcher::meters($point->latitude, $point->longitude, (float) $latitude, (float) $longitude);

            if ($distance < $closestDistance) {
                $closestDistance = $distance;
                $closest = $point;
            }
        }

        $start = $ride->getDateTime()?->getTimestamp() ?? 0;

        return sprintf(
            'eigene Tour %s UTC%s; Track %s–%s UTC; am nächsten %d m um %s UTC (%+d min zur Abfahrt)',
            gmdate('d.m.Y H:i', $start),
            null === $ride->getLatitude() ? ' (Stadtmitte)' : '',
            gmdate('d.m. H:i', $points[0]->timestamp),
            gmdate('H:i', $points[count($points) - 1]->timestamp),
            (int) $closestDistance,
            gmdate('H:i', (int) $closest?->timestamp),
            (int) round(((int) $closest?->timestamp - $start) / 60),
        );
    }

    /**
     * @return list<int>
     */
    private function trackIds(InputInterface $input): array
    {
        $only = array_map('intval', (array) $input->getOption('track'));

        $builder = $this->entityManager->createQueryBuilder()
            ->select('t.id')
            ->from(Track::class, 't')
            ->where('t.enabled = true')
            ->andWhere('t.deleted = false')
            ->andWhere('t.ride IS NOT NULL')
            ->andWhere('t.trackFilename IS NOT NULL')
            ->andWhere("t.trackFilename <> ''")
            ->orderBy('t.id', 'ASC');

        if ([] !== $only) {
            $builder->andWhere('t.id IN (:ids)')->setParameter('ids', $only);
        }

        if (null !== $input->getOption('limit')) {
            $builder->setMaxResults((int) $input->getOption('limit'));
        }

        return array_map('intval', array_column($builder->getQuery()->getScalarResult(), 'id'));
    }

    private function outcome(MatchResult $result, int $rideId): string
    {
        if ($result->isDiscarded()) {
            return self::DISCARDED;
        }

        $best = $result->best();

        if ($result->isMatched()) {
            return $best?->ride->getId() === $rideId ? self::CORRECT : self::WRONG;
        }

        return $best?->ride->getId() === $rideId ? self::REVIEW_RIGHT : self::REVIEW_OTHER;
    }

    /**
     * @param list<\App\Criticalmass\MassTrackImport\Matching\TrackPoint> $points
     */
    private function legacyOutcome(Track $track, array $points, int $rideId): string
    {
        $first = $points[0];
        $last = $points[count($points) - 1];

        $candidate = new TrackImportCandidate();
        $candidate
            ->setUser($track->getUser() ?? new User())
            ->setSource(TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->setType('Ride')
            ->setName('')
            ->setStartDateTime((new \DateTime('@' . $first->timestamp))->setTimezone(new \DateTimeZone('UTC')))
            ->setStartCoord(new Coord($first->latitude, $first->longitude))
            ->setEndCoord(new Coord($last->latitude, $last->longitude))
            ->setElapsedTime($last->timestamp - $first->timestamp)
            ->setDistance(0.0)
            ->setPolyline('');

        $rideResult = $this->legacyDecider->decide($candidate);

        if (null === $rideResult) {
            return 'keine Zuordnung';
        }

        return $rideResult->getRide()->getId() === $rideId ? 'richtig' : 'falsch';
    }
}
