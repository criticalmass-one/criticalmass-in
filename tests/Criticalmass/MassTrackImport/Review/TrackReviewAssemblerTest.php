<?php declare(strict_types=1);

namespace Tests\Criticalmass\MassTrackImport\Review;

use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\MassTrackImport\ExistingTracks\ExistingTrackFinder;
use App\Criticalmass\MassTrackImport\Matching\CandidateRideFinderInterface;
use App\Criticalmass\MassTrackImport\Matching\TrackRideMatcher;
use App\Criticalmass\MassTrackImport\Review\TrackReviewAssembler;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Einwand zu #1674 (Fund G3): Die Pruefseite suchte fuer jede geparkte Datei
 * Touren ueber deren ganze Spanne — die stammt ungeprueft aus der Datei.
 */
final class TrackReviewAssemblerTest extends TestCase
{
    /** @var \ArrayObject<int, array{0: \DateTimeInterface, 1: \DateTimeInterface}> */
    private \ArrayObject $queries;

    protected function setUp(): void
    {
        $this->queries = new \ArrayObject();
    }

    private function assembler(): TrackReviewAssembler
    {
        $finder = new class($this->queries) implements CandidateRideFinderInterface {
            /** @param \ArrayObject<int, array{0: \DateTimeInterface, 1: \DateTimeInterface}> $queries */
            public function __construct(private readonly \ArrayObject $queries)
            {
            }

            public function findStartingBetween(\DateTimeInterface $from, \DateTimeInterface $until): array
            {
                $this->queries[] = [$from, $until];

                return [];
            }
        };

        return new TrackReviewAssembler($this->createMock(EntityManagerInterface::class), $finder, $this->createMock(ExistingTrackFinder::class));
    }

    private function candidate(int $elapsedSeconds): TrackImportCandidate
    {
        $candidate = new TrackImportCandidate();
        $candidate
            ->setUser(new User())
            ->setStartDateTime(new \DateTime('2026-06-26 16:00:00', new \DateTimeZone('UTC')))
            ->setStartCoord(new Coord(53.55, 9.99))
            ->setEndCoord(new Coord(53.56, 10.0))
            ->setElapsedTime($elapsedSeconds);

        return $candidate;
    }

    private function longestWindow(): int
    {
        return max(array_map(static fn (array $query): int => $query[1]->getTimestamp() - $query[0]->getTimestamp(), $this->queries->getArrayCopy()));
    }

    public function testAParkedTrackSpanningYearsOnlySearchesAroundItsStartAndEnd(): void
    {
        $this->assembler()->item($this->candidate(10 * 365 * 24 * 60 * 60), new User());

        self::assertCount(2, $this->queries);
        self::assertLessThanOrEqual(TrackRideMatcher::MAX_TRACK_SPAN_SECONDS + 5 * 60 * 60, $this->longestWindow());
        self::assertSame('2026-06-26 12:00', $this->queries[0][0]->format('Y-m-d H:i'), 'Vier Stunden vor Beginn der Aufzeichnung.');
        self::assertSame('2036', $this->queries[1][1]->format('Y'), 'Auch am Ende der Datei stehen Touren zur Wahl.');
    }

    public function testAnOrdinaryRideSearchesItsWholeSpanOnce(): void
    {
        $this->assembler()->item($this->candidate(3 * 60 * 60), new User());

        self::assertCount(1, $this->queries);
        self::assertSame(3 * 60 * 60 + 4 * 60 * 60 + 45 * 60, $this->longestWindow());
    }
}
