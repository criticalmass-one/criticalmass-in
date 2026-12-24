<?php declare(strict_types=1);

namespace Tests\Controller\Ride;

use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Entity\User;
use App\Enum\PolylineResolution;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RideMapDataControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();

        parent::tearDown();
    }

    private function track(): Track
    {
        $track = $this->em->createQuery('SELECT t FROM App\Entity\Track t JOIN t.ride r WHERE t.enabled = true AND t.deleted = false AND t.user IS NOT NULL ORDER BY t.id')
            ->setMaxResults(1)
            ->getOneOrNullResult();
        self::assertInstanceOf(Track::class, $track);

        $ride = $track->getRide();
        self::assertInstanceOf(Ride::class, $ride);
        $ride->setSlug('kartendaten');

        foreach ([[PolylineResolution::COARSE, 'grob'], [PolylineResolution::FINE, 'fein'], [PolylineResolution::MEDIUM, 'mittel']] as [$resolution, $line]) {
            $polyline = $this->em->getRepository(TrackPolyline::class)->findOneBy(['track' => $track, 'resolution' => $resolution->value])
                ?? (new TrackPolyline())->setTrack($track)->setResolution($resolution);
            $this->em->persist($polyline->setPolyline($line)->setNumPoints(2));
        }

        $this->em->flush();

        return $track;
    }

    /** @return array{tracks: list<array<string, string>>, photos: list<array<string, float>>} */
    private function load(Track $track): array
    {
        $this->client->request('GET', sprintf('/%s/kartendaten/mapdata', $track->getRide()?->getCity()?->getMainSlugString()));
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    public function testOnlyWhatTheMapDraws(): void
    {
        $track = $this->track();
        $data = $this->load($track);

        self::assertContains('mittel', array_column($data['tracks'], 'polyline'));
        self::assertNotContains('fein', array_column($data['tracks'], 'polyline'), 'je Track eine Linie');

        foreach ($data['tracks'] as $line) {
            self::assertSame(['polyline', 'color'], array_keys($line));
            self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $line['color']);
        }

        foreach ($data['photos'] as $photo) {
            self::assertSame(['latitude', 'longitude'], array_keys($photo));
        }
    }

    public function testHiddenTracksStayHidden(): void
    {
        $track = $this->track();
        $track->setEnabled(false);
        $this->em->flush();

        self::assertNotContains('mittel', array_column($this->load($track)['tracks'], 'polyline'));
    }

    public function testRestrictedRidesKeepTheirPhotoPositions(): void
    {
        $track = $this->track();
        $ride = $track->getRide();
        self::assertInstanceOf(Ride::class, $ride);
        $photo = new Photo();
        $photo->setRide($ride)->setImageName('karte.jpg');
        $photo->setLatitude(53.5)->setLongitude(9.9);
        $this->em->persist($photo);
        $this->em->flush();
        self::assertContains(['latitude' => 53.5, 'longitude' => 9.9], $this->load($track)['photos']);

        $ride->setRestrictedPhotoAccess(true);
        $this->em->flush();
        self::assertSame([], $this->load($track)['photos']);
        self::assertNotSame([], $this->load($track)['tracks']);

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'testuser@criticalmass.in']);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user, 'user');
        self::assertSame([], $this->load($track)['photos']);
    }

    public function testRidePageUsesTheOwnAddress(): void
    {
        $track = $this->track();
        $slug = $track->getRide()?->getCity()?->getMainSlugString();
        $crawler = $this->client->request('GET', sprintf('/%s/kartendaten', $slug));

        self::assertResponseIsSuccessful();
        self::assertSame(
            sprintf('/%s/kartendaten/mapdata', $slug),
            $crawler->filter('[data-controller~="map--ride-map"]')->attr('data-map--ride-map-data-url-value'),
        );
    }
}
