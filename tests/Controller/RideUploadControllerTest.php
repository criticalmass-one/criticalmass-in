<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Upload direkt auf der Tourseite: Die Tour steht fest, Fotos und Tracks hängen nach dem
 * Aufruf an ihr — ohne Kandidaten, die auf eine Prüfung warten.
 */
class RideUploadControllerTest extends AbstractControllerTestCase
{
    private const USER = 'testuser@criticalmass.in';

    // Ein gültiges 1x1-JPEG; ein angehängter Marker macht jede Datei einzigartig.
    private const MINIMAL_JPEG_BASE64 = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AfwD/2Q==';

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        $this->temporaryFiles = [];

        parent::tearDown();
    }

    public function testRidePageOffersUploadToLoggedInUsers(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $crawler = $client->request('GET', $this->rideUrl($this->pastRide()));

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('[data-controller~="ride-upload"]'));
        $this->assertGreaterThan(0, $crawler->filter('[data-action="ride-upload#pick"]')->count());
        $this->assertCount(1, $crawler->filter('input[type="file"][data-ride-upload-target="input"]'));
    }

    public function testRidePageHasNoUploadForGuests(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', $this->rideUrl($this->pastRide()));

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-controller~="ride-upload"]'));
        $this->assertCount(0, $crawler->filter('[data-action="ride-upload#pick"]'));
    }

    public function testFutureRidePageHasNoUpload(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $crawler = $client->request('GET', $this->rideUrl($this->futureRide()));

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-controller~="ride-upload"]'));
    }

    public function testGalleryPageOffersUpload(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $crawler = $client->request('GET', $this->rideUrl($this->pastRide()) . '/listphotos');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('[data-controller~="ride-upload"]'));
        $this->assertCount(1, $crawler->filter('button[data-action="ride-upload#pick"]'));
    }

    public function testAnonymousUploadIsRedirectedToLogin(): void
    {
        $client = static::createClient();

        $client->request('POST', $this->rideUrl($this->pastRide()) . '/upload', ['_token' => 'x'], ['file' => $this->jpeg()]);

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testInvalidCsrfTokenIsRejected(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $ride = $this->pastRide();
        $before = $this->countPhotos($ride);

        $client->request('POST', $this->rideUrl($ride) . '/upload', ['_token' => 'invalid'], ['file' => $this->jpeg()]);

        $this->assertEquals(403, $client->getResponse()->getStatusCode());
        $this->assertSame($before, $this->countPhotos($ride));
    }

    public function testPhotoIsPublishedOnTheRide(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $ride = $this->pastRide();
        $before = $this->countPhotos($ride);

        $payload = $this->upload($client, $ride, $this->jpeg());

        $this->assertSame('published', $payload['status'], $payload['message'] ?? '');
        $this->assertSame('photo', $payload['kind']);
        $this->assertSame($before + 1, $this->countPhotos($ride));

        $photo = $this->newestPhoto($ride);
        $this->assertSame(self::USER, $photo->getUser()->getEmail());
        $this->assertSame($ride->getCity()->getId(), $photo->getCity()->getId());
        $this->assertTrue($photo->isEnabled());
    }

    public function testSamePhotoTwiceIsADuplicate(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $ride = $this->pastRide();
        $path = $this->jpegPath();

        $first = $this->upload($client, $ride, new UploadedFile($path, 'foto.jpg', 'image/jpeg', null, true));
        $this->assertSame('published', $first['status'], $first['message'] ?? '');

        $before = $this->countPhotos($ride);
        $second = $this->upload($client, $ride, new UploadedFile($path, 'foto.jpg', 'image/jpeg', null, true));

        $this->assertSame('duplicate', $second['status'], $second['message'] ?? '');
        $this->assertSame($before, $this->countPhotos($ride));
    }

    public function testTrackIsPublishedOnTheRide(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $ride = $this->pastRideWithoutOwnTrack();
        $candidatesBefore = $this->countTrackCandidates();

        try {
            $payload = $this->upload($client, $ride, $this->gpx($ride->getDateTime()->getTimestamp(), $ride));

            $this->assertSame('published', $payload['status'], $payload['message'] ?? '');
            $this->assertSame('track', $payload['kind']);

            $tracks = $this->ownTracks($ride);
            $this->assertCount(1, $tracks);
            $this->assertSame(Track::TRACK_SOURCE_GPX, $tracks[0]->getSource());
            $this->assertSame($candidatesBefore, $this->countTrackCandidates(), 'Der Kandidat ist nur Durchgangsstation und darf nicht liegen bleiben.');
        } finally {
            $this->hideOwnTracks($ride);
        }
    }

    public function testSecondTrackForTheRideIsADuplicate(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $ride = $this->pastRideWithoutOwnTrack();
        $start = $ride->getDateTime()->getTimestamp();

        try {
            $first = $this->upload($client, $ride, $this->gpx($start, $ride));
            $this->assertSame('published', $first['status'], $first['message'] ?? '');

            $second = $this->upload($client, $ride, $this->gpx($start + 60, $ride));

            $this->assertSame('duplicate', $second['status'], $second['message'] ?? '');
            $this->assertCount(1, $this->ownTracks($ride));
        } finally {
            $this->hideOwnTracks($ride);
        }
    }

    public function testTrackFromAnotherDayIsRejectedWithBothDates(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $ride = $this->pastRideWithoutOwnTrack();
        $start = $ride->getDateTime()->getTimestamp() - 5 * 86400;
        $candidatesBefore = $this->countTrackCandidates();

        $client->request('POST', $this->rideUrl($ride) . '/upload', ['_token' => $this->token($client, $ride)], ['file' => $this->gpx($start, $ride)]);

        $this->assertEquals(422, $client->getResponse()->getStatusCode());

        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        $timezone = new \DateTimeZone($ride->getCity()->getTimezone() ?: 'UTC');

        $this->assertSame('error', $payload['status']);
        $this->assertStringContainsString((new \DateTimeImmutable('@' . $start))->setTimezone($timezone)->format('d.m.Y'), $payload['message']);
        $this->assertStringContainsString(\DateTimeImmutable::createFromInterface($ride->getDateTime())->setTimezone($timezone)->format('d.m.Y'), $payload['message']);
        $this->assertCount(0, $this->ownTracks($ride));
        $this->assertSame($candidatesBefore, $this->countTrackCandidates());
    }

    public function testUploadToAFutureRideIsRejected(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $pastRide = $this->pastRide();
        $futureRide = $this->futureRide();
        $before = $this->countPhotos($futureRide);

        // Die Seite der künftigen Tour bietet den Upload nicht an; das Token kommt von einer vergangenen.
        $client->request('POST', $this->rideUrl($futureRide) . '/upload', ['_token' => $this->token($client, $pastRide)], ['file' => $this->jpeg()]);

        $this->assertEquals(422, $client->getResponse()->getStatusCode());
        $this->assertSame($before, $this->countPhotos($futureRide));
    }

    public function testUnsupportedFileIsRejected(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $ride = $this->pastRide();
        $path = $this->temporaryFile('doc', '.pdf', '%PDF-1.4 not really');

        $client->request('POST', $this->rideUrl($ride) . '/upload', ['_token' => $this->token($client, $ride)], ['file' => new UploadedFile($path, 'doc.pdf', 'application/pdf', null, true)]);

        $this->assertEquals(422, $client->getResponse()->getStatusCode());
        $this->assertSame('error', json_decode((string) $client->getResponse()->getContent(), true)['status']);
    }

    public function testBrokenImageIsRejected(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $ride = $this->pastRide();
        $before = $this->countPhotos($ride);
        $path = $this->temporaryFile('kaputt', '.jpg', 'das ist kein Bild');

        $client->request('POST', $this->rideUrl($ride) . '/upload', ['_token' => $this->token($client, $ride)], ['file' => new UploadedFile($path, 'kaputt.jpg', 'image/jpeg', null, true)]);

        $this->assertEquals(422, $client->getResponse()->getStatusCode());
        $this->assertSame($before, $this->countPhotos($ride));
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(KernelBrowser $client, Ride $ride, UploadedFile $file): array
    {
        $client->request('POST', $this->rideUrl($ride) . '/upload', ['_token' => $this->token($client, $ride)], ['file' => $file]);

        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertIsArray($payload, (string) $client->getResponse()->getContent());
        $this->assertEquals(200, $client->getResponse()->getStatusCode(), $payload['message'] ?? '');

        return $payload;
    }

    private function token(KernelBrowser $client, Ride $ride): string
    {
        $html = $client->request('GET', $this->rideUrl($ride))->html();

        $this->assertMatchesRegularExpression('/data-ride-upload-csrf-token-value="([^"]+)"/', $html);
        preg_match('/data-ride-upload-csrf-token-value="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    private function rideUrl(Ride $ride): string
    {
        return sprintf('/%s/%s', $ride->getCity()->getMainSlugString(), $ride->getDateTime()->format('Y-m-d'));
    }

    private function pastRide(): Ride
    {
        return $this->ride('r.dateTime < :now', 'DESC');
    }

    private function futureRide(): Ride
    {
        return $this->ride('r.dateTime > :now', 'ASC');
    }

    private function pastRideWithoutOwnTrack(): Ride
    {
        return $this->ride(
            'r.dateTime < :now AND NOT EXISTS (SELECT t.id FROM ' . Track::class . ' t JOIN t.user tu WHERE t.ride = r AND tu.email = :email AND t.enabled = true AND t.deleted = false)',
            'DESC',
            ['email' => self::USER],
        );
    }

    /**
     * Touren ohne eigenen Slug, damit die Adresse über das Datum eindeutig ist.
     *
     * @param array<string, mixed> $parameters
     */
    private function ride(string $condition, string $direction, array $parameters = []): Ride
    {
        $query = $this->entityManager()->createQueryBuilder()
            ->select('r')
            ->from(Ride::class, 'r')
            ->join('r.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :citySlug')
            ->andWhere('r.enabled = true')
            ->andWhere('r.slug IS NULL')
            ->andWhere($condition)
            ->setParameter('citySlug', 'hamburg')
            ->setParameter('now', new \DateTime())
            ->orderBy('r.dateTime', $direction)
            ->setMaxResults(1);

        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        $ride = $query->getQuery()->getOneOrNullResult();

        $this->assertInstanceOf(Ride::class, $ride);

        return $ride;
    }

    private function countPhotos(Ride $ride): int
    {
        return (int) $this->entityManager()->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(Photo::class, 'p')
            ->where('p.ride = :ride')
            ->setParameter('ride', $ride->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function newestPhoto(Ride $ride): Photo
    {
        $photo = $this->entityManager()->getRepository(Photo::class)->findOneBy(['ride' => $ride->getId()], ['id' => 'DESC']);

        $this->assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    /**
     * @return list<Track>
     */
    private function ownTracks(Ride $ride): array
    {
        $manager = $this->entityManager();
        $manager->clear();

        return $manager->getRepository(Track::class)->findBy([
            'ride' => $ride->getId(),
            'user' => $manager->getRepository(User::class)->findOneBy(['email' => self::USER]),
            'enabled' => true,
            'deleted' => false,
        ]);
    }

    /** Hinterlässt die Tour ohne sichtbaren eigenen Track, damit die Tests einander nicht stören. */
    private function hideOwnTracks(Ride $ride): void
    {
        foreach ($this->ownTracks($ride) as $track) {
            $track->setEnabled(false);
        }

        $this->entityManager()->flush();
    }

    private function countTrackCandidates(): int
    {
        return (int) $this->entityManager()->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(TrackImportCandidate::class, 'c')
            ->join('c.user', 'u')
            ->where('u.email = :email')
            ->andWhere('c.source = :source')
            ->setParameter('email', self::USER)
            ->setParameter('source', TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function entityManager(): \Doctrine\ORM\EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function jpeg(): UploadedFile
    {
        return new UploadedFile($this->jpegPath(), 'foto.jpg', 'image/jpeg', null, true);
    }

    private function jpegPath(): string
    {
        return $this->temporaryFile('foto', '.jpg', base64_decode(self::MINIMAL_JPEG_BASE64) . uniqid('marker', true));
    }

    /**
     * Eine halbe Stunde im Kreis um den Treffpunkt (oder die Stadtmitte), ein Punkt je Minute.
     */
    private function gpx(int $start, Ride $ride): UploadedFile
    {
        $latitude = (float) ($ride->getLatitude() ?: $ride->getCity()->getLatitude());
        $longitude = (float) ($ride->getLongitude() ?: $ride->getCity()->getLongitude());

        $gpx = sprintf('<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" creator="test-%s"><trk><name>Tourseite</name><trkseg>', uniqid('run', true));

        for ($minute = 0; $minute < 30; ++$minute) {
            $angle = 2 * M_PI * $minute / 30;

            $gpx .= sprintf(
                '<trkpt lat="%.6f" lon="%.6f"><time>%s</time></trkpt>',
                $latitude + sin($angle) * 0.01,
                $longitude + cos($angle) * 0.01,
                gmdate('Y-m-d\TH:i:s\Z', $start + $minute * 60),
            );
        }

        $gpx .= '</trkseg></trk></gpx>';

        return new UploadedFile($this->temporaryFile('track', '.gpx', $gpx), 'track.gpx', 'application/gpx+xml', null, true);
    }

    private function temporaryFile(string $prefix, string $extension, string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix) . $extension;
        file_put_contents($path, $content);

        $this->temporaryFiles[] = $path;

        return $path;
    }
}
