<?php declare(strict_types=1);

namespace Tests\EventListener;

use App\Criticalmass\StaticMap\StaticMapUrlGenerator;
use App\Entity\Track;
use App\Enum\PolylineResolution;
use App\EventListener\TrackMapImageListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Welche Aenderungen an einem Track sein Kartenbild entfernen. Transaktions-isoliert. */
final class TrackMapImageListenerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private TrackMapImageListener $listener;
    private Track $track;
    private string $polyline;

    /** @var list<array{string, ?string}> */
    private array $withdrawn = [];

    private int $removals = 0;

    /** @var list<string> */
    private array $allowed = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->getConnection()->beginTransaction();

        $generator = $this->createStub(StaticMapUrlGenerator::class);
        $generator->method('withdrawPolyline')->willReturnCallback(function (string $polyline, ?string $color): void {
            $this->withdrawn[] = [$polyline, $color];
        });

        $generator->method('removeWithdrawn')->willReturnCallback(function (): int {
            return ++$this->removals;
        });

        $generator->method('allowPolyline')->willReturnCallback(function (string $polyline): void {
            $this->allowed[] = $polyline;
        });

        $this->listener = new TrackMapImageListener(static fn (): StaticMapUrlGenerator => $generator);
        $this->em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], $this->listener);

        foreach ($this->em->getRepository(Track::class)->findBy(['enabled' => true, 'deleted' => false]) as $track) {
            if ('' !== (string) $track->getPolylineString(PolylineResolution::COARSE)) {
                $this->track = $track;
                break;
            }
        }

        $this->polyline = (string) $this->track->getPolylineString(PolylineResolution::COARSE);
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();

        parent::tearDown();
    }

    /** @return list<array{string, ?string}> */
    private function flush(): array
    {
        $this->em->flush();
        $withdrawn = $this->withdrawn;
        $this->withdrawn = [];

        self::assertSame(0, $this->removals, 'Waehrend des Flush geht keine Anfrage hinaus.');
        $this->listener->removeImages();
        $this->listener->removeImages();
        self::assertSame([] === $withdrawn ? 0 : 1, $this->removals, 'Nur einmal je Aenderung.');
        $this->removals = 0;

        return $withdrawn;
    }

    public function testHidingAndDeletingRemoveTheImage(): void
    {
        $expected = [[$this->polyline, $this->track->getUser()?->getColor()]];

        $this->track->setEnabled(false);
        self::assertSame($expected, $this->flush());

        $this->track->setDeleted(true);
        self::assertSame([], $this->flush(), 'Der Track war schon nicht mehr zu sehen.');

        self::assertSame([], $this->allowed);
        $this->track->setEnabled(true)->setDeleted(false);
        self::assertSame([], $this->flush());
        self::assertSame([$this->polyline], $this->allowed, 'Wieder sichtbar, das Bild darf neu entstehen.');

        $this->track->setDeleted(true);
        self::assertSame($expected, $this->flush());
    }

    public function testTrimmingRemovesTheImageOfTheOldRoute(): void
    {
        $this->track->getPolylineByResolution(PolylineResolution::COARSE)?->setPolyline('_p~iF~ps|U_ulLnnqC');

        self::assertSame([[$this->polyline, $this->track->getUser()?->getColor()]], $this->flush());
    }

    public function testOtherChangesKeepTheImage(): void
    {
        $this->track->setDistance(12.5);
        $this->track->getPolylineByResolution(PolylineResolution::FINE)?->setPolyline('_p~iF~ps|U');

        self::assertSame([], $this->flush());
    }

    public function testTheListenerIsRegistered(): void
    {
        foreach ([Events::onFlush, Events::postFlush] as $event) {
            $listeners = array_filter(
                $this->em->getEventManager()->getListeners($event),
                fn (object $listener): bool => $listener instanceof TrackMapImageListener && $listener !== $this->listener,
            );

            self::assertCount(1, $listeners);
        }
    }
}
