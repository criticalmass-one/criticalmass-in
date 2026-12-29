<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Controller\Track\StravaController;
use App\Criticalmass\Flash\LinkFlashMessage;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Strava\Importer\TrackImporterInterface;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;

/**
 * Hochgeladene Tracks sind sofort öffentlich. Jede Upload-Stelle weist darauf hin, und nach dem Hochladen führt eine
 * Meldung direkt zum Beschneiden des neuen Tracks.
 */
class TrackUploadPrivacyHintTest extends AbstractControllerTestCase
{
    private const USER_EMAIL = 'testuser@criticalmass.in';
    private const HINT = '[data-track-privacy-hint]';

    /** Abgeschaltet werden am Ende nur Tracks aus dem Test selbst, nicht die der Fixtures. */
    private int $lastTrackIdBeforeTest = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lastTrackIdBeforeTest = (int) $this->em()->createQuery('SELECT MAX(t.id) FROM ' . Track::class . ' t')->getSingleScalarResult();
        static::ensureKernelShutdown();
    }

    public function testRideTrackUploadPageShowsThePrivacyHint(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER_EMAIL);

        $crawler = $client->request('GET', $this->rideUrl($this->pastRides(1)[0]) . '/addtrack');

        self::assertResponseIsSuccessful();
        $this->assertHint($crawler);
    }

    public function testUnifiedUploadPageShowsThePrivacyHint(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER_EMAIL);

        $crawler = $client->request('GET', '/upload');

        self::assertResponseIsSuccessful();
        $this->assertHint($crawler);
        // Auf /upload entsteht erst ein Kandidat; öffentlich wird erst, was man übernimmt.
        $this->assertStringContainsString('Übernommene Tracks', $crawler->filter(self::HINT)->text());
    }

    public function testStravaActivityListShowsThePrivacyHint(): void
    {
        static::createClient();
        $this->pushRequest();

        $html = $this->twig()->render('Strava/list.html.twig', [
            'ride' => $this->pastRides(1)[0],
            'activities' => [],
        ]);

        $crawler = new Crawler($html);
        $this->assertHint($crawler);
        $this->assertStringContainsString('Hochgeladene Tracks', $crawler->filter(self::HINT)->text());
    }

    public function testStravaImportFlashLinksToTrimmingTheImportedTrack(): void
    {
        static::createClient();
        $request = $this->pushRequest(['activityId' => '4711']);

        $track = new Track();
        (new \ReflectionProperty(Track::class, 'id'))->setValue($track, 987654);

        $importer = $this->createMock(TrackImporterInterface::class);
        $importer->method('setStravaActivityId')->with(4711)->willReturnSelf();
        $importer->method('setRide')->willReturnSelf();
        $importer->method('setUser')->willReturnSelf();
        $importer->expects($this->once())->method('importTrack')->willReturn($track);

        $objectRouter = $this->createMock(ObjectRouterInterface::class);
        $objectRouter->method('generate')->willReturn('/track/987654');

        /** @var StravaController $controller */
        $controller = static::getContainer()->get(StravaController::class);
        $response = $controller->importAction($request, $this->user(), $this->createMock(EventDispatcherInterface::class), $objectRouter, new Ride(), $importer);

        $this->assertSame('/track/987654', $response->headers->get('Location'));

        $session = $request->getSession();
        $this->assertInstanceOf(Session::class, $session);
        $flashes = $session->getFlashBag()->get('info');
        $this->assertCount(1, $flashes);
        $this->assertInstanceOf(LinkFlashMessage::class, $flashes[0]);
        $this->assertSame('/track/range/987654', $flashes[0]->url);
        $this->assertStringContainsString('jetzt öffentlich sichtbar', $flashes[0]->text);
    }

    /**
     * Der v2-Rahmen (Stapel #1558 → #1575) gibt Meldungen schlicht mit {{ message }} aus.
     * Ein Array ergäbe dort „Array“ bzw. in dev/test einen 500er.
     */
    public function testLinkFlashStaysReadableWhereMessagesArePrintedAsIs(): void
    {
        static::createClient();

        $html = $this->twig()->createTemplate('<span>{{ message }}</span>')->render([
            'message' => new LinkFlashMessage('Dein Track ist jetzt öffentlich sichtbar:', '/track/range/5', 'Track beschneiden'),
        ]);

        $this->assertSame('<span>Dein Track ist jetzt öffentlich sichtbar: /track/range/5</span>', $html);
    }

    public function testReviewPageShowsThePrivacyHintOnlyWithTracksToReview(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER_EMAIL);
        $this->clearCandidates();

        $crawler = $client->request('GET', '/upload/review');
        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter(self::HINT), 'Without tracks to review there is nothing to warn about');

        $candidateFiles = $this->uploadMatchedTracks($client, 1);

        try {
            $crawler = $client->request('GET', '/upload/review');

            self::assertResponseIsSuccessful();
            $this->assertHint($crawler);
        } finally {
            $this->clearCandidates();
            array_map('unlink', $candidateFiles);
        }
    }

    public function testRideTrackUploadFlashLinksToTrimmingTheNewTrack(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER_EMAIL);

        $ride = $this->pastRides(1)[0];
        $gpxFile = $this->generateRideGpxFile($ride);

        try {
            $crawler = $client->request('GET', $this->rideUrl($ride) . '/addtrack');
            $form = $crawler->selectButton('Track hochladen')->form();
            $fileField = $form['form[trackFile][file]'];
            $this->assertInstanceOf(FileFormField::class, $fileField);
            $fileField->upload($gpxFile);
            $client->submit($form);

            self::assertResponseRedirects();
            $track = $this->newestTrackOfUser();
            $crawler = $client->followRedirect();

            $this->assertTrimLink($crawler, sprintf('/track/range/%d', $track->getId()));
        } finally {
            @unlink($gpxFile);
            $this->disableTracksOfUser();
        }
    }

    public function testConfirmingOneReviewedTrackFlashLinksToTrimmingIt(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER_EMAIL);
        $this->clearCandidates();

        $files = $this->uploadMatchedTracks($client, 1);

        try {
            $candidate = $this->candidates()[0];
            $crawler = $client->request('GET', '/upload/review');
            $form = $crawler->filter(sprintf('form[name="track_%d"]', $candidate->getId()))->selectButton('Übernehmen')->form();
            $client->submit($form);

            self::assertResponseRedirects('/upload/review');
            $track = $this->newestTrackOfUser();
            $crawler = $client->followRedirect();

            $this->assertTrimLink($crawler, sprintf('/track/range/%d', $track->getId()));
        } finally {
            $this->clearCandidates();
            array_map('unlink', $files);
            $this->disableTracksOfUser();
        }
    }

    public function testConfirmingSeveralReviewedTracksFlashLinksToTheTrackList(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER_EMAIL);
        $this->clearCandidates();

        $files = $this->uploadMatchedTracks($client, 2);

        try {
            $this->assertCount(2, $this->candidates());
            $crawler = $client->request('GET', '/upload/review');
            $client->submit($crawler->selectButton('Alle Zuordnungen übernehmen')->form());

            self::assertResponseRedirects('/upload/review');
            $crawler = $client->followRedirect();

            $this->assertTrimLink($crawler, '/track/list');
        } finally {
            $this->clearCandidates();
            array_map('unlink', $files);
            $this->disableTracksOfUser();
        }
    }

    /**
     * @param array<string, string> $query
     */
    private function pushRequest(array $query = []): Request
    {
        $request = Request::create('/', 'GET', $query);
        $request->setLocale('de');
        $request->setSession(new Session(new MockArraySessionStorage()));
        static::getContainer()->get('request_stack')->push($request);

        return $request;
    }

    private function twig(): Environment
    {
        return static::getContainer()->get('twig');
    }

    private function assertHint(Crawler $crawler): void
    {
        $hint = $crawler->filter(self::HINT);

        $this->assertCount(1, $hint);
        $this->assertStringContainsString('sofort öffentlich sichtbar', $hint->text());
        $this->assertSame('/track/list', $hint->filter('a')->attr('href'));
    }

    private function assertTrimLink(Crawler $crawler, string $expectedHref): void
    {
        $alert = $crawler->filter('.alert-info')->reduce(static fn (Crawler $node): bool => str_contains($node->text(), 'jetzt öffentlich sichtbar'));

        $this->assertCount(1, $alert, 'The success page must carry the privacy flash');
        $this->assertSame($expectedHref, $alert->filter('a.alert-link')->attr('href'));
    }

    /**
     * Lädt je Tour eine passende Datei über /upload/file hoch; sie landet als zugeordneter Kandidat.
     *
     * @return list<string> temporäre Dateien zum Aufräumen
     */
    private function uploadMatchedTracks(KernelBrowser $client, int $count): array
    {
        $crawler = $client->request('GET', '/upload');
        $token = (string) $crawler->filter('[data-unified-upload-csrf-token-value]')->attr('data-unified-upload-csrf-token-value');
        static::getContainer()->get('limiter.upload')->create('user-' . $this->user()->getId())->reset();

        $files = [];

        foreach ($this->pastRides($count) as $ride) {
            $files[] = $file = $this->generateRideGpxFile($ride);
            $client->request('POST', '/upload/file', ['_token' => $token], ['file' => new UploadedFile($file, 'ride.gpx', 'application/gpx+xml', null, true)]);

            $payload = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertSame('matched', $payload['status'] ?? null, $payload['message'] ?? '');
        }

        return $files;
    }

    /**
     * Die jüngsten vergangenen Touren mit Treffpunkt an verschiedenen Tagen, zu denen der Nutzer
     * noch keinen sichtbaren Track hat.
     *
     * @return list<Ride>
     */
    private function pastRides(int $count): array
    {
        /** @var list<Ride> $candidates */
        $candidates = $this->em()->createQueryBuilder()
            ->select('r')
            ->from(Ride::class, 'r')
            ->where('r.latitude IS NOT NULL')
            ->andWhere('r.longitude IS NOT NULL')
            ->andWhere('r.enabled = true')
            ->andWhere('r.dateTime < :now')
            ->andWhere('NOT EXISTS (SELECT t.id FROM ' . Track::class . ' t JOIN t.user u WHERE t.ride = r AND u.email = :email AND t.enabled = true AND t.deleted = false)')
            ->setParameter('now', new \DateTime())
            ->setParameter('email', self::USER_EMAIL)
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(50)
            ->getQuery()
            ->getResult();

        $rides = [];
        $days = [];

        foreach ($candidates as $ride) {
            $day = $ride->getDateTime()->format('Y-m-d');

            if (!in_array($day, $days, true)) {
                $days[] = $day;
                $rides[] = $ride;
            }

            if (count($rides) === $count) {
                return $rides;
            }
        }

        self::fail(sprintf('Fixtures must provide %d past rides with a meeting point on different days', $count));
    }

    private function rideUrl(Ride $ride): string
    {
        return sprintf('/%s/%s', $ride->getCity()->getMainSlugString(), $ride->getDateTime()->format('Y-m-d'));
    }

    /**
     * Anfahrt, Treffpunkt ab zehn Minuten vor der Abfahrt, dann 30 Minuten mitfahren; ein
     * Marker macht den Datei-Hash je Lauf eindeutig.
     */
    private function generateRideGpxFile(Ride $ride): string
    {
        $latitude = (float) $ride->getLatitude();
        $longitude = (float) $ride->getLongitude();
        $start = $ride->getDateTime()->getTimestamp();

        $gpx = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $gpx .= sprintf('<gpx version="1.1" creator="test-%s"><trk><name>Abendradfahrt</name><trkseg>' . "\n", uniqid('run', true));

        for ($minute = -20; $minute <= 33; ++$minute) {
            if ($minute < -10) {
                [$lat, $lon] = [$latitude - 0.0018 * (-10 - $minute), $longitude];
            } elseif ($minute <= 2) {
                [$lat, $lon] = [$latitude, $longitude];
            } else {
                [$lat, $lon] = [$latitude + 0.0018 * ($minute - 2), $longitude + 0.001 * ($minute - 2)];
            }

            $gpx .= sprintf('<trkpt lat="%.6f" lon="%.6f"><time>%s</time></trkpt>' . "\n", $lat, $lon, gmdate('Y-m-d\\TH:i:s\\Z', $start + $minute * 60));
        }

        $gpx .= '</trkseg></trk></gpx>';

        $tmpFile = tempnam(sys_get_temp_dir(), 'privacy_gpx_') . '.gpx';
        file_put_contents($tmpFile, $gpx);

        return $tmpFile;
    }

    /**
     * @return list<TrackImportCandidate>
     */
    private function candidates(): array
    {
        $em = $this->em();
        $em->clear();

        return $em->getRepository(TrackImportCandidate::class)->findBy(['user' => $this->user()], ['id' => 'ASC']);
    }

    private function clearCandidates(): void
    {
        $em = $this->em();

        foreach ($this->candidates() as $candidate) {
            $em->remove($candidate);
        }

        $em->flush();
    }

    private function newestTrackOfUser(): Track
    {
        $em = $this->em();
        $em->clear();

        $track = $em->getRepository(Track::class)->findOneBy(['user' => $this->user()], ['id' => 'DESC']);
        self::assertInstanceOf(Track::class, $track);

        return $track;
    }

    /**
     * Die Tracks dieses Tests sollen andere Tests, die nach Touren ohne eigenen Track suchen,
     * nicht beeinflussen.
     */
    private function disableTracksOfUser(): void
    {
        $em = $this->em();
        $em->clear();

        $em->createQuery('UPDATE ' . Track::class . ' t SET t.enabled = false WHERE t.user = :user AND t.id > :lastFixtureTrackId')
            ->setParameter('user', $this->user())
            ->setParameter('lastFixtureTrackId', $this->lastTrackIdBeforeTest)
            ->execute();
    }

    private function user(): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => self::USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
