<?php declare(strict_types=1);

namespace Tests\EventListener;

use App\Criticalmass\StaticMap\StaticMapUrlGenerator;
use App\Entity\Track;
use App\Enum\PolylineResolution;
use App\EventListener\TrackMapImageListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Welche Aenderungen an einem Track sein Kartenbild entfernen. Transaktions-isoliert. */
final class TrackMapImageListenerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private TrackMapImageListener $listener;
    private Track $track;
    private string $polyline;

    /** @var list<array{string, ?string}> */
    private array $removed = [];

    /** @var list<string> */
    private array $allowed = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->getConnection()->beginTransaction();

        $generator = $this->createStub(StaticMapUrlGenerator::class);
        $generator->method('removePolyline')->willReturnCallback(function (string $polyline, ?string $color): bool {
            $this->removed[] = [$polyline, $color];

            return true;
        });

        $generator->method('allowPolyline')->willReturnCallback(function (string $polyline): void {
            $this->allowed[] = $polyline;
        });

        $this->listener = new TrackMapImageListener(static fn (): StaticMapUrlGenerator => $generator, new NullLogger());
        $this->em->getEventManager()->addEventListener(Events::onFlush, $this->listener);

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
        self::assertSame([], $this->removed, 'Waehrend des Flush geht keine Anfrage hinaus.');
        $this->listener->removeImages();
        $removed = $this->removed;
        $this->removed = [];
        $this->listener->removeImages();
        self::assertSame([], $this->removed, 'Jedes Bild nur einmal.');

        return $removed;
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
        $listeners = array_filter(
            $this->em->getEventManager()->getListeners(Events::onFlush),
            fn (object $listener): bool => $listener instanceof TrackMapImageListener && $listener !== $this->listener,
        );

        self::assertCount(1, $listeners);
    }
}
