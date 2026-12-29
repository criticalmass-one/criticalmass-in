<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Track;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class HeatmapControllerTest extends AbstractControllerTestCase
{
    private const string TESTUSER = 'testuser@criticalmass.in';
    private const string WITHOUT_TRACKS = 'admin@criticalmass.in';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testGuestsMustLogIn(): void
    {
        foreach (['/profile/heatmap', '/profile/heatmap/tracks'] as $path) {
            $this->client->request('GET', $path);

            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        }
    }

    public function testOnlyTheOwnVisibleTracksAreDelivered(): void
    {
        $this->loginAs($this->client, self::TESTUSER);
        $expected = $this->visibleTracks(self::TESTUSER);
        self::assertNotEmpty($expected);

        $tracks = $this->fetchTracks();

        self::assertCount(count($expected), $tracks);

        foreach ($expected as $i => $track) {
            $ride = $track->getRide();
            $localDate = (clone $ride->getDateTime())->setTimezone(new \DateTimeZone($ride->getCity()->getTimezone()))->format('Y-m-d');

            self::assertSame(['date', 'city', 'polyline'], array_keys($tracks[$i]));
            self::assertSame($localDate, $tracks[$i]['date']);
            self::assertSame($ride->getCity()->getCity(), $tracks[$i]['city']);
            self::assertNotSame('', $tracks[$i]['polyline']);
        }
    }

    public function testTracksWithAnEmptyPolylineAreLeftOut(): void
    {
        $this->loginAs($this->client, self::TESTUSER);
        $expected = $this->visibleTracks(self::TESTUSER);
        $connection = self::getContainer()->get('doctrine')->getConnection();
        $emptied = $expected[0]->getId();
        $before = $connection->fetchAllAssociative('SELECT id, polyline FROM track_polyline WHERE track_id = ?', [$emptied]);
        self::assertNotEmpty($before);

        $connection->executeStatement("UPDATE track_polyline SET polyline = '' WHERE track_id = ?", [$emptied]);

        try {
            self::assertCount(count($expected) - 1, $this->fetchTracks());
        } finally {
            foreach ($before as $row) {
                $connection->executeStatement('UPDATE track_polyline SET polyline = ? WHERE id = ?', [$row['polyline'], $row['id']]);
            }
        }
    }

    public function testTracksAreNotCached(): void
    {
        $this->loginAs($this->client, self::TESTUSER);
        $this->fetchTracks();

        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
    }

    public function testThePageOffersTheYearsAndCitiesOfTheUser(): void
    {
        $this->loginAs($this->client, self::TESTUSER);
        $tracks = $this->fetchTracks();

        $crawler = $this->client->request('GET', '/profile/heatmap');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');

        $years = array_values(array_unique(array_map(static fn (array $track): string => substr($track['date'], 0, 4), $tracks)));
        rsort($years);
        $cities = array_values(array_unique(array_column($tracks, 'city')));
        sort($cities);

        self::assertSame(['', ...$years], $crawler->filter('select[name="year"] option')->extract(['value']));
        self::assertSame(['', ...$cities], $crawler->filter('select[name="city"] option')->extract(['value']));
        self::assertCount(1, $crawler->filter('input[type="date"][name="from"]'));
        self::assertCount(1, $crawler->filter('input[type="date"][name="until"]'));
    }

    public function testAUserWithoutTracksGetsAnEmptyMap(): void
    {
        $this->loginAs($this->client, self::WITHOUT_TRACKS);

        self::assertSame([], $this->fetchTracks());

        $this->client->request('GET', '/profile/heatmap');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('select[name="city"]');
    }

    public function testProfileAndTrackListLinkTheHeatmap(): void
    {
        $this->loginAs($this->client, self::TESTUSER);

        foreach (['/profile/', '/track/list'] as $path) {
            $this->client->request('GET', $path);

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('a[href="/profile/heatmap"]');
        }
    }

    /** @return list<array{date: string, city: string, polyline: string}> */
    private function fetchTracks(): array
    {
        $this->client->request('GET', '/profile/heatmap/tracks');
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['tracks'];
    }

    /** @return list<Track> */
    private function visibleTracks(string $email): array
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);

        return $em->getRepository(Track::class)->findBy(['user' => $user, 'enabled' => true, 'deleted' => false], ['id' => 'ASC']);
    }
}
