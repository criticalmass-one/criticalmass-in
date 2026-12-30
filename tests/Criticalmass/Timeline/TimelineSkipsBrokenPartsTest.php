<?php declare(strict_types=1);

namespace Tests\Criticalmass\Timeline;

use App\Criticalmass\Timeline\Collector\PhotoCommentCollector;
use App\Criticalmass\Timeline\Collector\TimelineCollectorInterface;
use App\Criticalmass\Timeline\Item\CityCreatedItem;
use App\Criticalmass\Timeline\Item\ItemInterface;
use App\Criticalmass\Timeline\Item\ThreadItem;
use App\Criticalmass\Timeline\Timeline;
use App\Criticalmass\Timeline\TimelineInterface;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\User;
use App\Repository\PostRepository;
use Doctrine\Persistence\ManagerRegistry;
use Flagception\Manager\FeatureManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class TimelineSkipsBrokenPartsTest extends TestCase
{
    private function timeline(LoggerInterface $logger, bool $debug): TimelineInterface
    {
        $twig = new Environment(new ArrayLoader([
            'Timeline/Items/thread.html.twig' => 'thread:{{ item.title }}',
            // Vorlage, die sich nicht darstellen laesst
            'Timeline/Items/cityCreated.html.twig' => '{% include "gibt-es-nicht" %}',
        ]));

        $timeline = new Timeline($this->createStub(ManagerRegistry::class), $twig, $this->createStub(FeatureManagerInterface::class), $logger, $debug);

        return $timeline->setDateRange(new \DateTime('-1 month'), new \DateTime());
    }

    /** @param array<string, ItemInterface> $items */
    private function collector(array $items, ?\Throwable $failure = null): TimelineCollectorInterface
    {
        $collector = $this->createStub(TimelineCollectorInterface::class);
        $collector->method('setDateRange')->willReturnSelf();
        $collector->method('getRequiredFeatures')->willReturn([]);
        $collector->method('getItems')->willReturn($items);
        null === $failure ? $collector->method('execute')->willReturnSelf() : $collector->method('execute')->willThrowException($failure);

        return $collector;
    }

    private function thread(): ThreadItem
    {
        $item = (new ThreadItem())->setTitle('bleibt');
        $item->setDateTime(new \DateTime('-1 day'));

        return $item;
    }

    #[Test]
    public function aFailingCollectorLeavesTheOthersInPlace(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $content = $this->timeline($logger, false)
            ->addCollector($this->collector([], new \TypeError('kaputt')))
            ->addCollector($this->collector(['a' => $this->thread()]))
            ->execute()
            ->getTimelineContentList();

        $this->assertSame(['thread:bleibt'], array_merge(...array_values($content)));
    }

    #[Test]
    public function anItemThatCannotBeRenderedIsLeftOut(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $city = (new CityCreatedItem())->setCityName('Hamburg')->setDateTime(new \DateTime('-2 days'));

        $content = $this->timeline($logger, false)
            ->addCollector($this->collector(['b' => $city, 'a' => $this->thread()]))
            ->execute()
            ->getTimelineContentList();

        $this->assertSame(['thread:bleibt'], array_merge(...array_values($content)));
    }

    #[Test]
    public function withDebugTheErrorStaysVisible(): void
    {
        $this->expectException(\TypeError::class);

        $this->timeline($this->createStub(LoggerInterface::class), true)
            ->addCollector($this->collector([], new \TypeError('kaputt')))
            ->execute();
    }

    #[Test]
    public function commentsOnPhotosWithoutRideAreLeftOut(): void
    {
        $ride = new Ride();
        (new \ReflectionProperty(Ride::class, 'id'))->setValue($ride, 5);

        $repository = $this->createStub(PostRepository::class);
        $repository->method('findForTimelinePhotoCommentCollector')->willReturn([
            $this->comment(1, new Photo()),
            $this->comment(2, (new Photo())->setRide($ride)),
        ]);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        $collector = new PhotoCommentCollector($registry);
        $collector->execute();

        $this->assertCount(1, $collector->getItems());
    }

    private function comment(int $id, Photo $photo): Post
    {
        $post = (new Post())->setPhoto($photo)->setUser((new User())->setId(7))->setDateTime(new \DateTime());
        (new \ReflectionProperty(Post::class, 'id'))->setValue($post, $id);

        return $post;
    }
}
