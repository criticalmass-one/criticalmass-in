<?php declare(strict_types=1);

namespace Tests\Criticalmass\Timeline;

use App\Criticalmass\Timeline\Collector\RideCommentCollector;
use App\Criticalmass\Timeline\Collector\RidePhotoCollector;
use App\Criticalmass\Timeline\Collector\SocialNetworkFeedItemCollector;
use App\Criticalmass\Timeline\Collector\TimelineCollectorInterface;
use App\Criticalmass\Timeline\Timeline;
use Doctrine\Persistence\ManagerRegistry;
use Flagception\Manager\FeatureManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Twig\Environment;

/**
 * Timeline::paginate() verwirft alles, was aelter als drei Monate ist. Fuer
 * Monate davor fragt die Timeline deshalb nur noch die Sammler ab, deren
 * Eintraege trotzdem aktuell sein koennen.
 */
#[TestDox('Timeline in archive months')]
class TimelineArchiveRangeTest extends TestCase
{
    #[TestDox('skips collectors whose items paginate() would discard anyway')]
    public function testArchiveRangeRunsOnlyPhotoAndFeedCollectors(): void
    {
        $comment = $this->collector(RideCommentCollector::class, false);
        $photo = $this->collector(RidePhotoCollector::class, true);
        $feed = $this->collector(SocialNetworkFeedItemCollector::class, true);

        $this->timeline([$comment, $photo, $feed])
            ->setDateRange(new \DateTime('-1 year -1 month'), new \DateTime('-1 year'))
            ->execute();
    }

    #[TestDox('runs every collector for recent months')]
    public function testRecentRangeRunsAllCollectors(): void
    {
        $comment = $this->collector(RideCommentCollector::class, true);
        $photo = $this->collector(RidePhotoCollector::class, true);
        $feed = $this->collector(SocialNetworkFeedItemCollector::class, true);

        $this->timeline([$comment, $photo, $feed])
            ->setDateRange(new \DateTime('-1 month'), new \DateTime())
            ->execute();
    }

    #[TestDox('runs every collector when the range ends just inside the margin')]
    public function testRangeInsideMarginRunsAllCollectors(): void
    {
        $comment = $this->collector(RideCommentCollector::class, true);

        $this->timeline([$comment])
            ->setDateRange(new \DateTime('-3 months -10 days'), new \DateTime('-3 months -12 hours'))
            ->execute();
    }

    /**
     * @param class-string<TimelineCollectorInterface> $class
     */
    private function collector(string $class, bool $expectExecution): TimelineCollectorInterface
    {
        $collector = $this->createMock($class);
        $collector->method('getRequiredFeatures')->willReturn([]);
        $collector->method('getItems')->willReturn([]);
        $collector->method('setDateRange')->willReturnSelf();
        $collector->expects($expectExecution ? $this->once() : $this->never())
            ->method('execute')
            ->willReturnSelf();

        return $collector;
    }

    /**
     * @param list<TimelineCollectorInterface> $collectors
     */
    private function timeline(array $collectors): Timeline
    {
        $timeline = new Timeline(
            $this->createStub(ManagerRegistry::class),
            $this->createStub(Environment::class),
            $this->createStub(FeatureManagerInterface::class),
        );

        foreach ($collectors as $collector) {
            $timeline->addCollector($collector);
        }

        return $timeline;
    }
}
