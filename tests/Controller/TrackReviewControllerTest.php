<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Geo\Coord\Coord;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Die Track-Hälfte der Prüfseite: je Datei ein Formular (Tour wählen, übernehmen, verwerfen)
 * und die Sammelaktionen.
 */
class TrackReviewControllerTest extends AbstractControllerTestCase
{
    private const string REVIEW_URL = '/upload/review';
    private const string USER_EMAIL = 'testuser@criticalmass.in';

    public function testTheReviewPageShowsWhyARideWasSuggested(): void
    {
        $client = $this->client();
        $ride = $this->ride();
        $candidate = $this->candidate($ride, $ride, [[
            'ride' => $ride->getId(), 'score' => 1.0, 'distance' => 23, 'timestamp' => $ride->getDateTime()->getTimestamp() + 600,
            'kilometers' => 17.4, 'minutes' => 95, 'shared' => 0.0, 'cityCenter' => false,
        ]]);

        $crawler = $client->request('GET', self::REVIEW_URL);

        $card = $crawler->filter(sprintf('form[name="track_%d"]', $candidate->getId()))->closest('.card');
        $text = str_replace("\u{a0}", ' ', $card->text());
        $this->assertStringContainsString('Treffpunkt 23 m', $text);
        $this->assertStringContainsString('Danach 17,4 km', $text);
        $this->assertSame((string) $ride->getId(), $card->filter('select option[selected]')->attr('value'));
    }

    public function testConfirmingImportsTheTrackToTheChosenRide(): void
    {
        $client = $this->client();
        $ride = $this->ride();
        $candidate = $this->candidate($ride, null);
        $id = $candidate->getId();
        $before = $this->countTracks($ride);

        $crawler = $client->request('GET', self::REVIEW_URL);
        $form = $crawler->filter(sprintf('button[name="track_%d[confirm]"]', $id))->form([
            sprintf('track_%d[ride]', $id) => (string) $ride->getId(),
        ]);
        $client->submit($form);

        $this->assertResponseRedirects(self::REVIEW_URL);
        $this->assertNull($this->em()->find(TrackImportCandidate::class, $id));
        $this->assertSame($before + 1, $this->countTracks($ride));
    }

    public function testARideOutsideTheTimeWindowIsRefused(): void
    {
        $client = $this->client();
        [$ride, $otherDay] = $this->twoRidesDaysApart();
        $candidate = $this->candidate($ride, null);
        $id = $candidate->getId();

        $crawler = $client->request('GET', self::REVIEW_URL);
        $form = $crawler->filter(sprintf('button[name="track_%d[confirm]"]', $id))->form();
        $form->disableValidation();
        $form->setValues([sprintf('track_%d[ride]', $id) => (string) $otherDay->getId()]);
        $client->submit($form);

        $this->assertResponseRedirects(self::REVIEW_URL);
        $this->assertNotNull($this->em()->find(TrackImportCandidate::class, $id));
        $this->assertSame(0, $this->countTracks($otherDay, $this->user()));
    }

    public function testRejectingRemovesTheCandidateAndItsFile(): void
    {
        $client = $this->client();
        $candidate = $this->candidate($this->ride(), null);
        $id = $candidate->getId();
        $path = (string) $candidate->getTrackFilename();

        $crawler = $client->request('GET', self::REVIEW_URL);
        $client->submit($crawler->filter(sprintf('button[name="track_%d[reject]"]', $id))->form());

        $this->assertResponseRedirects(self::REVIEW_URL);
        $this->assertNull($this->em()->find(TrackImportCandidate::class, $id));
        $this->assertFalse($this->filesystem()->fileExists($path));
    }

    public function testRejectingAllUnresolvedKeepsTheMatchedOnes(): void
    {
        $client = $this->client();
        $ride = $this->ride();
        $matched = $this->candidate($ride, $ride);
        $unresolved = $this->candidate($ride, null);

        $crawler = $client->request('GET', self::REVIEW_URL);
        $client->submit($crawler->filter('button[name="track_review_bulk[rejectUnresolved]"]')->form());

        $this->assertResponseRedirects(self::REVIEW_URL);
        $this->assertNull($this->em()->find(TrackImportCandidate::class, $unresolved->getId()));
        $this->assertNotNull($this->em()->find(TrackImportCandidate::class, $matched->getId()));
    }

    public function testConfirmingAllImportsTheMatchedOnes(): void
    {
        $client = $this->client();
        $ride = $this->ride();
        $matched = $this->candidate($ride, $ride);
        $unresolved = $this->candidate($ride, null);
        $before = $this->countTracks($ride);

        $crawler = $client->request('GET', self::REVIEW_URL);
        $client->submit($crawler->filter('button[name="track_review_bulk[confirmAll]"]')->form());

        $this->assertResponseRedirects(self::REVIEW_URL);
        $this->assertNull($this->em()->find(TrackImportCandidate::class, $matched->getId()));
        $this->assertNotNull($this->em()->find(TrackImportCandidate::class, $unresolved->getId()));
        $this->assertSame($before + 1, $this->countTracks($ride));
    }

    /**
     * Ein gescheiterter Import setzt den EntityManager zurück; die übrigen Dateien der
     * Sammelaktion müssen trotzdem durchlaufen, samt Zusage zur Tour.
     */
    public function testABrokenFileDoesNotHoldUpTheOthers(): void
    {
        $client = $this->client();
        $ride = $this->ride();
        $first = $this->candidate($ride, $ride);
        $broken = $this->candidate($ride, $ride);
        $last = $this->candidate($ride, $ride);
        $this->filesystem()->write((string) $broken->getTrackFilename(), $this->unreadableGpx());
        $before = $this->countTracks($ride);

        $crawler = $client->request('GET', self::REVIEW_URL);
        $client->submit($crawler->filter('button[name="track_review_bulk[confirmAll]"]')->form());

        $this->assertResponseRedirects(self::REVIEW_URL);
        $this->assertNull($this->em()->find(TrackImportCandidate::class, $first->getId()));
        $this->assertNotNull($this->em()->find(TrackImportCandidate::class, $broken->getId()));
        $this->assertNull($this->em()->find(TrackImportCandidate::class, $last->getId()));
        $this->assertSame($before + 2, $this->countTracks($ride));
        $this->assertTrue($this->filesystem()->fileExists((string) $broken->getTrackFilename()));

        $text = $client->followRedirect()->filter('body')->text();
        $this->assertStringContainsString('2 Track(s) übernommen.', $text);
        $this->assertStringContainsString('1 Datei(en) konnten nicht übernommen werden', $text);
    }

    public function testAFailedConfirmationKeepsTheCandidateForAnotherTry(): void
    {
        $client = $this->client();
        $ride = $this->ride();
        $candidate = $this->candidate($ride, null);
        $id = $candidate->getId();
        $path = (string) $candidate->getTrackFilename();
        $content = $this->filesystem()->read($path);
        $this->filesystem()->write($path, $this->unreadableGpx());
        $before = $this->countTracks($ride);

        $crawler = $client->request('GET', self::REVIEW_URL);
        $form = $crawler->filter(sprintf('button[name="track_%d[confirm]"]', $id))->form([
            sprintf('track_%d[ride]', $id) => (string) $ride->getId(),
        ]);
        $client->submit($form);

        $this->assertResponseRedirects(self::REVIEW_URL);
        $this->assertStringContainsString('konnte nicht übernommen werden', $client->followRedirect()->filter('body')->text());
        $this->assertSame($before, $this->countTracks($ride));

        $this->filesystem()->write($path, $content);
        $client->submit($form);

        $this->assertNull($this->em()->find(TrackImportCandidate::class, $id));
        $this->assertSame($before + 1, $this->countTracks($ride));
    }

    public function testASecondClickReturnsToTheReviewPage(): void
    {
        $client = $this->client();
        $ride = $this->ride();
        $id = $this->candidate($ride, null)->getId();
        $before = $this->countTracks($ride);

        $crawler = $client->request('GET', self::REVIEW_URL);
        $form = $crawler->filter(sprintf('button[name="track_%d[confirm]"]', $id))->form([
            sprintf('track_%d[ride]', $id) => (string) $ride->getId(),
        ]);
        $client->submit($form);
        $client->submit($form);

        $this->assertResponseRedirects(self::REVIEW_URL);
        $this->assertSame($before + 1, $this->countTracks($ride));
        $this->assertStringContainsString('bereits übernommen oder verworfen', $client->followRedirect()->filter('body')->text());
    }

    public function testTheBulkFormNeedsItsToken(): void
    {
        $client = $this->client();

        $client->request('POST', '/upload/review/tracks', ['track_review_bulk' => ['confirmAll' => '']]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnotherUsersCandidateIsForbidden(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'cyclist@criticalmass.in');

        $ride = $this->ride();
        $candidate = $this->candidate($ride, $ride);
        $client->request('POST', sprintf('/upload/review/track/%d', $candidate->getId()), [sprintf('track_%d', $candidate->getId()) => ['reject' => '']]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->em()->find(TrackImportCandidate::class, $candidate->getId()));
    }

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER_EMAIL);

        // Reste früherer Läufe würden die Sammelaktionen mitzählen.
        foreach ($this->em()->getRepository(TrackImportCandidate::class)->findBy(['user' => $this->user()]) as $leftover) {
            $this->em()->remove($leftover);
        }
        $this->em()->flush();

        return $client;
    }

    private function ride(): Ride
    {
        $ride = $this->em()->getRepository(Ride::class)->findOneBy(['enabled' => true], ['dateTime' => 'DESC']);
        $this->assertInstanceOf(Ride::class, $ride);

        return $ride;
    }

    /**
     * @return array{0: Ride, 1: Ride}
     */
    private function twoRidesDaysApart(): array
    {
        /** @var list<Ride> $rides */
        $rides = $this->em()->getRepository(Ride::class)->findBy(['enabled' => true], ['dateTime' => 'DESC'], 200);

        foreach ($rides as $ride) {
            if (abs($ride->getDateTime()->getTimestamp() - $rides[0]->getDateTime()->getTimestamp()) > 3 * 86400) {
                return [$rides[0], $ride];
            }
        }

        self::fail('Fixtures must provide rides several days apart');
    }

    /**
     * @param list<array<string, mixed>> $matchInfo
     */
    private function candidate(Ride $startingAt, ?Ride $assignedTo, array $matchInfo = []): TrackImportCandidate
    {
        $hash = sha1(uniqid('review', true));
        $path = sprintf('candidates/%s.gpx', $hash);
        $start = \DateTime::createFromInterface($startingAt->getDateTime());
        $latitude = (float) ($startingAt->getLatitude() ?? $startingAt->getCity()?->getLatitude());
        $longitude = (float) ($startingAt->getLongitude() ?? $startingAt->getCity()?->getLongitude());

        $this->filesystem()->write($path, $this->gpx($start));

        $candidate = (new TrackImportCandidate())
            ->setUser($this->user())
            ->setRide($assignedTo)
            ->setSource(TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->setType('Ride')
            ->setName('review-test')
            ->setOriginalName('review-test.gpx')
            ->setFileHash($hash)
            ->setTrackFilename($path)
            ->setStartDateTime($start)
            ->setStartCoord(new Coord($latitude, $longitude))
            ->setEndCoord(new Coord($latitude + 0.01, $longitude))
            ->setElapsedTime(3600)
            ->setDistance(5000.0)
            ->setPolyline('}_~iHnkxh@')
            ->setMatchInfo([] !== $matchInfo ? $matchInfo : null);

        $this->em()->persist($candidate);
        $this->em()->flush();

        return $candidate;
    }

    private function gpx(\DateTime $start): string
    {
        $gpx = '<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" creator="test"><trk><trkseg>';
        $time = clone $start;

        for ($i = 0; $i < 30; ++$i) {
            $gpx .= sprintf('<trkpt lat="%.6f" lon="%.6f"><time>%s</time></trkpt>', 53.55 + $i * 0.001, 9.99, $time->format('Y-m-d\TH:i:s\Z'));
            $time->modify('+2 minutes');
        }

        return $gpx . '</trkseg></trk></gpx>';
    }

    private function unreadableGpx(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" creator="test"><trk><trkseg><trkpt lat="53.55" lon="9.99"><time>kaputt</time></trkpt></trkseg></trk></gpx>';
    }

    private function countTracks(Ride $ride, ?User $user = null): int
    {
        $builder = $this->em()->getRepository(Track::class)->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.ride = :ride')
            ->setParameter('ride', $ride);

        if (null !== $user) {
            $builder->andWhere('t.user = :user')->setParameter('user', $user);
        }

        return (int) $builder->getQuery()->getSingleScalarResult();
    }

    private function user(): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => self::USER_EMAIL]);
        $this->assertInstanceOf(User::class, $user);

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function filesystem(): FilesystemOperator
    {
        return static::getContainer()->get('oneup_flysystem.flysystem_track_track_filesystem');
    }
}
