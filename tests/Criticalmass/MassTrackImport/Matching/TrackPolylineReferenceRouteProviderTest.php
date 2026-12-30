<?php declare(strict_types=1);

namespace Tests\Criticalmass\MassTrackImport\Matching;

use App\Criticalmass\MassTrackImport\Matching\TrackPolylineReferenceRouteProvider;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Entity\User;
use App\Enum\PolylineResolution;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Transaktions-isoliert. */
final class TrackPolylineReferenceRouteProviderTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();

        parent::tearDown();
    }

    public function testOneAccountDoesNotCrowdOutTheOthers(): void
    {
        [$first, $second] = $this->em->getRepository(User::class)->findBy([], ['id' => 'ASC'], 2);
        $ride = $this->em->getRepository(Ride::class)->findOneBy(['enabled' => true], ['dateTime' => 'ASC']);
        self::assertInstanceOf(Ride::class, $ride);

        foreach ($this->em->getRepository(Track::class)->findBy(['ride' => $ride]) as $track) {
            $track->setEnabled(false);
        }

        for ($i = 0; $i < 10; ++$i) {
            $this->addTrack($ride, $first, 50.0 + $i);
        }

        $this->addTrack($ride, $second, 10.0);
        $this->em->flush();

        $latitudes = array_map(
            static fn (array $route): int => (int) round($route[0][0]),
            (new TrackPolylineReferenceRouteProvider($this->em))->routesForRide($ride),
        );
        sort($latitudes);

        self::assertSame([10, 50, 51, 52], $latitudes);
    }

    private function addTrack(Ride $ride, User $user, float $latitude): void
    {
        $track = (new Track())->setUser($user)->setRide($ride)->setSource(Track::TRACK_SOURCE_GPX);
        $polyline = (new TrackPolyline())
            ->setTrack($track)
            ->setResolution(PolylineResolution::COARSE)
            ->setNumPoints(2)
            ->setPolyline(\Polyline::encode([[$latitude, 10.0], [$latitude + 0.01, 10.0]]));

        $this->em->persist($track);
        $this->em->persist($polyline);
        $this->em->flush();
    }
}
