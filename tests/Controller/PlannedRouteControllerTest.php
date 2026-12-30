<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Activity\GpxPointReader;
use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Criticalmass\PlannedRoute\RoutePointReader;
use App\Entity\PlannedRoute;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Tests\Criticalmass\PlannedRoute\RouteTestFiles;

/**
 * Geplante Routen sind privat wie Aktivitäten und vorerst nur für Konten mit ROLE_ACTIVITIES da.
 */
class PlannedRouteControllerTest extends AbstractControllerTestCase
{
    private const string OWNER_EMAIL = 'testuser@criticalmass.in';
    private const string SOURCE = 'test';

    /** @var array<int, array<string>|null> Rollen vor dem Test, je Konto */
    private array $originalRoles = [];

    /** @var list<int> Routen, die über das Formular entstanden sind */
    private array $importedIds = [];

    /** @var list<string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        $manager = $this->manager();
        $manager->clear();
        $repository = $manager->getRepository(PlannedRoute::class);

        foreach ($repository->findBy(['source' => self::SOURCE]) as $route) {
            $manager->remove($route);
        }

        foreach ($this->importedIds as $id) {
            $route = $repository->find($id);

            if ($route instanceof PlannedRoute) {
                $manager->remove($route);
            }
        }

        foreach ($this->originalRoles as $id => $roles) {
            $manager->find(User::class, $id)?->setRoles($roles);
        }

        $manager->flush();

        foreach ($this->directories as $directory) {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            @rmdir($directory);
        }

        parent::tearDown();
    }

    public function testGuestsAreSentToTheLogin(): void
    {
        $client = static::createClient();

        foreach (['/aktivitaeten/routen', '/aktivitaeten/routen/import', '/aktivitaeten/routen/1', '/aktivitaeten/routen/1/gpx'] as $path) {
            $client->request('GET', $path);
            $this->assertResponseRedirects(null, null, $path);
        }

        foreach (['/aktivitaeten/routen/1/loeschen', '/aktivitaeten/routen/1/umbenennen', '/aktivitaeten/routen/import'] as $path) {
            $client->request('POST', $path);
            $this->assertResponseRedirects(null, null, $path);
        }
    }

    public function testAccountsWithoutTheRoleAreRefused(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $this->revoke($client, $owner);
        $id = $route->getId();

        // Vergebene und freie Nummern antworten gleich: Ohne Rolle verrät nichts, welche es gibt.
        foreach ([$id, 999999999] as $number) {
            foreach (['/aktivitaeten/routen', '/aktivitaeten/routen/import', '/aktivitaeten/routen/' . $number, '/aktivitaeten/routen/' . $number . '/gpx'] as $path) {
                $client->request('GET', $path);
                $this->assertResponseStatusCodeSame(403, $path);
            }

            foreach (['/aktivitaeten/routen/' . $number . '/loeschen', '/aktivitaeten/routen/' . $number . '/umbenennen'] as $path) {
                $client->request('POST', $path);
                $this->assertResponseStatusCodeSame(403, $path);
            }
        }

        $this->assertNotNull($this->reload($route));
    }

    public function testTheActivityListLinksTheRoutes(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);

        $crawler = $client->request('GET', '/aktivitaeten');

        $this->assertResponseIsSuccessful();
        $link = $crawler->filter('#activity-list a[href="/aktivitaeten/routen"]');
        $this->assertCount(1, $link);
        $this->assertSame('Routen', trim($link->text()));
    }

    public function testTheListShowsOwnRoutesOnly(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $this->route($owner, 'Feierabendrunde');
        $this->route($owner, 'Sonntagsrunde');
        $this->route($this->otherUser(), 'Fremde Runde');

        $crawler = $client->request('GET', '/aktivitaeten/routen');

        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $text = str_replace("\u{a0}", ' ', $crawler->filter('#planned-route-list tbody')->text());
        $this->assertStringContainsString('Feierabendrunde', $text);
        $this->assertStringContainsString('Sonntagsrunde', $text);
        $this->assertStringNotContainsString('Fremde Runde', $text);
        $this->assertStringContainsString('5,0 km', $text);
        $this->assertStringContainsString('60 m', $text);
        $this->assertCount(1, $crawler->filter('a[href="/aktivitaeten/routen/import"]'));
    }

    public function testATrackWithTimeIsImported(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);

        $route = $this->importViaForm($client, RouteTestFiles::track(61, time: true), 'aufzeichnung.gpx', 'Feierabendrunde');

        $this->assertSame((int) $owner->getId(), $route->getUser()->getId());
        $this->assertSame('Feierabendrunde', $route->getTitle());
        $this->assertSame(PlannedRoute::SOURCE_IMPORT, $route->getSource());
        $this->assertEqualsWithDelta(5.0, $route->getDistance(), 0.01);
        $this->assertSame(60.0, $route->getElevationGain());
        $this->assertCount(61, (array) $route->getElevations());
        $this->assertNull($route->getWaypoints());
    }

    public function testATrackWithoutTimeIsImportedWithTheNameFromTheFile(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);

        $route = $this->importViaForm($client, RouteTestFiles::track(61, time: false, name: 'Vom Planer'), 'planer.gpx');

        $this->assertSame('Vom Planer', $route->getTitle());
        $this->assertEqualsWithDelta(5.0, $route->getDistance(), 0.01);
    }

    public function testARouteWithoutTrackIsImportedWithTheFilenameAsTitle(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);

        $route = $this->importViaForm($client, RouteTestFiles::route(61), 'navi-kurs.gpx');

        $this->assertSame('navi-kurs', $route->getTitle());
        $this->assertEqualsWithDelta(5.0, $route->getDistance(), 0.01);
        $this->assertSame(60.0, $route->getElevationGain());
    }

    public function testAPackedGpxIsImported(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);

        $route = $this->importViaForm($client, (string) gzencode(RouteTestFiles::track(61)), 'gepackt.gpx.gz');

        $this->assertSame('Aus der Datei', $route->getTitle());
        $this->assertEqualsWithDelta(5.0, $route->getDistance(), 0.01);
    }

    public function testOtherFormatsAndEmptyFilesAreRefused(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);

        $files = [
            'kurs.fit' => [RouteTestFiles::track(), PlannedRouteImporter::MESSAGE_NOT_GPX],
            'kurs.tcx' => [RouteTestFiles::track(), PlannedRouteImporter::MESSAGE_NOT_GPX],
            'wegpunkte.gpx' => [RouteTestFiles::wrap('<wpt lat="53.25" lon="10.41"/>'), PlannedRouteImporter::MESSAGE_EMPTY],
            'dtd.gpx' => [str_replace('<gpx ', '<!DOCTYPE gpx [<!ENTITY a "b">]><gpx ', RouteTestFiles::track()), 'DTD'],
        ];

        foreach ($files as $name => [$content, $message]) {
            $crawler = $this->submitImport($client, $content, $name);

            $this->assertResponseStatusCodeSame(422, $name);
            $this->assertPrivate($client);
            $this->assertStringContainsString($message, $crawler->filter('#planned-route-import form')->text(), $name);
        }

        $crawler = $client->request('GET', '/aktivitaeten/routen/import');
        // Gegen den Doppelklick: Der Knopf sperrt sich beim Absenden.
        $this->assertCount(1, $crawler->filter('#planned-route-import button[type="submit"][data-controller="submit-disabler"]'));

        $crawler = $client->submit($crawler->selectButton('Importieren')->form());
        $this->assertResponseStatusCodeSame(422, 'ohne Datei');
        $this->assertStringContainsString(PlannedRouteImporter::MESSAGE_NOT_GPX, $crawler->filter('#planned-route-import form')->text());

        $this->assertSame(0, $this->manager()->getRepository(PlannedRoute::class)->count(['user' => $owner]));
    }

    public function testTheViewTellsTheMapWhichSectionsAreNotComputed(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Runde');

        // Importiert: keine Stützpunkte, der Verlauf ist ein Stück.
        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $route->getId());
        $this->assertSame('[]', $crawler->filter('[data-controller="map--planned-route-map"]')->attr('data-map--planned-route-map-waypoints-value'));

        $route->setWaypoints([
            ['lat' => 53.25, 'lon' => 10.41, 'i' => 0, 'mode' => 'routed'],
            ['lat' => 53.26, 'lon' => 10.42, 'i' => 30, 'mode' => 'routed', 'pending' => true],
            ['lat' => 53.27, 'lon' => 10.43, 'i' => 60, 'mode' => 'straight'],
        ]);
        $this->manager()->flush();

        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $route->getId());
        $value = (string) $crawler->filter('[data-controller="map--planned-route-map"]')->attr('data-map--planned-route-map-waypoints-value');

        // Nur, was die Karte zum Zeichnen braucht; die Orte stehen schon im Verlauf.
        $this->assertSame([
            ['i' => 0, 'mode' => 'routed', 'pending' => false],
            ['i' => 30, 'mode' => 'routed', 'pending' => true],
            ['i' => 60, 'mode' => 'straight', 'pending' => false],
        ], json_decode($value, true));
    }

    public function testTheViewShowsMapAndNumbersButNoTitleInTheHead(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Heimweg Musterstraße');

        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $route->getId());

        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $this->assertSame('Heimweg Musterstraße', $crawler->filter('h1')->text());
        $this->assertStringContainsString('Route', $crawler->filter('title')->text());
        $this->assertStringNotContainsString('Musterstraße', $crawler->filter('head')->html(), 'Der Name einer privaten Route gehört nicht in den Seitentitel.');
        $this->assertStringNotContainsString('Musterstraße', $crawler->filter('.breadcrumb, .cm-crumb')->text());

        $map = $crawler->filter('[data-controller="map--planned-route-map"]');
        $this->assertCount(1, $map);
        $this->assertSame($route->getPolyline(), $map->attr('data-map--planned-route-map-polyline-value'));

        $numbers = str_replace("\u{a0}", ' ', $crawler->filter('#planned-route-numbers')->text());
        $this->assertStringContainsString('5,0 km', $numbers);
        $this->assertStringContainsString('60 m', $numbers);
        $this->assertCount(1, $crawler->filter(sprintf('a[href="/aktivitaeten/routen/%d/gpx"]', $route->getId())));
    }

    public function testForeignAndUnknownRoutesAreNotFoundEvenForAdmins(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);
        $foreign = $this->route($this->otherUser(), 'Fremde Runde');
        $id = (int) $foreign->getId();

        $this->assertForeign($client, $id);

        $client->request('GET', '/aktivitaeten/routen/999999999');
        $this->assertResponseStatusCodeSame(404);
        $client->request('POST', '/aktivitaeten/routen/999999999/loeschen');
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
            $this->assertForeign($client, $id);
        }

        $unchanged = $this->reload($foreign);
        $this->assertNotNull($unchanged);
        $this->assertSame('Fremde Runde', $unchanged->getTitle());
    }

    public function testAnOverlongNumberIsNoServerError(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);

        // Zehn bis neunzehn Ziffern passen in den PHP-Integer, aber nicht in die Integer-Spalte —
        // und beim Löschen und Umbenennen fängt das kein IdOutOfRangeSubscriber ab. Die Route
        // nimmt solche Nummern gar nicht erst an. Zwanzig Ziffern scheitern schon am Typ.
        foreach (['2147483648', '9999999999', '12345678901234567890'] as $number) {
            foreach (['' => 'GET', '/gpx' => 'GET', '/loeschen' => 'POST', '/umbenennen' => 'POST'] as $suffix => $method) {
                $client->request($method, '/aktivitaeten/routen/' . $number . $suffix);
                $this->assertLessThan(500, $client->getResponse()->getStatusCode(), $method . ' ' . $number . $suffix);
                $this->assertNotSame(200, $client->getResponse()->getStatusCode(), $method . ' ' . $number . $suffix);
            }
        }
    }

    public function testTheListIgnoresSortingAndFiltering(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $this->route($owner, 'Feierabendrunde');
        $this->route($owner, 'Sonntagsrunde');

        foreach (['sort=x', 'sort=r.nichts', 'sort=r.polyline&direction=asc', 'sort[]=r.title', 'filterValue=Feier*', 'filterField=r.title&filterValue=Feier*', 'filterField=r.polyline&filterValue=x', 'filterField=x&filterValue=1'] as $query) {
            $crawler = $client->request('GET', '/aktivitaeten/routen?' . $query);

            $this->assertResponseIsSuccessful($query);
            $this->assertPrivate($client);
            $text = $crawler->filter('#planned-route-list tbody')->text();
            $this->assertStringContainsString('Feierabendrunde', $text, $query);
            $this->assertStringContainsString('Sonntagsrunde', $text, $query);
        }
    }

    public function testTheExportIsAGpxTrackThatCanBeImportedAgain(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Hin & zurück');

        $client->request('GET', '/aktivitaeten/routen/' . $route->getId() . '/gpx');

        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $response = $client->getResponse();
        $this->assertSame('application/gpx+xml', $response->headers->get('Content-Type'));
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringContainsString('.gpx', $disposition);

        $gpx = (string) $response->getContent();
        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($gpx));
        $this->assertSame('1.1', $document->documentElement->getAttribute('version'));
        $this->assertSame('criticalmass.in', $document->documentElement->getAttribute('creator'));
        $this->assertCount(1, $document->getElementsByTagName('trk'));
        $this->assertCount(1, $document->getElementsByTagName('trkseg'));
        $this->assertCount(61, $document->getElementsByTagName('trkpt'));
        $this->assertCount(0, $document->getElementsByTagName('time'));

        $parsed = (new RoutePointReader())->read((new GpxPointReader())->parse($gpx));
        $this->assertSame('Hin & zurück', $parsed->name);
        $this->assertCount(61, $parsed->points);

        $again = $this->importViaForm($client, $gpx, 'export.gpx');
        $this->assertSame('Hin & zurück', $again->getTitle());
        $this->assertEqualsWithDelta($route->getDistance(), $again->getDistance(), 0.001);
        $this->assertSame($route->getElevationGain(), $again->getElevationGain());
        $this->assertSame($route->getPolyline(), $again->getPolyline());
    }

    public function testDeletingRemovesTheRouteForGood(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $id = (int) $route->getId();

        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $id);
        $form = $crawler->filter('#planned-route-delete');
        $this->assertSame('/aktivitaeten/routen/' . $id . '/loeschen', $form->attr('action'));
        $this->assertSame('post', strtolower((string) $form->attr('method')));
        $this->assertCount(1, $form->filter('input[type="hidden"][name="_token"]'));

        $client->submit($form->form());

        $this->assertResponseRedirects('/aktivitaeten/routen');
        $this->assertPrivate($client);
        $this->assertNull($this->reload($route), 'Die Zeile ist weg, nicht nur ausgeblendet.');

        $crawler = $client->followRedirect();
        $this->assertStringNotContainsString('Feierabendrunde', $crawler->filter('#planned-route-list')->text());

        $client->request('GET', '/aktivitaeten/routen/' . $id);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testDeletingNeedsTheTokenOfThisRoute(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $other = $this->route($owner, 'Sonntagsrunde');
        $path = '/aktivitaeten/routen/' . $route->getId() . '/loeschen';

        $foreignToken = $client->request('GET', '/aktivitaeten/routen/' . $other->getId())
            ->filter('#planned-route-delete input[name="_token"]')->attr('value');

        foreach ([[], ['_token' => 'falsch'], ['_token' => $foreignToken]] as $parameters) {
            $client->request('POST', $path, $parameters);

            $this->assertResponseRedirects('/aktivitaeten/routen/' . $route->getId());
            $this->assertNotNull($this->reload($route));
        }

        $client->request('GET', $path);
        $this->assertNotSame(200, $client->getResponse()->getStatusCode(), 'Löschen geht nur per POST.');
        $this->assertNotNull($this->reload($route));
    }

    public function testRenamingChangesTheTitle(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $id = (int) $route->getId();

        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $id);
        $form = $crawler->filter('#planned-route-title')->form();
        $this->assertSame('Feierabendrunde', $form['planned_route_title[title]']->getValue());
        $form['planned_route_title[title]'] = '  Abendrunde über den Deich  ';
        $client->submit($form);

        $this->assertResponseRedirects('/aktivitaeten/routen/' . $id);
        $this->assertPrivate($client);
        $this->assertSame('Abendrunde über den Deich', $this->reload($route)?->getTitle());
        $this->assertSame('Abendrunde über den Deich', $client->followRedirect()->filter('h1')->text());
    }

    public function testRenamingNeedsATitleAndTheToken(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $id = (int) $route->getId();

        $form = $client->request('GET', '/aktivitaeten/routen/' . $id)->filter('#planned-route-title')->form();
        $form['planned_route_title[title]'] = '   ';
        $crawler = $client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertPrivate($client);
        $this->assertSame('Feierabendrunde', $crawler->filter('h1')->text(), 'Die Überschrift zeigt weiter den gespeicherten Titel.');
        $this->assertSame('Feierabendrunde', $this->reload($route)?->getTitle());

        $form = $client->request('GET', '/aktivitaeten/routen/' . $id)->filter('#planned-route-title')->form();
        $form['planned_route_title[title]'] = str_repeat('a', 256);
        $client->submit($form);
        $this->assertResponseStatusCodeSame(422);

        $client->request('POST', '/aktivitaeten/routen/' . $id . '/umbenennen', [
            'planned_route_title' => ['title' => 'Untergeschoben', '_token' => 'falsch'],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Feierabendrunde', $this->reload($route)?->getTitle());
    }

    private function assertForeign(KernelBrowser $client, int $id): void
    {
        foreach (['', '/gpx'] as $suffix) {
            $client->request('GET', '/aktivitaeten/routen/' . $id . $suffix);
            $this->assertResponseStatusCodeSame(404, 'GET ' . $suffix);
        }

        $client->request('POST', '/aktivitaeten/routen/' . $id . '/loeschen', ['_token' => 'falsch']);
        $this->assertResponseStatusCodeSame(404, 'Löschen');

        $client->request('POST', '/aktivitaeten/routen/' . $id . '/umbenennen', ['planned_route_title' => ['title' => 'Gekapert']]);
        $this->assertResponseStatusCodeSame(404, 'Umbenennen');
    }

    private function assertPrivate(KernelBrowser $client): void
    {
        $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    private function submitImport(KernelBrowser $client, string $content, string $filename, ?string $title = null): Crawler
    {
        $directory = sys_get_temp_dir() . '/planned-route-test-' . uniqid('', true);
        mkdir($directory);
        $this->directories[] = $directory;
        file_put_contents($directory . '/' . $filename, $content);

        $form = $client->request('GET', '/aktivitaeten/routen/import')->selectButton('Importieren')->form();
        $fileField = $form->get('planned_route_import[file]');
        $this->assertInstanceOf(FileFormField::class, $fileField);
        $fileField->upload($directory . '/' . $filename);

        if (null !== $title) {
            $form['planned_route_import[title]'] = $title;
        }

        return $client->submit($form);
    }

    private function importViaForm(KernelBrowser $client, string $content, string $filename, ?string $title = null): PlannedRoute
    {
        $crawler = $this->submitImport($client, $content, $filename, $title);

        $this->assertResponseStatusCodeSame(302, $client->getResponse()->isRedirection() ? '' : $crawler->filter('#planned-route-import')->text());
        $this->assertPrivate($client);
        $location = (string) $client->getResponse()->headers->get('Location');
        $this->assertMatchesRegularExpression('#^/aktivitaeten/routen/\d+$#', $location);

        $id = (int) substr($location, strlen('/aktivitaeten/routen/'));
        $this->importedIds[] = $id;

        $this->manager()->clear();
        $route = $this->manager()->getRepository(PlannedRoute::class)->find($id);
        $this->assertInstanceOf(PlannedRoute::class, $route);

        return $route;
    }

    /**
     * Rund 5 km geradeaus mit 60 m Anstieg, ohne den Weg über das Formular.
     */
    private function route(User $user, string $title): PlannedRoute
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'route_');
        file_put_contents($file, RouteTestFiles::track(61));

        $route = static::getContainer()->get(PlannedRouteImporter::class)->import($user, $file, 'runde.gpx', $title);
        unlink($file);
        $route->setSource(self::SOURCE);

        $this->manager()->persist($route);
        $this->manager()->flush();

        return $route;
    }

    private function reload(PlannedRoute $route): ?PlannedRoute
    {
        $this->manager()->clear();

        return $this->manager()->getRepository(PlannedRoute::class)->find($route->getId());
    }

    private function grant(KernelBrowser $client, string $email): User
    {
        $user = $this->getUser($email);
        $this->originalRoles[(int) $user->getId()] ??= array_values(array_diff($user->getRoles(), ['ROLE_ACTIVITIES']));
        $user->setRoles(array_values(array_unique([...$user->getRoles(), 'ROLE_ACTIVITIES'])));
        $this->manager()->flush();

        // Der Upload-Begrenzer zählt je Konto und überdauert den Testlauf (var/cache/test).
        static::getContainer()->get('limiter.upload')->create('user-' . $user->getId())->reset();

        $client->loginUser($user, 'user');

        return $user;
    }

    private function revoke(KernelBrowser $client, User $user): void
    {
        $user->setRoles(array_values(array_diff($user->getRoles(), ['ROLE_ACTIVITIES'])));
        $this->manager()->flush();

        $client->loginUser($user, 'user');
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

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
