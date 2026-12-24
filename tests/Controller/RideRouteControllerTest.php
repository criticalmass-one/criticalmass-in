<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Activity\GpxPointReader;
use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Criticalmass\PlannedRoute\RoutePointReader;
use App\Criticalmass\RideDuplicates\RideMerger\RideMerger;
use App\Criticalmass\RideRoute\RideRouteException;
use App\Criticalmass\RideRoute\RideRouteGpx;
use App\Criticalmass\RideRoute\RideRouteManager;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\BlockedCity;
use App\Entity\City;
use App\Entity\PlannedRoute;
use App\Entity\Ride;
use App\Entity\RideRoute;
use App\Entity\User;
use App\Form\Type\RideRouteType;
use App\Repository\RideRouteRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Tests\Criticalmass\PlannedRoute\RouteTestFiles;

/**
 * Der Routenverlauf einer Tour: Jedes angemeldete Konto darf ihn setzen, ersetzen und
 * entfernen; die Zeilen bleiben dabei stehen. Öffentlich ist er, solange die Tour es ist.
 */
class RideRouteControllerTest extends AbstractControllerTestCase
{
    private const string USER_EMAIL = 'testuser@criticalmass.in';
    private const string OTHER_EMAIL = 'cyclist@criticalmass.in';
    private const string PLANNED_SOURCE = 'test';
    private const string RIDE_SLUG_PREFIX = 'ride-route-test-';

    private KernelBrowser $client;

    /** Höchste Nummer vor dem Test: Alles darüber hat der Test angelegt. */
    private int $lastRideRouteId = 0;

    /** @var array<int, array<string>> Rollen vor dem Test, je Konto */
    private array $originalRoles = [];

    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();

        $this->lastRideRouteId = (int) $this->manager()->createQuery('SELECT MAX(rr.id) FROM ' . RideRoute::class . ' rr')->getSingleScalarResult();

        foreach ([self::USER_EMAIL, self::OTHER_EMAIL] as $email) {
            $this->resetLimiters($this->getUser($email));
        }
    }

    protected function tearDown(): void
    {
        $manager = $this->manager();
        $manager->clear();

        $manager->createQuery('DELETE FROM ' . RideRoute::class . ' rr WHERE rr.id > :id')->setParameter('id', $this->lastRideRouteId)->execute();
        $manager->createQuery('DELETE FROM ' . PlannedRoute::class . ' pr WHERE pr.source = :source')->setParameter('source', self::PLANNED_SOURCE)->execute();
        $manager->createQuery('DELETE FROM ' . Ride::class . ' r WHERE r.slug LIKE :slug')->setParameter('slug', self::RIDE_SLUG_PREFIX . '%')->execute();
        $manager->createQuery('DELETE FROM ' . BlockedCity::class . ' b WHERE b.description = :description')->setParameter('description', self::RIDE_SLUG_PREFIX)->execute();

        foreach ($this->originalRoles as $id => $roles) {
            $manager->find(User::class, $id)?->setRoles($roles);
        }

        $manager->flush();

        foreach ([self::USER_EMAIL, self::OTHER_EMAIL] as $email) {
            $this->resetLimiters($this->getUser($email));
        }

        foreach ($this->directories as $directory) {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            @rmdir($directory);
        }

        parent::tearDown();
    }

    public function testGuestsAreSentToTheLogin(): void
    {
        $ride = $this->ride();

        $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));

        foreach (['caldera_criticalmass_ride_route', 'caldera_criticalmass_ride_route_remove'] as $route) {
            $this->client->request('POST', $this->path($ride, $route));
            $this->assertResponseRedirects();
            $this->assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'), $route);
        }

        $this->assertSame([], $this->routes($ride));

        $crawler = $this->client->request('GET', $this->path($ride));
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('a[href$="/routenverlauf"]'), 'Gäste sehen keinen Einstieg ins Formular.');
    }

    public function testAnyAccountSetsTheRouteFromAGpxFile(): void
    {
        $ride = $this->ride();
        $user = $this->login(self::USER_EMAIL);
        $this->assertNotContains('ROLE_ACTIVITIES', $user->getRoles());
        $this->assertNotContains('ROLE_ADMIN', $user->getRoles());

        $crawler = $this->client->request('GET', $this->path($ride));
        $this->assertResponseIsSuccessful();
        $entry = $crawler->filter(sprintf('.dropdown-menu a.dropdown-item[href="%s"]', $this->path($ride, 'caldera_criticalmass_ride_route')));
        $this->assertCount(1, $entry, 'Der Einstieg steht im Aufklappmenü der Tour.');
        $this->assertSame('Routenverlauf', trim($entry->text()));
        $this->assertCount(0, $crawler->filter('#ride-route'));
        $this->assertNull($crawler->filter('[data-controller="map--ride-map"]')->attr('data-map--ride-map-route-polyline-value'));

        $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $this->assertResponseIsSuccessful();
        $this->assertPrivate();
        $this->assertCount(1, $crawler->filter('#ride-route-form input[type="file"]'));
        $this->assertCount(0, $crawler->filter('#ride-route-form select'), 'Ohne ROLE_ACTIVITIES gibt es keine Auswahl privater Routen.');
        $this->assertCount(0, $crawler->filter('#ride-route-current'));

        $this->submitFile($ride, RouteTestFiles::track(61), 'runde.gpx');
        $this->assertResponseRedirects($this->path($ride));

        $routes = $this->routes($ride);
        $this->assertCount(1, $routes);
        $this->assertTrue($routes[0]->isEnabled());
        $this->assertSame($user->getId(), $routes[0]->getUser()?->getId(), 'Wer den Verlauf gesetzt hat, wird gespeichert.');
        $this->assertEqualsWithDelta(5.0, $routes[0]->getDistance(), 0.01);
        $this->assertSame(60.0, $routes[0]->getElevationGain());
        $this->assertCount(61, (array) $routes[0]->getElevations());

        // Auf der Tourseite, auch für Gäste: Linie, Länge und GPX-Knopf — aber nicht, wer es war.
        $this->logout();
        $crawler = $this->client->request('GET', $this->path($ride));
        $this->assertResponseIsSuccessful();
        $this->assertSame($routes[0]->getPolyline(), $crawler->filter('[data-controller="map--ride-map"]')->attr('data-map--ride-map-route-polyline-value'));
        $tile = $crawler->filter('#ride-route');
        $this->assertCount(1, $tile);
        $this->assertStringContainsString('5,0 km', str_replace("\u{a0}", ' ', $tile->text()));
        $this->assertCount(1, $tile->filter(sprintf('a[href="%s"]', $this->path($ride, 'caldera_criticalmass_ride_route_gpx'))));
        $this->assertStringNotContainsString('testuser', $tile->text());
    }

    public function testReplacingDisablesTheOldRowAndRecordsTheAccount(): void
    {
        $ride = $this->ride();
        $this->login(self::USER_EMAIL);

        $this->submitFile($ride, RouteTestFiles::track(61), 'erste.gpx');
        $this->assertResponseRedirects($this->path($ride));
        $first = $this->routes($ride)[0];

        // Ein anderes Konto ersetzt: Der Verlauf gehört der Tour, nicht dem, der ihn gesetzt hat.
        $other = $this->login(self::OTHER_EMAIL);
        $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $this->assertCount(1, $crawler->filter('#ride-route-current'));
        $this->assertSame($first->getPolyline(), $crawler->filter('#ride-route-current [data-controller="map--map"]')->attr('data-map--map-polyline-value'));
        $this->assertStringContainsString('5,0 km', str_replace("\u{a0}", ' ', $crawler->filter('#ride-route-numbers')->text()));

        $this->submitFile($ride, RouteTestFiles::track(31), 'zweite.gpx');
        $this->assertResponseRedirects($this->path($ride));

        $routes = $this->routes($ride);
        $this->assertCount(2, $routes, 'Ersetzen legt eine neue Zeile an und löscht keine.');
        $this->assertSame($first->getId(), $routes[0]->getId());
        $this->assertFalse($routes[0]->isEnabled());
        $this->assertSame($first->getPolyline(), $routes[0]->getPolyline());
        $this->assertEquals($first->getElevations(), $routes[0]->getElevations());
        $this->assertSame($first->getDistance(), $routes[0]->getDistance());
        $this->assertSame($first->getUser()?->getId(), $routes[0]->getUser()?->getId());
        $this->assertSame($other->getId(), $routes[0]->getDisabledBy()?->getId());
        $this->assertEqualsWithDelta(time(), $routes[0]->getDisabledAt()?->getTimestamp(), 120);
        $this->assertTrue($routes[1]->isEnabled());
        $this->assertNull($routes[1]->getDisabledAt());
        $this->assertSame($other->getId(), $routes[1]->getUser()?->getId());
        $this->assertEqualsWithDelta(2.5, $routes[1]->getDistance(), 0.01);

        $crawler = $this->client->request('GET', $this->path($ride));
        $this->assertSame($routes[1]->getPolyline(), $crawler->filter('[data-controller="map--ride-map"]')->attr('data-map--ride-map-route-polyline-value'));
        $this->assertStringContainsString('2,5 km', str_replace("\u{a0}", ' ', $crawler->filter('#ride-route')->text()));
    }

    public function testReplacingTheOwnRouteClearsItAtOnce(): void
    {
        $ride = $this->ride();
        $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(61), 'erste.gpx');
        $this->submitFile($ride, RouteTestFiles::track(31), 'zweite.gpx');

        $routes = $this->routes($ride);
        $this->assertCount(2, $routes);
        $this->assertFalse($routes[0]->isEnabled());
        $this->assertSame('', $routes[0]->getPolyline());
        $this->assertNull($routes[0]->getElevations());
        $this->assertNotSame('', $routes[1]->getPolyline());
    }

    #[DataProvider('removers')]
    public function testARemovedRouteIsNoLongerPublic(string $removerEmail, bool $admin, bool $cleared): void
    {
        $ride = $this->ride();
        $author = $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(61), 'runde.gpx');
        $before = $this->routes($ride)[0];
        $this->assertNotSame('', $before->getPolyline());

        $remover = $admin ? $this->grant($removerEmail, 'ROLE_ADMIN') : $this->login($removerEmail);
        $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $form = $crawler->filter('#ride-route-remove');
        $this->assertSame($this->path($ride, 'caldera_criticalmass_ride_route_remove'), $form->attr('action'));
        $this->assertSame('post', strtolower((string) $form->attr('method')));
        $this->assertCount(1, $form->filter('input[type="hidden"][name="_token"]'));

        $this->client->submit($form->form());
        $this->assertResponseRedirects($this->path($ride));

        $routes = $this->routes($ride);
        $this->assertCount(1, $routes, 'Die Zeile bleibt stehen.');
        $this->assertFalse($routes[0]->isEnabled());
        $this->assertSame($cleared ? '' : $before->getPolyline(), $routes[0]->getPolyline());
        $this->assertEquals($cleared ? null : $before->getElevations(), $routes[0]->getElevations());
        $this->assertSame($author->getId(), $routes[0]->getUser()?->getId());
        $this->assertSame($remover->getId(), $routes[0]->getDisabledBy()?->getId());
        $this->assertEqualsWithDelta(time(), $routes[0]->getDisabledAt()?->getTimestamp(), 120);

        $crawler = $this->client->request('GET', $this->path($ride));
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('#ride-route'));
        $this->assertNull($crawler->filter('[data-controller="map--ride-map"]')->attr('data-map--ride-map-route-polyline-value'));

        $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route_gpx'));
        $this->assertResponseStatusCodeSame(404);

        $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $this->assertCount(0, $crawler->filter('#ride-route-current'));
        $this->assertCount(0, $crawler->filter('#ride-route-remove'));

        // Der Verlauf steht je nach Konto noch in der Datenbank, aber in keiner Antwort.
        $polyline = $before->getPolyline();
        $date = $ride->getDateTime()->format('Y-m-d');
        $citySlug = $ride->getCity()->getMainSlugString();

        foreach ([
            $this->path($ride),
            $this->path($ride, 'caldera_criticalmass_ride_route'),
            sprintf('/map/rides/%s/%s', $date, $date),
            sprintf('/api/%s/%s', $citySlug, $date),
            sprintf('/api/%s/%s/listTracks', $citySlug, $date),
        ] as $path) {
            $this->client->request('GET', $path);
            $this->assertResponseIsSuccessful($path);
            $content = (string) $this->client->getResponse()->getContent();

            foreach ([$polyline, htmlspecialchars($polyline), trim((string) json_encode($polyline), '"')] as $needle) {
                $this->assertStringNotContainsString($needle, $content, $path);
            }
        }
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function removers(): iterable
    {
        yield 'das eigene Konto leert sofort' => [self::USER_EMAIL, false, true];
        yield 'ein anderes Konto leert nicht' => [self::OTHER_EMAIL, false, false];
        yield 'die Administration leert nicht' => [self::OTHER_EMAIL, true, false];
    }

    /**
     * Wer einen fremden Verlauf wegnimmt, der den eigenen verdrängt hatte, verliert den eigenen nicht.
     */
    public function testRemovingAForeignRouteKeepsTheOwnReplacedCourse(): void
    {
        $ride = $this->ride();
        $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(61), 'eigene.gpx');
        $this->login(self::OTHER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(21), 'fremd.gpx');
        $before = $this->routes($ride);

        $this->login(self::USER_EMAIL);
        $this->client->submit($this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'))->filter('#ride-route-remove')->form());
        $this->assertResponseRedirects($this->path($ride));

        $routes = $this->routes($ride);
        $this->assertCount(2, $routes);

        foreach ($routes as $i => $rideRoute) {
            $this->assertFalse($rideRoute->isEnabled());
            $this->assertNotSame('', $rideRoute->getPolyline());
            $this->assertSame($before[$i]->getPolyline(), $rideRoute->getPolyline());
        }
    }

    public function testRemovingAlsoClearsEarlierCoursesOfTheSameAccountOnThisRide(): void
    {
        $ride = $this->ride();
        $otherRide = $this->ride('Berlin');

        // Auf beiden Touren wird der erste eigene Verlauf von einem anderen Konto verdrängt.
        $this->login(self::USER_EMAIL);
        $this->submitFile($otherRide, RouteTestFiles::track(21), 'andere.gpx');
        $this->submitFile($ride, RouteTestFiles::track(61), 'erste.gpx');
        $this->login(self::OTHER_EMAIL);
        $this->submitFile($otherRide, RouteTestFiles::track(31), 'andere-neu.gpx');
        $this->submitFile($ride, RouteTestFiles::track(21), 'fremd.gpx');
        $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(31), 'zweite.gpx');

        $before = $this->routes($ride);
        $this->assertCount(3, $before);
        $this->assertNotSame('', $before[0]->getPolyline());

        $form = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'))->filter('#ride-route-remove')->form();
        $this->client->submit($form);
        $this->assertResponseRedirects($this->path($ride));

        $routes = $this->routes($ride);
        $this->assertCount(3, $routes);
        $this->assertSame('', $routes[0]->getPolyline());
        $this->assertNull($routes[0]->getElevations());
        $this->assertEquals($before[0]->getDisabledAt(), $routes[0]->getDisabledAt());
        $this->assertNotSame('', $routes[1]->getPolyline(), 'Der ersetzte Verlauf eines anderen Kontos bleibt vorerst stehen.');
        $this->assertSame($before[1]->getPolyline(), $routes[1]->getPolyline());
        $this->assertSame('', $routes[2]->getPolyline());

        foreach ($this->routes($otherRide) as $rideRoute) {
            $this->assertNotSame('', $rideRoute->getPolyline());
        }
    }

    public function testRemovingNeedsPostAndTheTokenOfThisRide(): void
    {
        $ride = $this->ride();
        $otherRide = $this->ride('Berlin');
        $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(61), 'runde.gpx');
        $this->submitFile($otherRide, RouteTestFiles::track(31), 'andere.gpx');

        $foreignToken = $this->client->request('GET', $this->path($otherRide, 'caldera_criticalmass_ride_route'))
            ->filter('#ride-route-remove input[name="_token"]')->attr('value');
        $path = $this->path($ride, 'caldera_criticalmass_ride_route_remove');

        foreach ([[], ['_token' => 'falsch'], ['_token' => $foreignToken]] as $parameters) {
            $this->client->request('POST', $path, $parameters);

            $this->assertResponseRedirects($this->path($ride, 'caldera_criticalmass_ride_route'));
            $this->assertTrue($this->routes($ride)[0]->isEnabled());
        }

        $this->client->request('GET', $path);
        $this->assertResponseStatusCodeSame(405);
        $this->assertTrue($this->routes($ride)[0]->isEnabled());
    }

    public function testFilesThatAreNoRouteAreRefused(): void
    {
        $ride = $this->ride();
        $this->login(self::USER_EMAIL);

        $files = [
            'kurs.fit' => [RouteTestFiles::track(), PlannedRouteImporter::MESSAGE_NOT_GPX],
            'kurs.tcx' => [RouteTestFiles::track(), PlannedRouteImporter::MESSAGE_NOT_GPX],
            'wegpunkte.gpx' => [RouteTestFiles::wrap('<wpt lat="53.25" lon="10.41"/>'), PlannedRouteImporter::MESSAGE_EMPTY],
            'dtd.gpx' => [str_replace('<gpx ', '<!DOCTYPE gpx [<!ENTITY a "b">]><gpx ', RouteTestFiles::track()), 'DTD'],
        ];

        foreach ($files as $name => [$content, $message]) {
            $crawler = $this->submitFile($ride, $content, $name);

            $this->assertResponseStatusCodeSame(422, $name);
            $this->assertStringContainsString($message, $crawler->filter('#ride-route-form')->text(), $name);
        }

        // Kodierungen, in denen die Prüfungen des Normalizers nichts sehen: abgelehnt, mit welcher Meldung auch immer.
        $crawler = $this->submitFile($ride, "\xFF\xFE" . mb_convert_encoding(RouteTestFiles::track(), 'UTF-16LE', 'UTF-8'), 'utf16.gpx');
        $this->assertResponseStatusCodeSame(422);

        // Ohne Datei.
        $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $crawler = $this->client->submit($crawler->selectButton('Speichern')->form());
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString(PlannedRouteImporter::MESSAGE_NOT_GPX, $crawler->filter('#ride-route-form')->text());

        $this->assertSame([], $this->routes($ride));
    }

    public function testWithoutTheRoleAPrivateRouteCannotBeSubmitted(): void
    {
        $ride = $this->ride();
        $user = $this->login(self::USER_EMAIL);
        $own = $this->plannedRoute($user, 'Heimweg Musterstraße');

        $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $this->assertStringNotContainsString('Musterstraße', (string) $this->client->getResponse()->getContent());
        $token = $crawler->filter('#ride-route-form input[name="ride_route[_token]"]')->attr('value');

        $this->client->request('POST', $this->path($ride, 'caldera_criticalmass_ride_route'), [
            'ride_route' => ['plannedRoute' => (string) $own->getId(), '_token' => $token],
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame([], $this->routes($ride));
    }

    public function testAnOwnPrivateRouteIsCopiedToTheRide(): void
    {
        $ride = $this->ride();
        $user = $this->grant(self::USER_EMAIL);
        $own = $this->plannedRoute($user, 'Heimweg Musterstraße');
        $foreign = $this->plannedRoute($this->getUser(self::OTHER_EMAIL), 'Fremde Runde');

        $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $this->assertResponseIsSuccessful();
        $this->assertPrivate();
        $this->assertStringNotContainsString('Musterstraße', $crawler->filter('head')->html(), 'Der Name einer privaten Route gehört nicht in den Seitentitel.');

        $options = $crawler->filter('#ride-route-form select[name="ride_route[plannedRoute]"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));
        $this->assertContains((string) $own->getId(), $options);
        $this->assertNotContains((string) $foreign->getId(), $options, 'Zur Auswahl stehen nur die eigenen Routen.');

        $form = $crawler->selectButton('Speichern')->form();
        $form['ride_route[plannedRoute]'] = (string) $own->getId();
        $this->client->submit($form);
        $this->assertResponseRedirects($this->path($ride));

        $routes = $this->routes($ride);
        $this->assertCount(1, $routes);
        $this->assertSame($own->getPolyline(), $routes[0]->getPolyline());
        $this->assertEquals($own->getElevations(), $routes[0]->getElevations());
        $this->assertEqualsWithDelta($own->getDistance(), $routes[0]->getDistance(), 0.001);
        $this->assertSame($user->getId(), $routes[0]->getUser()?->getId());

        // Eine Kopie, kein Verweis: Die private Route darf verschwinden, die Tour behält ihren Verlauf.
        $manager = $this->manager();
        $manager->remove($manager->find(PlannedRoute::class, $own->getId()));
        $manager->flush();

        $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route_gpx'));
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('Musterstraße', (string) $this->client->getResponse()->getContent(), 'Der Name der privaten Route wandert nicht mit an die Tour.');
    }

    public function testAForeignPrivateRouteInAManipulatedFormIsRefused(): void
    {
        $ride = $this->ride();
        $user = $this->grant(self::USER_EMAIL);
        $this->plannedRoute($user, 'Eigene Runde');
        $foreign = $this->plannedRoute($this->getUser(self::OTHER_EMAIL), 'Fremde Runde');

        $form = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'))->selectButton('Speichern')->form();
        $field = $form->get('ride_route[plannedRoute]');
        $this->assertInstanceOf(ChoiceFormField::class, $field);
        $field->disableValidation()->setValue((string) $foreign->getId());
        $crawler = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringNotContainsString('Fremde Runde', (string) $this->client->getResponse()->getContent());
        $this->assertGreaterThan(0, $crawler->filter('#ride-route-form .invalid-feedback, #ride-route-form .form-error-message, #ride-route-form .is-invalid')->count());
        $this->assertSame([], $this->routes($ride));

        // Dieselbe Sperre noch einmal im Dienst, falls je ein anderer Weg dorthin führt.
        $manager = static::getContainer()->get(RideRouteManager::class);

        try {
            $manager->setFromPlannedRoute($this->reloadRide($ride), $this->getUser(self::USER_EMAIL), $this->manager()->find(PlannedRoute::class, $foreign->getId()));
            $this->fail('Eine fremde private Route darf nicht an die Tour.');
        } catch (RideRouteException $exception) {
            $this->assertSame(RideRouteManager::MESSAGE_FOREIGN, $exception->getMessage());
        }

        $this->assertSame([], $this->routes($ride));
    }

    public function testExactlyOneSourceIsNeeded(): void
    {
        $ride = $this->ride();
        $user = $this->grant(self::USER_EMAIL);
        $own = $this->plannedRoute($user, 'Eigene Runde');

        // Beides.
        $form = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'))->selectButton('Speichern')->form();
        $this->upload($form->get('ride_route[file]'), RouteTestFiles::track(31), 'runde.gpx');
        $form['ride_route[plannedRoute]'] = (string) $own->getId();
        $crawler = $this->client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString(RideRouteType::MESSAGE_ONE_SOURCE, $crawler->filter('#ride-route-form')->text());

        // Keins.
        $form = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'))->selectButton('Speichern')->form();
        $crawler = $this->client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString(RideRouteType::MESSAGE_ONE_SOURCE, $crawler->filter('#ride-route-form')->text());

        $this->assertSame([], $this->routes($ride));

        // Mit der Rolle geht auch die Datei allein.
        $this->submitFile($ride, RouteTestFiles::track(31), 'runde.gpx');
        $this->assertResponseRedirects($this->path($ride));
        $this->assertCount(1, $this->routes($ride));
    }

    public function testTheGpxIsPublicAndNamedForADevice(): void
    {
        $ride = $this->ride();
        $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(61, name: 'Privater Name der Datei'), 'runde.gpx');
        $this->logout();

        $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route_gpx'));

        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertSame('application/gpx+xml', $response->headers->get('Content-Type'));
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringContainsString(RideRouteGpx::filename($this->reloadRide($ride)), $disposition);
        $this->assertStringContainsString('hamburg-', $disposition);

        $gpx = (string) $response->getContent();
        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($gpx));
        $this->assertSame('criticalmass.in', $document->documentElement->getAttribute('creator'));
        $this->assertCount(1, $document->getElementsByTagName('trk'));
        $this->assertCount(61, $document->getElementsByTagName('trkpt'));
        $this->assertCount(61, $document->getElementsByTagName('ele'));
        $this->assertCount(0, $document->getElementsByTagName('time'));

        $parsed = (new RoutePointReader())->read((new GpxPointReader())->parse($gpx));
        $name = (string) $parsed->name;
        $this->assertLessThanOrEqual(15, mb_strlen($name));
        $this->assertMatchesRegularExpression('/^\d{2}\.\d{2}\.? Hamburg$/', $name, 'Datum zuerst, dann die Stadt.');
        $this->assertStringNotContainsString('Privater Name', $gpx, 'Der Name aus der hochgeladenen Datei wird nicht übernommen.');
        $this->assertStringNotContainsString('testuser', $gpx);

        $this->client->request('POST', $this->path($ride, 'caldera_criticalmass_ride_route_gpx'));
        $this->assertResponseStatusCodeSame(405);
    }

    public function testARideWithoutRouteHasNoGpx(): void
    {
        $this->client->request('GET', $this->path($this->ride(), 'caldera_criticalmass_ride_route_gpx'));

        $this->assertResponseStatusCodeSame(404);
    }

    public function testACancelledRideShowsNoRouteAndHasNoGpx(): void
    {
        $ride = $this->ride();
        $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(61), 'runde.gpx');
        $polyline = $this->routes($ride)[0]->getPolyline();
        $this->logout();

        try {
            $this->setRideEnabled($ride, false);

            $crawler = $this->client->request('GET', $this->path($ride));
            $this->assertResponseIsSuccessful();
            $this->assertCount(0, $crawler->filter('#ride-route'));
            $this->assertNull($crawler->filter('[data-controller="map--ride-map"]')->attr('data-map--ride-map-route-polyline-value'));
            $this->assertStringNotContainsString('routenverlauf/gpx', (string) $this->client->getResponse()->getContent());

            $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route_gpx'));
            $this->assertResponseStatusCodeSame(404);

            // Das Formular bleibt erreichbar, damit sich ein Verlauf auch dann entfernen lässt —
            // zeigt ihn aber so wenig wie die Tourseite, auch keinem anderen angemeldeten Konto.
            $this->login(self::OTHER_EMAIL);
            $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
            $this->assertResponseIsSuccessful();
            $this->assertCount(1, $crawler->filter('#ride-route-remove'));
            $this->assertCount(0, $crawler->filter('#ride-route-current a[href$="/routenverlauf/gpx"]'));
            $this->assertCount(0, $crawler->filter('[data-controller="map--map"]'));
            $this->assertCount(0, $crawler->filter('#ride-route-numbers'));
            $content = (string) $this->client->getResponse()->getContent();
            $this->assertStringNotContainsString('polyline-value', $content);
            $this->assertStringNotContainsString(htmlspecialchars($polyline), $content);
            $this->logout();
        } finally {
            $this->setRideEnabled($ride, true);
        }

        // Die Zeile hat die Absage unverändert überstanden.
        $this->assertTrue($this->routes($ride)[0]->isEnabled());
        $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route_gpx'));
        $this->assertResponseIsSuccessful();
    }

    public function testABlockedCityHasNeitherFormNorGpx(): void
    {
        $ride = $this->ride('Kiel');
        $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(61), 'runde.gpx');
        $this->assertCount(1, $this->routes($ride));

        $manager = $this->manager();
        $manager->persist((new BlockedCity())->setCity($manager->find(City::class, $ride->getCity()?->getId()))->setDescription(self::RIDE_SLUG_PREFIX));
        $manager->flush();

        $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route_gpx'));
        $this->assertResponseStatusCodeSame(404);

        $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $this->assertResponseStatusCodeSame(404);

        $this->client->request('POST', $this->path($ride, 'caldera_criticalmass_ride_route_remove'), ['_token' => 'egal']);
        $this->assertResponseStatusCodeSame(404);
        $this->assertTrue($this->routes($ride)[0]->isEnabled());

        $this->client->request('GET', $this->path($ride));
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('route-polyline-value', (string) $this->client->getResponse()->getContent());
    }

    public function testSavingAndRemovingAreThrottled(): void
    {
        $ride = $this->ride();
        $user = $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(61), 'runde.gpx');

        $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $removeForm = $crawler->filter('#ride-route-remove')->form();

        $limiter = static::getContainer()->get('limiter.track_edit')->create('user-' . $user->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        $this->submitFile($ride, RouteTestFiles::track(31), 'zweite.gpx', 'Ersetzen');
        $this->assertResponseStatusCodeSame(429);

        $this->client->submit($removeForm);
        $this->assertResponseStatusCodeSame(429);

        $routes = $this->routes($ride);
        $this->assertCount(1, $routes);
        $this->assertTrue($routes[0]->isEnabled());

        // Ansehen kostet nichts.
        $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $this->assertResponseIsSuccessful();
    }

    public function testTheDailyLimitHoldsForAccountsButNotForAdmins(): void
    {
        $ride = $this->ride();
        $user = $this->login(self::USER_EMAIL);
        $this->submitFile($ride, RouteTestFiles::track(61), 'runde.gpx');

        $removeForm = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'))->filter('#ride-route-remove')->form();
        $limiter = static::getContainer()->get('limiter.ride_route_change')->create('user-' . $user->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        $this->submitFile($ride, RouteTestFiles::track(31), 'zweite.gpx');
        $this->assertResponseStatusCodeSame(429);
        $this->client->submit($removeForm);
        $this->assertResponseStatusCodeSame(429);
        $this->assertCount(1, $this->routes($ride));
        $this->assertTrue($this->routes($ride)[0]->isEnabled());

        $this->grant(self::USER_EMAIL, 'ROLE_ADMIN');
        $this->submitFile($ride, RouteTestFiles::track(31), 'zweite.gpx');
        $this->assertResponseRedirects($this->path($ride));
        $this->assertCount(2, $this->routes($ride));
    }

    public function testCoursesDisabledLongAgoAreClearedButTheRowsStay(): void
    {
        $ride = $this->ride();

        // Abwechselnd, denn den eigenen Verlauf leert schon das Ersetzen.
        foreach (['alt.gpx', 'frueher.gpx', 'neulich.gpx', 'aktiv.gpx'] as $i => $name) {
            $this->login(0 === $i % 2 ? self::USER_EMAIL : self::OTHER_EMAIL);
            $this->submitFile($ride, RouteTestFiles::track(31), $name);
            $this->assertResponseRedirects($this->path($ride));
        }

        [$old, $legacy, $recent, $active] = $this->routes($ride);
        $update = fn (string $field, RideRoute $rideRoute, ?\DateTime $value): mixed => $this->manager()
            ->createQuery('UPDATE ' . RideRoute::class . " rr SET rr.$field = :value WHERE rr.id = :id")
            ->setParameter('value', $value, Types::DATETIME_MUTABLE)
            ->setParameter('id', $rideRoute->getId())
            ->execute();

        $update('disabledAt', $old, new \DateTime('-31 days'));
        // Wie eine Zeile von vor der Spalte: Dann zählt, wann sie angelegt wurde.
        $update('disabledAt', $legacy, null);
        $update('createdAt', $legacy, new \DateTime('-31 days'));
        $update('disabledAt', $recent, new \DateTime('-29 days'));
        $update('createdAt', $recent, new \DateTime('-90 days'));
        $update('createdAt', $active, new \DateTime('-90 days'));

        $repository = $this->manager()->getRepository(RideRoute::class);
        $this->assertInstanceOf(RideRouteRepository::class, $repository);
        $before = new \DateTime('-30 days');

        $this->assertSame(2, $repository->countCoursesDisabledBefore($before));
        $this->assertSame(2, $repository->clearCoursesDisabledBefore($before));
        $this->assertSame(0, $repository->countCoursesDisabledBefore($before));

        $routes = $this->routes($ride);
        $this->assertSame([true, true, false, false], array_map(static fn (RideRoute $rideRoute): bool => '' === $rideRoute->getPolyline(), $routes));
        $this->assertSame([true, true, false, false], array_map(static fn (RideRoute $rideRoute): bool => null === $rideRoute->getElevations(), $routes));
        $this->assertNotNull($routes[0]->getUser());
    }

    public function testOnlyAFileUploadCountsAgainstTheUploadLimit(): void
    {
        $ride = $this->ride();
        $user = $this->grant(self::USER_EMAIL);
        $own = $this->plannedRoute($user, 'Eigene Runde');

        // track_edit ist voll, upload leer.
        $limiter = static::getContainer()->get('limiter.upload')->create('user-' . $user->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        $this->submitFile($ride, RouteTestFiles::track(31), 'runde.gpx');
        $this->assertResponseStatusCodeSame(429);
        $this->assertSame([], $this->routes($ride));

        // Eine eigene Route zu übernehmen lädt nichts hoch und geht deshalb weiter.
        $form = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'))->selectButton('Speichern')->form();
        $form['ride_route[plannedRoute]'] = (string) $own->getId();
        $this->client->submit($form);
        $this->assertResponseRedirects($this->path($ride));
        $this->assertCount(1, $this->routes($ride));
    }

    public function testAnInvalidFormTokenIsReportedOnTheForm(): void
    {
        $ride = $this->ride();
        $this->login(self::USER_EMAIL);

        $form = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'))->selectButton('Speichern')->form();
        $this->upload($form->get('ride_route[file]'), RouteTestFiles::track(31), 'runde.gpx');
        $form['ride_route[_token]'] = 'falsch';
        $crawler = $this->client->submit($form);

        // Der Fehler hängt am Formular selbst, nicht an einem Feld.
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('CSRF', $crawler->filter('#ride-route-form > .alert-danger')->text());
        $this->assertCount(0, $crawler->filter('#ride-route-form .invalid-feedback'));
        $this->assertSame([], $this->routes($ride));
    }

    public function testMergingDuplicateRidesMovesTheRouteSoTheSourceCanBeDeleted(): void
    {
        $manager = $this->manager();
        $city = $manager->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        $user = $this->getUser(self::USER_EMAIL);

        $rides = [];

        foreach (['ziel', 'quelle'] as $name) {
            $ride = (new Ride())
                ->setCity($city)
                ->setTitle('Doppelte Tour')
                ->setSlug(self::RIDE_SLUG_PREFIX . $name)
                ->setDateTime(new \DateTime('+400 days 19:00'));
            $ride->setLatitude(53.5611);
            $ride->setLongitude(9.9895);
            $manager->persist($ride);
            $rides[$name] = $ride;
        }

        $manager->flush();

        $plannedRoute = $this->plannedRoute($user, 'Runde');
        $moved = static::getContainer()->get(RideRouteManager::class)->setFromPlannedRoute($rides['quelle'], $user, $plannedRoute);
        $sourceId = $rides['quelle']->getId();
        $targetId = $rides['ziel']->getId();

        // Wie criticalmass:ride-duplicates:merge: zusammenführen, Quelle löschen, speichern.
        $manager->clear();
        $target = $manager->find(Ride::class, $targetId);
        $source = $manager->find(Ride::class, $sourceId);
        (new RideMerger())->setTargetRide($target)->addSourceRide($source)->merge();
        $manager->remove($source);
        $manager->flush();

        $manager->clear();
        $this->assertNull($manager->find(Ride::class, $sourceId));
        $routes = $this->routes($manager->find(Ride::class, $targetId));
        $this->assertCount(1, $routes);
        $this->assertSame($moved->getId(), $routes[0]->getId());
        $this->assertTrue($routes[0]->isEnabled());
    }

    private function assertPrivate(): void
    {
        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    /**
     * Die nächste kommende Tour der Stadt.
     */
    private function ride(string $cityName = 'Hamburg'): Ride
    {
        $manager = $this->manager();
        $city = $manager->getRepository(City::class)->findOneBy(['city' => $cityName]);
        $now = new \DateTime();

        foreach ($manager->getRepository(Ride::class)->findBy(['city' => $city, 'enabled' => true, 'slug' => null], ['dateTime' => 'ASC']) as $ride) {
            if ($ride->getDateTime() > $now) {
                return $ride;
            }
        }

        self::fail(sprintf('Die Fixtures brauchen eine kommende Tour in %s.', $cityName));
    }

    private function reloadRide(Ride $ride): Ride
    {
        $reloaded = $this->manager()->find(Ride::class, $ride->getId());
        $this->assertInstanceOf(Ride::class, $reloaded);

        return $reloaded;
    }

    private function setRideEnabled(Ride $ride, bool $enabled): void
    {
        $manager = $this->manager();
        $manager->clear();
        $this->reloadRide($ride)->setEnabled($enabled);
        $manager->flush();
    }

    private function path(Ride $ride, ?string $route = null): string
    {
        return static::getContainer()->get(ObjectRouterInterface::class)->generate($this->reloadRide($ride), $route);
    }

    /**
     * Alle Zeilen der Tour, die älteste zuerst.
     *
     * @return list<RideRoute>
     */
    private function routes(Ride $ride): array
    {
        $manager = $this->manager();
        $manager->clear();

        return $manager->getRepository(RideRoute::class)->findBy(['ride' => $ride->getId()], ['id' => 'ASC']);
    }

    private function submitFile(Ride $ride, string $content, string $filename, string $button = 'Speichern'): Crawler
    {
        $crawler = $this->client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_route'));
        $this->assertResponseIsSuccessful();

        $submit = $crawler->selectButton($button);

        if (0 === $submit->count()) {
            $submit = $crawler->selectButton('Speichern' === $button ? 'Ersetzen' : 'Speichern');
        }

        $form = $submit->form();
        $this->upload($form->get('ride_route[file]'), $content, $filename);

        return $this->client->submit($form);
    }

    private function upload(mixed $field, string $content, string $filename): void
    {
        $directory = sys_get_temp_dir() . '/ride-route-test-' . uniqid('', true);
        mkdir($directory);
        $this->directories[] = $directory;
        file_put_contents($directory . '/' . $filename, $content);

        $this->assertInstanceOf(FileFormField::class, $field);
        $field->upload($directory . '/' . $filename);
    }

    /**
     * Eine private Route, rund 5 km geradeaus mit 60 m Anstieg.
     */
    private function plannedRoute(User $user, string $title): PlannedRoute
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'route_');
        file_put_contents($file, RouteTestFiles::track(61));

        $manager = $this->manager();
        $owner = $manager->find(User::class, $user->getId());
        $this->assertInstanceOf(User::class, $owner);

        $route = static::getContainer()->get(PlannedRouteImporter::class)->import($owner, $file, 'runde.gpx', $title);
        unlink($file);
        $route->setSource(self::PLANNED_SOURCE);

        $manager->persist($route);
        $manager->flush();

        return $route;
    }

    private function login(string $email): User
    {
        $user = $this->getUser($email);
        $this->client->loginUser($user, 'user');

        return $user;
    }

    /**
     * Ohne Sitzungs-Cookie ist der nächste Aufruf der eines Gastes.
     */
    private function logout(): void
    {
        $this->client->getCookieJar()->clear();
    }

    private function grant(string $email, string $role = 'ROLE_ACTIVITIES'): User
    {
        $user = $this->getUser($email);
        $this->originalRoles[(int) $user->getId()] ??= array_values(array_diff($user->getRoles(), [$role]));
        $user->setRoles(array_values(array_unique([...$user->getRoles(), $role])));
        $this->manager()->flush();

        $this->client->loginUser($user, 'user');

        return $user;
    }

    /**
     * Die Begrenzer zählen je Konto und überdauern den Testlauf (var/cache/test).
     */
    private function resetLimiters(User $user): void
    {
        foreach (['upload', 'track_edit', 'ride_route_change'] as $limiter) {
            static::getContainer()->get('limiter.' . $limiter)->create('user-' . $user->getId())->reset();
        }
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
