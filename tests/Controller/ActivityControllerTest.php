<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Activity\ActivityFileStorage;
use App\Criticalmass\Activity\ActivityImporter;
use App\Criticalmass\Activity\ActivityMetadata;
use App\Entity\Activity;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Tests\Criticalmass\Activity\ActivityTestFiles;

/**
 * Aktivitäten sind privat und vorerst nur für Konten mit ROLE_ACTIVITIES da.
 */
class ActivityControllerTest extends AbstractControllerTestCase
{
    protected const string YEAR_ACTIVITIES = 'Aktivitäten 2';
    protected const string YEAR_HOURS = 'Stunden 1';
    protected const string MONTH_COUNT = '· ';

    private const string OWNER_EMAIL = 'testuser@criticalmass.in';
    private const string SOURCE = 'test';

    /** @var array<int, array<string>|null> Rollen vor dem Test, je Konto */
    private array $originalRoles = [];

    protected function tearDown(): void
    {
        $manager = $this->manager();
        $manager->clear();
        $storage = static::getContainer()->get(ActivityFileStorage::class);

        foreach ($manager->getRepository(Activity::class)->findBy(['source' => self::SOURCE]) as $activity) {
            $storage->delete($activity->getFilename());
            $manager->remove($activity);
        }

        foreach ($this->originalRoles as $id => $roles) {
            $manager->find(User::class, $id)?->setRoles($roles);
        }

        $manager->flush();

        parent::tearDown();
    }

    public function testGuestsAreSentToTheLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', '/aktivitaeten');

        $this->assertResponseRedirects();
    }

    public function testANumberIsAnsweredTheSameWhetherItExistsOrNot(): void
    {
        $client = static::createClient();
        $existing = '/aktivitaeten/' . $this->activity($this->otherUser(), 'Fremde Fahrt', 'Ride', '2026-05-05 10:00:00')->getId();
        $missing = '/aktivitaeten/999999998';

        foreach ([$existing, $missing] as $path) {
            $client->request('GET', $path);
            $this->assertResponseRedirects();
            $this->assertStringEndsWith('/login', (string) $client->getResponse()->headers->get('Location'), $path);
        }

        $this->loginAs($client, self::OWNER_EMAIL);

        foreach ([$existing, $missing] as $path) {
            $client->request('GET', $path);
            $this->assertResponseStatusCodeSame(403, $path);
        }

        $this->grant($client, self::OWNER_EMAIL);

        foreach ([$existing, $missing] as $path) {
            $client->request('GET', $path);
            $this->assertResponseStatusCodeSame(404, $path);
        }
    }

    public function testNoPageMayBeStored(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $activity = $this->activity($owner, 'Abendradfahrt', 'Ride', '2024-05-03 16:00:00');

        foreach (['', '/' . $activity->getId(), '/leistung', '/heatmap', '/heatmap/2024', '/kalender', '/kalender/2024', '/kalender/2024/05'] as $path) {
            $client->request('GET', '/aktivitaeten' . $path);

            $this->assertLessThan(400, $client->getResponse()->getStatusCode(), $path);
            $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cacheControl, $path);
            $this->assertStringContainsString('private', $cacheControl, $path);
        }
    }

    public function testAccountsWithoutTheRoleAreRefused(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER_EMAIL);

        $client->request('GET', '/aktivitaeten');
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(0, $client->request('GET', '/')->filter('a[href="/aktivitaeten"]')->count());
    }

    public function testTheListShowsOwnActivitiesWithTotals(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $this->activity($owner, 'Abendradfahrt', 'Ride', '2026-05-03 16:00:00');
        $this->activity($owner, 'Mittagsspaziergang', 'Walk', '2025-05-04 10:00:00');
        $this->activity($this->otherUser(), 'Fremde Fahrt', 'Ride', '2026-05-05 10:00:00');

        $crawler = $client->request('GET', '/aktivitaeten');

        $this->assertResponseIsSuccessful();
        $text = $crawler->filter('#activity-list')->text();
        $this->assertStringContainsString('Abendradfahrt', $text);
        $this->assertStringContainsString('Mittagsspaziergang', $text);
        $this->assertStringNotContainsString('Fremde Fahrt', $text);
        $this->assertStringContainsString('03.05.2026 18:00', $text, 'Ortszeit der Aktivität, nicht UTC');
        $this->assertGreaterThan(0, $crawler->filter('a[href="/aktivitaeten"]')->count(), 'Menüpunkt');

        $crawler = $client->request('GET', '/aktivitaeten?sport=walk');
        $text = $crawler->filter('#activity-list tbody')->text();
        $this->assertStringContainsString('Mittagsspaziergang', $text);
        $this->assertStringNotContainsString('Abendradfahrt', $text);

        $crawler = $client->request('GET', '/aktivitaeten?year=2026');
        $text = $crawler->filter('#activity-list tbody')->text();
        $this->assertStringContainsString('Abendradfahrt', $text);
        $this->assertStringNotContainsString('Mittagsspaziergang', $text);

        $client->request('GET', '/aktivitaeten?sport=quatsch&year=abc');
        $this->assertResponseIsSuccessful();
    }

    public function testTheViewShowsNumbersMapAndCurves(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $activity = $this->activity($owner, 'Abendradfahrt', 'Ride', '2026-05-03 16:00:00');

        $crawler = $client->request('GET', '/aktivitaeten/' . $activity->getId());

        $this->assertResponseIsSuccessful();
        $this->assertSame('Abendradfahrt', $crawler->filter('h1')->text());
        $this->assertStringContainsString('30:00', $crawler->filter('#activity-numbers')->text());
        $this->assertCount(1, $crawler->filter('[data-controller="map--map"][data-map--map-polyline-value]'));
        $this->assertCount(1, $crawler->filter('[data-controller="track-analysis"]'));
        $this->assertStringContainsString('5 km', str_replace("\u{a0}", ' ', $crawler->filter('#activity-best-efforts')->text()));
    }

    public function testForeignActivitiesAreNotFoundEvenForAdmins(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);
        $foreign = $this->activity($this->otherUser(), 'Fremde Fahrt', 'Ride', '2026-05-05 10:00:00');

        $client->request('GET', '/aktivitaeten/' . $foreign->getId());
        $this->assertResponseStatusCodeSame(404);

        $admin = null;

        foreach ($this->manager()->getRepository(User::class)->findAll() as $candidate) {
            if ($candidate->hasRole('ROLE_ADMIN') && $candidate->getId() !== $foreign->getUser()->getId()) {
                $admin = $candidate;

                break;
            }
        }

        if ($admin instanceof User) {
            $this->grant($client, (string) $admin->getEmail());
            $client->request('GET', '/aktivitaeten/' . $foreign->getId());
            $this->assertResponseStatusCodeSame(404);
        }
    }

    public function testTheYearCalendarSumsMonthsAndLinksThem(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $this->activity($owner, 'Abendradfahrt', 'Ride', '2024-05-03 16:00:00');
        $this->activity($owner, 'Mittagsspaziergang', 'Walk', '2024-05-04 10:00:00');
        $this->activity($this->otherUser(), 'Fremde Fahrt', 'Ride', '2024-05-05 10:00:00');

        $crawler = $client->request('GET', '/aktivitaeten/kalender/2024');

        $this->assertResponseIsSuccessful();
        $totals = preg_replace('/\s+/', ' ', $crawler->filter('#activity-calendar-totals')->text());
        $this->assertStringContainsString(static::YEAR_ACTIVITIES, $totals);
        $this->assertStringContainsString(static::YEAR_HOURS, $totals);

        $may = $crawler->filter('a[href="/aktivitaeten/kalender/2024/05"]');
        $this->assertCount(1, $may);
        $this->assertStringContainsString('Mai', $may->text());
        $this->assertStringContainsString(static::MONTH_COUNT . '2', $may->text());
        $this->assertStringContainsString(static::MONTH_COUNT . '0', $crawler->filter('a[href="/aktivitaeten/kalender/2024/06"]')->text());
    }

    public function testTheMonthCalendarPutsAnActivityOnItsLocalDay(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        // 30.04. 22:30 UTC ist in Berlin der 01.05. um 00:30 Uhr.
        $this->activity($owner, 'Nachtfahrt', 'Ride', '2024-04-30 22:30:00');

        $crawler = $client->request('GET', '/aktivitaeten/kalender/2024/05');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Nachtfahrt', $crawler->filter('#activity-calendar-month table')->text());
        $this->assertCount(1, $crawler->filter('a[rel="prev"][href="/aktivitaeten/kalender/2024/04"]'));

        $crawler = $client->request('GET', '/aktivitaeten/kalender/2024/04');
        $this->assertStringNotContainsString('Nachtfahrt', $crawler->filter('#activity-calendar-month table')->text());

        // Kein Monat 13: Die Route passt nicht; der Router versucht es noch mit Schrägstrich am Ende.
        $client->request('GET', '/aktivitaeten/kalender/2024/13');
        $client->followRedirect();
        $this->assertResponseStatusCodeSame(404);
    }

    public function testTheCalendarEntryOpensTheNewestYear(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $this->activity($owner, 'Abendradfahrt', 'Ride', '2024-05-03 16:00:00');

        $client->request('GET', '/aktivitaeten/kalender');

        $this->assertResponseRedirects('/aktivitaeten/kalender/2024');
    }

    public function testThePowerCurveShowsOwnRecordsPerYear(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $this->activity($owner, 'Starke Fahrt', 'Ride', '2024-05-03 16:00:00', 300);
        $weaker = $this->activity($owner, 'Lockere Fahrt', 'Ride', '2025-05-03 16:00:00', 180);
        $this->activity($owner, 'Ohne Sensor', 'Ride', '2025-05-04 16:00:00');
        $this->activity($this->otherUser(), 'Fremde Fahrt', 'Ride', '2025-05-05 10:00:00', 900);

        $crawler = $client->request('GET', '/aktivitaeten/leistung');
        $this->assertResponseIsSuccessful();
        $text = str_replace("\u{a0}", ' ', $crawler->filter('#activity-power tbody')->text());
        $this->assertStringContainsString('5 min', $text);
        $this->assertStringContainsString('300 W', $text);
        $this->assertStringContainsString('Starke Fahrt', $text);
        $this->assertStringNotContainsString('Lockere Fahrt', $text);
        $this->assertStringNotContainsString('Fremde Fahrt', $text);

        $crawler = $client->request('GET', '/aktivitaeten/leistung?year=2025');
        $text = str_replace("\u{a0}", ' ', $crawler->filter('#activity-power tbody')->text());
        $this->assertStringContainsString('180 W', $text);
        $this->assertStringContainsString('Lockere Fahrt', $text);
        $curves = json_decode((string) $crawler->filter('[data-controller="power-curve"]')->attr('data-power-curve-curves-value'), true);
        $this->assertSame(['2025', 'Alle Jahre'], array_column($curves, 'label'));
        $this->assertSame(['x' => 1, 'y' => 180], $curves[0]['points'][0]);
        $this->assertSame(['x' => 1, 'y' => 300], $curves[1]['points'][0]);

        $crawler = $client->request('GET', '/aktivitaeten/' . $weaker->getId());
        $this->assertCount(1, $crawler->filter('[data-controller="power-curve"]'));
    }

    public function testAnIndoorRideHasNumbersAndCurvesButNoMap(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $file = tempnam(sys_get_temp_dir(), 'activity_');
        file_put_contents($file, ActivityTestFiles::indoorFit());
        $result = static::getContainer()->get(ActivityImporter::class)->import($owner, $file, 'rolle.fit', new ActivityMetadata(self::SOURCE, null, 'Auf der Rolle', 'Virtual Ride'));
        unlink($file);

        $this->assertNotNull($result->activity, (string) $result->reason);
        $this->manager()->flush();
        $this->assertNull($result->activity->getPolyline());
        $this->assertNull($result->activity->getStartLatitude());
        $this->assertSame(220, $result->activity->getPowerCurve()[600] ?? null);

        $crawler = $client->request('GET', '/aktivitaeten/' . $result->activity->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-controller="map--map"]'));
        $this->assertCount(1, $crawler->filter('[data-controller="power-curve"]'));
        $series = json_decode((string) $crawler->filter('[data-controller="track-analysis"]')->attr('data-track-analysis-series-value'), true);
        $this->assertArrayHasKey('time', $series);
        $this->assertArrayNotHasKey('distance', $series);
        $numbers = str_replace("\u{a0}", ' ', $crawler->filter('#activity-numbers')->text());
        $this->assertStringContainsString('6,00 km', $numbers);
        $this->assertStringContainsString('10:00', $numbers);

        foreach (['/aktivitaeten', '/aktivitaeten/kalender/2026', '/aktivitaeten/kalender/2026/01'] as $path) {
            $client->request('GET', $path);
            $this->assertResponseIsSuccessful($path);
        }
    }

    public function testThePowerCurveWithoutSensorDataIsEmpty(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $activity = $this->activity($owner, 'Ohne Sensor', 'Ride', '2025-05-04 16:00:00');

        $crawler = $client->request('GET', '/aktivitaeten/leistung');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-controller="power-curve"]'));

        $crawler = $client->request('GET', '/aktivitaeten/' . $activity->getId());
        $this->assertCount(0, $crawler->filter('[data-controller="power-curve"]'));
    }

    public function testTheHeatmapLoadsOwnActivitiesYearByYear(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $this->activity($owner, 'Silvesterfahrt', 'Ride', '2025-12-31 23:30:00');
        $this->activity($owner, 'Neujahrsspaziergang', 'Walk', '2026-01-01 12:00:00');
        $this->activity($this->otherUser(), 'Fremde Fahrt', 'Ride', '2026-05-05 10:00:00');

        $crawler = $client->request('GET', '/aktivitaeten/heatmap');

        $this->assertResponseIsSuccessful();
        $map = $crawler->filter('[data-controller="map--user-heatmap"]');
        $this->assertSame(
            ['/aktivitaeten/heatmap/2026', '/aktivitaeten/heatmap/2025'],
            json_decode((string) $map->attr('data-map--user-heatmap-urls-value'), true),
        );
        $this->assertSame(['', '2026', '2025'], $crawler->filter('select[name="year"] option')->extract(['value']));
        $sports = $crawler->filter('select[name="sport"] option')->extract(['value']);
        sort($sports);
        $this->assertSame(['', 'ride', 'walk'], $sports);

        $client->request('GET', '/aktivitaeten/heatmap/2025');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $tracks = $this->heatmapTracks($client);
        $this->assertCount(1, $tracks);
        $this->assertSame(['date', 'sport', 'polyline'], array_keys($tracks[0]));
        $this->assertSame('2026-01-01', $tracks[0]['date'], 'Ortstag der Aktivität, nicht UTC');
        $this->assertSame('ride', $tracks[0]['sport']);
        $this->assertNotSame('', $tracks[0]['polyline']);

        $client->request('GET', '/aktivitaeten/heatmap/2026');
        $this->assertSame(['walk'], array_column($this->heatmapTracks($client), 'sport'));
    }

    public function testTheHeatmapNeedsTheRole(): void
    {
        $client = static::createClient();

        foreach (['/aktivitaeten/heatmap', '/aktivitaeten/heatmap/2026'] as $path) {
            $client->request('GET', $path);
            $this->assertResponseRedirects();
        }

        $this->loginAs($client, self::OWNER_EMAIL);

        foreach (['/aktivitaeten/heatmap', '/aktivitaeten/heatmap/2026'] as $path) {
            $client->request('GET', $path);
            $this->assertResponseStatusCodeSame(403);
        }
    }

    /** @return list<array{date: string, sport: string, polyline: string}> */
    private function heatmapTracks(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['tracks'];
    }

    private function grant(KernelBrowser $client, string $email): User
    {
        $user = $this->getUser($email);
        $this->originalRoles[(int) $user->getId()] ??= array_values(array_diff($user->getRoles(), ['ROLE_ACTIVITIES']));
        $user->setRoles(array_values(array_unique([...$user->getRoles(), 'ROLE_ACTIVITIES'])));
        $this->manager()->flush();

        $client->loginUser($user, 'user');

        return $user;
    }

    private function otherUser(): User
    {
        return $this->manager()->getRepository(User::class)->createQueryBuilder('u')
            ->where('u.email != :email')
            ->setParameter('email', self::OWNER_EMAIL)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleResult();
    }

    private function activity(User $user, string $title, string $sport, string $start, ?int $watts = null): Activity
    {
        $file = tempnam(sys_get_temp_dir(), 'activity_');
        file_put_contents($file, ActivityTestFiles::gpx($start, watts: $watts));

        $result = static::getContainer()->get(ActivityImporter::class)->import($user, $file, 'fahrt.gpx', new ActivityMetadata(self::SOURCE, null, $title, $sport));
        unlink($file);

        $this->assertNotNull($result->activity, (string) $result->reason);
        $this->manager()->flush();

        return $result->activity;
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
