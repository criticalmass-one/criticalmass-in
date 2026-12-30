<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Controller\Activity\PlannedRouteSegmentController;
use App\Criticalmass\Activity\ActivityFileStorage;
use App\Criticalmass\Activity\ActivityImporter;
use App\Criticalmass\Activity\ActivityMetadata;
use App\Criticalmass\PlannedRoute\PlannedRouteEditor;
use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\PlannedRoute\Routing\BRouterClient;
use App\Criticalmass\PlannedRoute\Routing\RoutedSegment;
use App\Criticalmass\PlannedRoute\Routing\RoutingPreference;
use App\Criticalmass\PlannedRoute\Routing\SegmentRequest;
use App\Criticalmass\PlannedRoute\Routing\SegmentRouterInterface;
use App\Criticalmass\PlannedRoute\Routing\SegmentRoutingException;
use App\Entity\Activity;
use App\Entity\PlannedRoute;
use App\Entity\User;
use App\Repository\PlannedRouteRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Tests\Criticalmass\Activity\ActivityTestFiles;
use Tests\Criticalmass\PlannedRoute\RouteTestFiles;

/**
 * Der Routeneditor: Formular, Speichern, der Endpunkt für Abschnitte und die Heatmap unter
 * der Karte. Was der Editor im Browser tut, prüft kein Test hier.
 */
class PlannedRouteEditorControllerTest extends AbstractControllerTestCase
{
    private const string OWNER_EMAIL = 'testuser@criticalmass.in';
    private const string SOURCE = 'test';
    private const string SEGMENT_PATH = '/aktivitaeten/routen/abschnitt';
    private const string SEGMENT_BODY = '{"profile": "trekking", "segments": [{"from": [53.25, 10.41], "to": [53.26, 10.42]}]}';

    /** @var array<int, array<string>|null> Rollen vor dem Test, je Konto */
    private array $originalRoles = [];

    /** @var list<int> Routen, die über den Editor entstanden sind */
    private array $createdIds = [];

    /** @var list<int> Konten, deren Begrenzer der Test angefasst hat */
    private array $limitedUserIds = [];

    protected function tearDown(): void
    {
        ClockMock::withClockMock(false);

        $manager = $this->manager();
        $manager->clear();
        $repository = $manager->getRepository(PlannedRoute::class);

        foreach ($repository->findBy(['source' => self::SOURCE]) as $route) {
            $manager->remove($route);
        }

        foreach ($this->createdIds as $id) {
            $route = $repository->find($id);

            if ($route instanceof PlannedRoute) {
                $manager->remove($route);
            }
        }

        $storage = static::getContainer()->get(ActivityFileStorage::class);

        foreach ($manager->getRepository(Activity::class)->findBy(['source' => self::SOURCE]) as $activity) {
            $storage->delete($activity->getFilename());
            $manager->remove($activity);
        }

        foreach ($this->originalRoles as $id => $roles) {
            $manager->find(User::class, $id)?->setRoles($roles);
        }

        $manager->flush();

        foreach ($this->limitedUserIds as $id) {
            $this->resetLimiters($id);
        }

        parent::tearDown();
    }

    public function testGuestsAreSentToTheLogin(): void
    {
        $client = static::createClient();

        foreach (['/aktivitaeten/routen/neu', '/aktivitaeten/routen/1/bearbeiten'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $client->request($method, $path);
                $this->assertResponseRedirects(null, null, $method . ' ' . $path);
            }
        }

        $client->request('POST', self::SEGMENT_PATH, server: ['CONTENT_TYPE' => 'application/json'], content: self::SEGMENT_BODY);
        $this->assertResponseRedirects();
    }

    public function testAccountsWithoutTheRoleAreRefused(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $this->revoke($client, $owner);

        // Vergebene und freie Nummern antworten gleich.
        foreach (['/aktivitaeten/routen/neu', '/aktivitaeten/routen/' . $route->getId() . '/bearbeiten', '/aktivitaeten/routen/999999999/bearbeiten'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $client->request($method, $path);
                $this->assertResponseStatusCodeSame(403, $method . ' ' . $path);
            }
        }

        $client->request('POST', self::SEGMENT_PATH, server: ['CONTENT_TYPE' => 'application/json'], content: self::SEGMENT_BODY);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testListAndViewLinkTheEditor(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');

        $crawler = $client->request('GET', '/aktivitaeten/routen');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#planned-route-list a[href="/aktivitaeten/routen/neu"]'));

        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $route->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter(sprintf('#planned-route-view a[href="/aktivitaeten/routen/%d/bearbeiten"]', $route->getId())));
    }

    public function testTheEmptyEditorKnowsItsEndpointAndStartsWithoutRouting(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);

        $crawler = $client->request('GET', '/aktivitaeten/routen/neu');

        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $this->assertStringContainsString('Neue Route', $crawler->filter('title')->text());

        $editor = $this->editor($crawler);
        $this->assertSame(self::SEGMENT_PATH, $editor->attr('data-map--route-editor-segment-url-value'));
        $this->assertNotSame('', (string) $editor->attr('data-map--route-editor-csrf-value'));
        // Ohne ROUTING_URL gibt es keinen Dienst: Neue Abschnitte entstehen gerade.
        $this->assertSame('false', $editor->attr('data-map--route-editor-routing-value'));
        // Der Entwurf im Browser hängt am Konto: Der Nächste am selben Gerät bekommt ihn nicht.
        $this->assertSame($owner->getId() . '-neu', $editor->attr('data-map--route-editor-draft-key-value'));
        $this->assertCount(1, $editor->filter('[data-map--route-editor-target="map"]'));

        $form = $crawler->selectButton('Speichern')->form();
        // Der Titel kommt erst nach dem Speichern, auf der Ansicht.
        $this->assertFalse($form->has('planned_route[title]'));
        $this->assertCount(0, $editor->filter('input[type="text"]'));
        $this->assertSame('', $form['planned_route[polyline]']->getValue());
        $this->assertSame('[]', $form['planned_route[waypoints]']->getValue());
        $this->assertSame('', $form['planned_route[elevations]']->getValue());
        $this->assertSame('trekking', $form['planned_route[profile]']->getValue());
        $this->assertSame('balanced', $form['planned_route[preference]']->getValue());

        foreach (['undo', 'redo', 'reverse', 'home', 'clear', 'save', 'distance', 'ascent', 'descent', 'chart', 'profileToggle', 'profile', 'preference', 'polyline', 'waypoints', 'elevations', 'panel', 'busy', 'busyText', 'status', 'statusText', 'retry', 'reload'] as $target) {
            $this->assertCount(1, $editor->filter(sprintf('[data-map--route-editor-target="%s"]', $target)), $target);
        }

        // Die Rückmeldung zum Routing ist da, aber leer und ausgeblendet, bis der Editor sie füllt.
        $busy = $editor->filter('[data-map--route-editor-target="busy"]');
        $this->assertNotNull($busy->attr('hidden'));
        $this->assertSame('status', $busy->ancestors()->first()->attr('role'));
        $this->assertSame('', $editor->filter('[data-map--route-editor-target="busyText"]')->text());
        $this->assertStringContainsString('visually-hidden', (string) $editor->filter('[data-map--route-editor-target="busyText"]')->attr('class'));
        $status = $editor->filter('[data-map--route-editor-target="status"]');
        $this->assertNotNull($status->attr('hidden'));
        $this->assertSame('alert', $status->attr('role'));
        $this->assertSame('', $editor->filter('[data-map--route-editor-target="statusText"]')->text());

        foreach (['retry' => 'Erneut versuchen', 'reload' => 'Neu laden'] as $target => $label) {
            $button = $editor->filter(sprintf('button[data-map--route-editor-target="%s"]', $target));
            $this->assertSame('button', $button->attr('type'));
            $this->assertNotNull($button->attr('hidden'));
            $this->assertSame($label, $button->text());
            $this->assertStringContainsString('#' . $target, (string) $button->attr('data-action'));
        }

        // Zur Wahl stehen nur Profile, die der Dienst mitbringt und die fürs Rad gedacht sind.
        $profile = $editor->filter('select[data-map--route-editor-target="profile"]');
        $this->assertSame(
            ['trekking' => 'Tourenrad', 'fastbike' => 'Rennrad', 'fastbike-verylowtraffic' => 'Rennrad, wenig Verkehr', 'gravel' => 'Gravelbike', 'mtb' => 'Mountainbike'],
            array_column($profile->filter('option')->each(static fn (Crawler $option): array => [(string) $option->attr('value'), $option->text()]), 1, 0),
        );
        // Ohne Dienst gibt es nichts zu wählen.
        $this->assertStringContainsString('d-none', (string) $profile->ancestors()->first()->attr('class'));

        // Die Streckenführung steht in einer eigenen Zeile darunter, in dieser Reihenfolge.
        $preference = $editor->filter('select[data-map--route-editor-target="preference"]');
        $this->assertCount(1, $preference);
        $this->assertSame(
            [['balanced', 'Ausgewogen'], ['shortest', 'Kürzeste Strecke'], ['comfortable', 'Angenehmste Strecke'], ['flat', 'Wenig Höhenmeter'], ['hilly', 'Viele Höhenmeter']],
            $preference->filter('option')->each(static fn (Crawler $option): array => [(string) $option->attr('value'), $option->text()]),
        );
        $this->assertStringContainsString('#changePreference', (string) $preference->attr('data-action'));
        $this->assertStringContainsString('d-none', (string) $preference->ancestors()->first()->attr('class'));
        $this->assertNotSame($profile->ancestors()->first()->getNode(0), $preference->ancestors()->first()->getNode(0));
        $this->assertSame('Streckenführung', $editor->filter(sprintf('label[for="%s"]', $preference->attr('id')))->text());
        $this->assertStringContainsString('visually-hidden', (string) $editor->filter(sprintf('label[for="%s"]', $preference->attr('id')))->attr('class'));
        $this->assertNotNull($editor->filter('[data-map--route-editor-target="chart"]')->attr('hidden'));

        // Das Höhenprofil hat einen Knopf ohne Text; ohne Höhen ist er gesperrt.
        $toggle = $editor->filter('button[data-map--route-editor-target="profileToggle"]');
        $this->assertSame('button', $toggle->attr('type'));
        $this->assertNotNull($toggle->attr('disabled'));
        $this->assertSame('false', $toggle->attr('aria-pressed'));
        $this->assertSame('Höhenprofil', $toggle->attr('aria-label'));
        $this->assertSame('Höhenprofil', $toggle->attr('title'));
        $this->assertSame('', trim($toggle->text()));
        $this->assertStringContainsString('#toggleProfile', (string) $toggle->attr('data-action'));
        $this->assertSame('', $editor->filter('[data-map--route-editor-target="ascent"]')->text());
        $this->assertSame('', $editor->filter('[data-map--route-editor-target="descent"]')->text());

        // Ob ein Abschnitt Wegen folgt, steht nicht zur Wahl.
        $this->assertCount(0, $editor->filter('[data-map--route-editor-target="mode"]'));
        $this->assertCount(0, $editor->filter('[data-action*="setMode"]'));

        // Der Zurück-Pfeil bleibt ein gewöhnlicher Link; der Editor merkt sich nur, dass danach nichts bleiben soll.
        $back = $editor->filter('a[aria-label="Zurück"]');
        $this->assertCount(1, $back);
        $this->assertSame('/aktivitaeten/routen', $back->attr('href'));
        $this->assertSame('click->map--route-editor#discard', $back->attr('data-action'));
    }

    public function testTheEmptyEditorKnowsWhereTheLatestRouteLies(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);

        // Ohne eigene Route gibt es keinen Ausgangsausschnitt.
        $editor = $this->editor($client->request('GET', '/aktivitaeten/routen/neu'));
        $this->assertNull($editor->attr('data-map--route-editor-fallback-bounds-value'));

        // In Hamburg, zuerst angelegt und zuletzt geändert; die zweite liegt bei Lüneburg.
        $hamburg = [new RoutePoint(53.55049, 9.99351), new RoutePoint(53.56012, 10.00449)];
        $latest = $this->route($owner, 'Stadtrunde')->setPolyline(RouteGeometry::encodePolyline($hamburg));
        $this->route($owner, 'Feierabendrunde');
        // Eine fremde Route, noch später geändert, spielt keine Rolle.
        $foreign = $this->route($this->otherUser(), 'Fremde Runde')->setPolyline(RouteGeometry::encodePolyline([new RoutePoint(48.1, 11.5), new RoutePoint(48.2, 11.6)]));
        $this->manager()->flush();

        $connection = $this->manager()->getConnection();
        $connection->executeStatement("UPDATE planned_route SET updatedat = updatedat + interval '1 hour' WHERE id = ?", [$latest->getId()]);
        $connection->executeStatement("UPDATE planned_route SET updatedat = updatedat + interval '2 hours' WHERE id = ?", [$foreign->getId()]);

        $crawler = $client->request('GET', '/aktivitaeten/routen/neu');

        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);

        $value = (string) $this->editor($crawler)->attr('data-map--route-editor-fallback-bounds-value');
        // Nach außen gerundet: Im HTML steht kein genauer Punkt der Route.
        $this->assertSame([[53.55, 9.993], [53.561, 10.005]], json_decode($value, true));
        $this->assertDoesNotMatchRegularExpression('/\\d\\.\\d{4}/', $value);

        // Beim Bearbeiten hat die Route selbst Grenzen.
        $editor = $this->editor($client->request('GET', '/aktivitaeten/routen/' . $latest->getId() . '/bearbeiten'));
        $this->assertNull($editor->attr('data-map--route-editor-fallback-bounds-value'));
    }

    public function testARefusedNewRouteComesBackWithTheFormAsBefore(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $this->route($owner, 'Feierabendrunde');

        $form = $client->request('GET', '/aktivitaeten/routen/neu')->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = '';
        $form['planned_route[waypoints]'] = '[]';
        $form['planned_route[elevations]'] = '';
        $crawler = $client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertPrivate($client);
        $this->assertStringContainsString(PlannedRouteEditor::MESSAGE_TOO_SHORT, $this->editor($crawler)->text());
        $this->assertNotNull($this->editor($crawler)->attr('data-map--route-editor-fallback-bounds-value'));
        $this->assertSame('true', $this->editor($crawler)->attr('data-map--route-editor-unsaved-value'));
    }

    public function testADrawnRouteIsSavedWithNumbersFromTheServer(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $points = $this->points(5);

        $form = $client->request('GET', '/aktivitaeten/routen/neu')->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = RouteGeometry::encodePolyline($points);
        // Die Lage der Stützpunkte nimmt der Server aus dem Verlauf, nicht aus dieser Liste.
        $form['planned_route[waypoints]'] = (string) json_encode([
            ['lat' => 1.0, 'lon' => 2.0, 'i' => 0, 'mode' => 'straight'],
            ['lat' => 1.0, 'lon' => 2.0, 'i' => 2, 'mode' => 'straight'],
            ['lat' => 1.0, 'lon' => 2.0, 'i' => 4, 'mode' => 'routed'],
        ]);
        $form['planned_route[elevations]'] = '[20, 30, 40, 50, 60]';
        $form['planned_route[profile]'] = 'gravel';
        $form['planned_route[preference]'] = 'flat';
        $client->submit($form);

        $route = $this->created($client);
        $this->assertSame('flat', $route->getPreference());

        $this->assertSame((int) $owner->getId(), (int) $route->getUser()->getId());
        $this->assertMatchesRegularExpression('/^Route vom \d{2}\.\d{2}\.\d{4}$/', $route->getTitle());
        $this->assertSame(PlannedRoute::SOURCE_EDITOR, $route->getSource());
        // Ein Abschnitt folgt Wegen, also gehört das Profil zur Route.
        $this->assertSame('gravel', $route->getProfile());
        $this->assertSame(RouteGeometry::encodePolyline($points), $route->getPolyline());
        $this->assertEqualsWithDelta(0.445, $route->getDistance(), 0.002);
        $this->assertSame(40.0, $route->getElevationGain());
        $this->assertEquals([
            ['lat' => 53.25, 'lon' => 10.41, 'i' => 0, 'mode' => 'straight'],
            ['lat' => 53.252, 'lon' => 10.41, 'i' => 2, 'mode' => 'straight'],
            ['lat' => 53.254, 'lon' => 10.41, 'i' => 4, 'mode' => 'routed'],
        ], $route->getWaypoints());

        // Beim nächsten Öffnen steht derselbe Stand wieder im Formular.
        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $route->getId() . '/bearbeiten');
        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $this->assertStringContainsString('Route bearbeiten', $crawler->filter('title')->text());
        $this->assertStringNotContainsString('Route vom', $crawler->filter('head')->html(), 'Der Name einer privaten Route gehört nicht in den Seitentitel.');
        $this->assertStringStartsWith($owner->getId() . '-' . $route->getId() . '-', (string) $this->editor($crawler)->attr('data-map--route-editor-draft-key-value'));

        $form = $crawler->selectButton('Speichern')->form();
        $this->assertFalse($form->has('planned_route[title]'));
        $this->assertSame($route->getPolyline(), $form['planned_route[polyline]']->getValue());
        $this->assertEquals($route->getWaypoints(), json_decode($form['planned_route[waypoints]']->getValue(), true));
        $this->assertEquals([20, 30, 40, 50, 60], json_decode($form['planned_route[elevations]']->getValue(), true));
        $this->assertSame('gravel', $form['planned_route[profile]']->getValue());
        $this->assertSame('flat', $form['planned_route[preference]']->getValue());

        // Wird die Route wieder ganz von Hand geführt, hat sie weder Profil noch Streckenführung.
        $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "straight"}, {"i": 4, "mode": "straight"}]';
        $client->submit($form);
        $this->assertResponseRedirects('/aktivitaeten/routen/' . $route->getId());
        $this->assertNull($this->reload($route)?->getProfile());
        $this->assertNull($this->reload($route)?->getPreference());

        $form = $client->request('GET', '/aktivitaeten/routen/' . $route->getId() . '/bearbeiten')->selectButton('Speichern')->form();
        $this->assertSame('trekking', $form['planned_route[profile]']->getValue());
        $this->assertSame('balanced', $form['planned_route[preference]']->getValue());
    }

    public function testAGapInTheElevationsStaysStoredAndIsOnlyFilledInTheExport(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);

        // Vier Punkte mit je rund 111 m Abstand; der dritte ist ein Stützpunkt ohne Höhe.
        $form = $client->request('GET', '/aktivitaeten/routen/neu')->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = RouteGeometry::encodePolyline($this->points(4));
        $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "routed"}, {"i": 2, "mode": "routed"}, {"i": 3, "mode": "routed"}]';
        $form['planned_route[elevations]'] = '[100, 102, null, 104]';
        $client->submit($form);

        $route = $this->created($client);
        $this->assertSame([100.0, 102.0, null, 104.0], $route->getElevations());
        // Gerechnet aus den gespeicherten Werten; mit dem gefüllten Zwischenwert wären es 3 m.
        $this->assertSame(4.0, $route->getElevationGain());

        // Der Export füllt die Lücke.
        $client->request('GET', '/aktivitaeten/routen/' . $route->getId() . '/gpx');
        $this->assertResponseIsSuccessful();
        $gpx = (string) $client->getResponse()->getContent();
        $this->assertSame(4, substr_count($gpx, '<trkpt '));
        preg_match_all('#<ele>([^<]+)</ele>#', $gpx, $matches);
        $this->assertSame(['100.0', '102.0', '103.0', '104.0'], $matches[1]);

        $client->request('GET', '/aktivitaeten/routen/' . $route->getId());
        $this->assertResponseIsSuccessful();

        // Weder Export noch Ansicht haben die Zeile angefasst.
        $stored = $this->reload($route);
        $this->assertSame([100.0, 102.0, null, 104.0], $stored?->getElevations());
        $this->assertSame(4.0, $stored->getElevationGain());

        // Ohne Änderung noch einmal gespeichert: derselbe Stand, derselbe Anstieg.
        $form = $client->request('GET', '/aktivitaeten/routen/' . $route->getId() . '/bearbeiten')->selectButton('Speichern')->form();
        $this->assertEquals([100, 102, null, 104], json_decode($form['planned_route[elevations]']->getValue(), true));
        $client->submit($form);
        $this->assertResponseRedirects('/aktivitaeten/routen/' . $route->getId());

        $stored = $this->reload($route);
        $this->assertSame([100.0, 102.0, null, 104.0], $stored?->getElevations());
        $this->assertSame(4.0, $stored->getElevationGain());
    }

    public function testTheViewShowsProfileAndElevationsOnlyWhereTheRouteHasThem(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);

        // Fünf Punkte nach Norden, je 111 m und zehn Meter höher, der letzte Abschnitt entlang von Wegen.
        $form = $client->request('GET', '/aktivitaeten/routen/neu')->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = RouteGeometry::encodePolyline($this->points(5));
        $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "straight"}, {"i": 4, "mode": "routed"}]';
        $form['planned_route[elevations]'] = '[20, 30, 40, 50, 60]';
        $form['planned_route[profile]'] = 'fastbike-verylowtraffic';
        $client->submit($form);
        $route = $this->created($client);

        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $route->getId());
        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $this->assertStringContainsString('Rennrad, wenig Verkehr', $crawler->filter('main, body')->first()->text());
        // „Ausgewogen“ ist der gewöhnliche Fall und steht nicht eigens da.
        $this->assertSame('balanced', $route->getPreference());
        $this->assertStringNotContainsString('Streckenführung', $crawler->filter('#planned-route-numbers')->text());
        $this->assertStringNotContainsString('Ausgewogen', $crawler->filter('#planned-route-numbers')->text());

        // Jede andere Streckenführung bekommt ihre Kachel neben dem Profil.
        $this->reload($route)?->setPreference('hilly');
        $this->manager()->flush();
        $numbers = $client->request('GET', '/aktivitaeten/routen/' . $route->getId())->filter('#planned-route-numbers')->text();
        $this->assertStringContainsString('Streckenführung', $numbers);
        $this->assertStringContainsString('Viele Höhenmeter', $numbers);
        $this->assertStringContainsString('Rennrad, wenig Verkehr', $numbers);

        // Bei der kürzesten Strecke hat das Radprofil nicht gewirkt: keine Kachel „Profil“.
        $this->reload($route)?->setPreference('shortest');
        $this->manager()->flush();
        $numbers = $client->request('GET', '/aktivitaeten/routen/' . $route->getId())->filter('#planned-route-numbers')->text();
        $this->assertStringContainsString('Kürzeste Strecke', $numbers);
        $this->assertStringNotContainsString('Profil', $numbers);
        $this->assertStringNotContainsString('Rennrad', $numbers);

        // Ein Wert in der Zeile, den es nicht mehr gibt, bricht die Seite nicht.
        $this->reload($route)?->setPreference('scenic');
        $this->manager()->flush();
        $numbers = $client->request('GET', '/aktivitaeten/routen/' . $route->getId())->filter('#planned-route-numbers')->text();
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('Streckenführung', $numbers);
        $this->assertStringContainsString('Rennrad, wenig Verkehr', $numbers);

        $this->reload($route)?->setPreference(null);
        $this->manager()->flush();
        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $route->getId());

        // Die Kurve zeichnet derselbe Baustein wie bei einer Aufzeichnung.
        $chart = $crawler->filter('#planned-route-profile[data-controller="track-analysis"]');
        $this->assertCount(1, $chart);
        $series = json_decode((string) $chart->attr('data-track-analysis-series-value'), true);
        $this->assertSame(['distance', 'elevation'], array_keys($series));
        $this->assertCount(5, $series['distance']);
        $this->assertEqualsWithDelta(0.445, end($series['distance']) + $series['distance'][0], 0.003);
        $this->assertEqualsWithDelta(20.0, $series['elevation'][0], 5.1);
        $this->assertEqualsWithDelta(60.0, end($series['elevation']), 5.1);

        // Eine Route ohne Höhen und ohne gerechnete Abschnitte zeigt weder Kurve noch Profil.
        $form = $client->request('GET', '/aktivitaeten/routen/neu')->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = RouteGeometry::encodePolyline($this->points(3));
        $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "straight"}]';
        $form['planned_route[profile]'] = 'mtb';
        $client->submit($form);
        $flat = $this->created($client);
        $this->assertNull($flat->getProfile());

        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $flat->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('#planned-route-profile'));
        $this->assertCount(0, $crawler->filter('[data-controller="track-analysis"]'));
        $this->assertStringNotContainsString('Mountainbike', (string) $client->getResponse()->getContent());

        // Ein Profilname in der Zeile, den es nicht mehr gibt, bricht die Seite nicht.
        $route->setProfile('safety');
        $this->manager()->flush();
        $client->request('GET', '/aktivitaeten/routen/' . $route->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('safety', (string) $client->getResponse()->getContent());
    }

    public function testAnImportedRouteGetsWaypointsWhenItIsOpenedAndKeepsThemWhenSaved(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Aus der Datei');
        $id = (int) $route->getId();
        $polyline = $route->getPolyline();
        $this->assertNull($route->getWaypoints());

        $form = $client->request('GET', '/aktivitaeten/routen/' . $id . '/bearbeiten')->selectButton('Speichern')->form();

        $waypoints = json_decode($form['planned_route[waypoints]']->getValue(), true);
        $this->assertSame([[0, 'imported'], [60, 'imported']], array_map(static fn (array $waypoint): array => [$waypoint['i'], $waypoint['mode']], $waypoints));
        $this->assertCount(61, json_decode($form['planned_route[elevations]']->getValue(), true));
        $this->assertNull($this->reload($route)?->getWaypoints(), 'Das Öffnen allein ändert nichts.');

        $client->submit($form);

        $this->assertResponseRedirects('/aktivitaeten/routen/' . $id);
        $this->assertPrivate($client);

        $saved = $this->reload($route);
        $this->assertNotNull($saved);
        $this->assertSame('Aus der Datei', $saved->getTitle(), 'Den Titel ändert das Bearbeiten nicht.');
        $this->assertSame($polyline, $saved->getPolyline());
        $this->assertSame(self::SOURCE, $saved->getSource(), 'Woher eine Route stammt, ändert das Bearbeiten nicht.');
        $this->assertCount(2, (array) $saved->getWaypoints());
        $this->assertEqualsWithDelta(5.0, $saved->getDistance(), 0.1);
        $this->assertSame(60.0, $saved->getElevationGain());
    }

    public function testUnusableSubmissionsChangeNothing(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $id = (int) $route->getId();
        $polyline = $route->getPolyline();
        $line = RouteGeometry::encodePolyline($this->points(3));
        $marks = '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "straight"}]';

        $cases = [
            'kein Verlauf' => ['', '[]', PlannedRouteEditor::MESSAGE_TOO_SHORT],
            'Verlauf mit fremden Zeichen' => [$line . ' <script>', $marks, PlannedRouteEditor::MESSAGE_INVALID],
            'Stützpunkte passen nicht zum Verlauf' => [$line, '[{"i": 0, "mode": "straight"}, {"i": 7, "mode": "straight"}]', PlannedRouteEditor::MESSAGE_INVALID],
            'unbekannte Art' => [$line, '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "geflogen"}]', PlannedRouteEditor::MESSAGE_INVALID],
            'zu viele Stützpunkte' => [
                RouteGeometry::encodePolyline($this->points(252)),
                (string) json_encode(array_map(static fn (int $i): array => ['i' => $i, 'mode' => 'straight'], range(0, 251))),
                PlannedRouteEditor::MESSAGE_TOO_MANY_WAYPOINTS,
            ],
        ];

        foreach ($cases as $name => [$submittedLine, $submittedMarks, $message]) {
            $form = $client->request('GET', '/aktivitaeten/routen/' . $id . '/bearbeiten')->selectButton('Speichern')->form();
            $form['planned_route[polyline]'] = $submittedLine;
            $form['planned_route[waypoints]'] = $submittedMarks;
            $form['planned_route[elevations]'] = '';
            $crawler = $client->submit($form);

            $this->assertResponseStatusCodeSame(422, $name);
            $this->assertPrivate($client);
            $this->assertStringContainsString($message, $this->editor($crawler)->text(), $name);
            // Was gezeichnet war, steht weiter im Formular: Ein Fehler kostet nicht die Arbeit.
            $this->assertSame($submittedLine, $crawler->selectButton('Speichern')->form()['planned_route[polyline]']->getValue(), $name);

            $unchanged = $this->reload($route);
            $this->assertNotNull($unchanged, $name);
            $this->assertSame('Feierabendrunde', $unchanged->getTitle(), $name);
            $this->assertSame($polyline, $unchanged->getPolyline(), $name);
            $this->assertNull($unchanged->getWaypoints(), $name);
        }

        // Ein Profil, das nicht in der Liste steht, kommt nicht am Formular vorbei.
        foreach (['car-vario', '../trekking', 'custom_1400767688382'] as $profile) {
            $form = $client->request('GET', '/aktivitaeten/routen/' . $id . '/bearbeiten')->selectButton('Speichern')->form();
            $form['planned_route[polyline]'] = $line;
            $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "routed"}]';
            $form['planned_route[elevations]'] = '';
            $field = $form->get('planned_route[profile]');
            $this->assertInstanceOf(ChoiceFormField::class, $field);
            $field->disableValidation()->setValue($profile);
            $client->submit($form);

            $this->assertResponseStatusCodeSame(422, $profile);
            $unchanged = $this->reload($route);
            $this->assertNotNull($unchanged, $profile);
            $this->assertSame('Feierabendrunde', $unchanged->getTitle(), $profile);
            $this->assertSame($polyline, $unchanged->getPolyline(), $profile);
            $this->assertNull($unchanged->getProfile(), $profile);
        }

        // Für die Streckenführung gilt dasselbe.
        foreach (['scenic', 'trekking', 'profile:uphillcost'] as $preference) {
            $form = $client->request('GET', '/aktivitaeten/routen/' . $id . '/bearbeiten')->selectButton('Speichern')->form();
            $form['planned_route[polyline]'] = $line;
            $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "routed"}]';
            $form['planned_route[elevations]'] = '';
            $field = $form->get('planned_route[preference]');
            $this->assertInstanceOf(ChoiceFormField::class, $field);
            $field->disableValidation()->setValue($preference);
            $client->submit($form);

            $this->assertResponseStatusCodeSame(422, $preference);
            $unchanged = $this->reload($route);
            $this->assertNotNull($unchanged, $preference);
            $this->assertSame($polyline, $unchanged->getPolyline(), $preference);
            $this->assertNull($unchanged->getPreference(), $preference);
        }

        $client->request('POST', '/aktivitaeten/routen/' . $id . '/bearbeiten', [
            'planned_route' => ['polyline' => $line, 'waypoints' => $marks, 'elevations' => '', '_token' => 'falsch'],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame($polyline, $this->reload($route)?->getPolyline());

        // Ein anderes unbekanntes Feld wird abgelehnt und ändert nichts.
        $form = $client->request('GET', '/aktivitaeten/routen/' . $id . '/bearbeiten')->selectButton('Speichern')->form();
        $values = $form->getPhpValues();
        $values['planned_route']['distance'] = '1';
        $values['planned_route']['polyline'] = $line;
        $values['planned_route']['waypoints'] = $marks;
        $client->request('POST', '/aktivitaeten/routen/' . $id . '/bearbeiten', $values);
        $this->assertResponseStatusCodeSame(422);
        $saved = $this->reload($route);
        $this->assertInstanceOf(PlannedRoute::class, $saved);
        $this->assertSame('Feierabendrunde', $saved->getTitle());
        $this->assertSame($polyline, $saved->getPolyline());

        // Ohne Verlauf entsteht auch keine neue Route.
        $before = $this->manager()->getRepository(PlannedRoute::class)->count(['user' => $owner]);
        $form = $client->request('GET', '/aktivitaeten/routen/neu')->selectButton('Speichern')->form();
        $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->manager()->clear();
        $this->assertSame($before, $this->manager()->getRepository(PlannedRoute::class)->count(['user' => $owner]));
    }

    #[Group('time-sensitive')]
    public function testANewRouteIsNamedAfterItsDayAndTheViewAsksForATitleOnce(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);

        // 23:30 UTC am 30.06. ist in Berlin schon der 01.07. Das time() der Entity stellt tests/bootstrap.php um.
        ClockMock::withClockMock((new \DateTimeImmutable('2026-06-30 23:30:00', new \DateTimeZone('UTC')))->getTimestamp());

        $form = $client->request('GET', '/aktivitaeten/routen/neu')->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = RouteGeometry::encodePolyline($this->points(3));
        $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "straight"}]';
        $client->submit($form);
        ClockMock::withClockMock(false);

        $route = $this->created($client);
        $id = (int) $route->getId();
        $this->assertSame('Route vom 01.07.2026', $route->getTitle());

        // Die erste Ansicht: leeres Feld mit Fokus, der automatische Titel nur als Platzhalter, die Karte davor.
        $crawler = $client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $this->assertSame('Route vom 01.07.2026', $crawler->filter('h1')->text());
        $field = $crawler->filter('#planned-route-title input[type="text"]');
        $this->assertCount(1, $field);
        $this->assertSame('', (string) $field->attr('value'));
        $this->assertNotNull($field->attr('autofocus'));
        $this->assertSame('Route vom 01.07.2026', $field->attr('placeholder'));
        $this->assertTrue($this->titleComesBeforeTheMap($client));

        // Der zweite Aufruf ist die gewöhnliche Ansicht.
        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $id);
        $field = $crawler->filter('#planned-route-title input[type="text"]');
        $this->assertSame('Route vom 01.07.2026', $field->attr('value'));
        $this->assertNull($field->attr('autofocus'));
        $this->assertNull($field->attr('placeholder'));
        $this->assertFalse($this->titleComesBeforeTheMap($client));

        // Bearbeiten erhält den Titel, und danach fragt die Ansicht nicht noch einmal.
        $this->reload($route)?->setTitle('Runde über den Deich');
        $this->manager()->flush();
        $form = $client->request('GET', '/aktivitaeten/routen/' . $id . '/bearbeiten')->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = RouteGeometry::encodePolyline($this->points(4));
        $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "straight"}, {"i": 3, "mode": "straight"}]';
        $client->submit($form);
        $this->assertResponseRedirects('/aktivitaeten/routen/' . $id);

        $saved = $this->reload($route);
        $this->assertInstanceOf(PlannedRoute::class, $saved);
        $this->assertSame('Runde über den Deich', $saved->getTitle());
        $this->assertSame(RouteGeometry::encodePolyline($this->points(4)), $saved->getPolyline());

        $crawler = $client->followRedirect();
        $field = $crawler->filter('#planned-route-title input[type="text"]');
        $this->assertSame('Runde über den Deich', $field->attr('value'));
        $this->assertNull($field->attr('autofocus'));
        $this->assertFalse($this->titleComesBeforeTheMap($client));
    }

    public function testAnEditorFromBeforeTheTitleMovedStillSaves(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $id = (int) $route->getId();
        $line = RouteGeometry::encodePolyline($this->points(4));
        $marks = '[{"i": 0, "mode": "straight"}, {"i": 3, "mode": "straight"}]';

        // Das alte Formular schickt sein Titelfeld mit: Gespeichert wird der Verlauf, der Titel bleibt.
        $form = $client->request('GET', '/aktivitaeten/routen/' . $id . '/bearbeiten')->selectButton('Speichern')->form();
        $values = $form->getPhpValues();
        $values['planned_route']['title'] = 'Untergeschoben';
        $values['planned_route']['polyline'] = $line;
        $values['planned_route']['waypoints'] = $marks;
        $values['planned_route']['elevations'] = '';
        $client->request('POST', '/aktivitaeten/routen/' . $id . '/bearbeiten', $values);
        $this->assertResponseRedirects('/aktivitaeten/routen/' . $id);

        $saved = $this->reload($route);
        $this->assertInstanceOf(PlannedRoute::class, $saved);
        $this->assertSame('Feierabendrunde', $saved->getTitle());
        $this->assertSame($line, $saved->getPolyline());

        // Auch eine neue Route entsteht, mit dem Titel vom Server.
        $form = $client->request('GET', '/aktivitaeten/routen/neu')->selectButton('Speichern')->form();
        $values = $form->getPhpValues();
        $values['planned_route']['title'] = 'Untergeschoben';
        $values['planned_route']['polyline'] = $line;
        $values['planned_route']['waypoints'] = $marks;
        $values['planned_route']['elevations'] = '';
        $client->request('POST', '/aktivitaeten/routen/neu', $values);

        $this->assertStringStartsWith('Route vom ', (string) $this->created($client)->getTitle());
    }

    public function testARefusedTitleIsShownAboveTheMap(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');

        $form = $client->request('GET', '/aktivitaeten/routen/' . $route->getId())->filter('#planned-route-title')->form();
        $this->assertFalse($this->titleComesBeforeTheMap($client));
        $form['planned_route_title[title]'] = '';
        $crawler = $client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertPrivate($client);
        $this->assertTrue($this->titleComesBeforeTheMap($client));
        $this->assertStringContainsString('Bitte gib einen Titel an.', $crawler->filter('#planned-route-title')->text());
        $field = $crawler->filter('#planned-route-title input[type="text"]');
        $this->assertNotNull($field->attr('autofocus'));
        $this->assertSame('Feierabendrunde', $field->attr('placeholder'));
        $this->assertSame('Feierabendrunde', $this->reload($route)?->getTitle());
    }

    public function testTheDefaultTitleCountsTheDayInBerlin(): void
    {
        $this->assertSame('Route vom 31.12.2026', PlannedRoute::defaultTitle(new \DateTimeImmutable('2026-12-31 22:59:59', new \DateTimeZone('UTC'))));
        $this->assertSame('Route vom 01.01.2027', PlannedRoute::defaultTitle(new \DateTime('2026-12-31 23:00:00', new \DateTimeZone('UTC'))));
        $this->assertSame('Route vom 30.06.2026', PlannedRoute::defaultTitle(new \DateTimeImmutable('2026-07-01 03:00:00', new \DateTimeZone('Asia/Tokyo'))));
    }

    /** Steht das Titelformular in der Antwort vor der Landkarte? Genau eines von beidem gibt es je Seite. */
    private function titleComesBeforeTheMap(KernelBrowser $client): bool
    {
        $content = (string) $client->getResponse()->getContent();
        $title = strpos($content, 'id="planned-route-title"');
        $map = strpos($content, 'data-controller="map--planned-route-map"');

        $this->assertNotFalse($title);
        $this->assertNotFalse($map);
        $this->assertSame(1, substr_count($content, 'id="planned-route-title"'));

        return $title < $map;
    }

    public function testTheDraftIsOnlyClearedOnceTheRouteIsSaved(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $line = RouteGeometry::encodePolyline($this->points(3));
        $marks = '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "straight"}]';
        $savedDraft = fn (Crawler $crawler): ?string => $crawler->filter('[data-controller="map--planned-route-map"]')->attr('data-map--planned-route-map-saved-draft-value');

        // Ein abgelehnter Stand: kein Hinweis für die Routenansicht, der Entwurf bleibt.
        $existing = $this->route($owner, 'Feierabendrunde');
        $existingId = (int) $existing->getId();
        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $existingId . '/bearbeiten');
        $existingKey = (string) $this->editor($crawler)->attr('data-map--route-editor-draft-key-value');
        $this->assertStringStartsWith($owner->getId() . '-' . $existingId . '-', $existingKey);
        $form = $crawler->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = '';
        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame($existingKey, $this->editor($crawler)->attr('data-map--route-editor-draft-key-value'), 'Nach einer Absage gilt derselbe Entwurf weiter.');
        $this->assertSame('', $savedDraft($client->request('GET', '/aktivitaeten/routen/' . $existingId)));

        // Eine neue Route: Erst die Ansicht nach dem Speichern nennt den erledigten Entwurf, und nur einmal.
        $form = $client->request('GET', '/aktivitaeten/routen/neu')->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = $line;
        $form['planned_route[waypoints]'] = $marks;
        $client->submit($form);
        $route = $this->created($client);

        $this->assertSame('', $savedDraft($client->request('GET', '/aktivitaeten/routen/' . $existingId)), 'Eine andere Route räumt den Entwurf nicht weg.');
        $crawler = $client->request('GET', '/aktivitaeten/routen/' . $route->getId());
        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $this->assertSame($owner->getId() . '-neu', $savedDraft($crawler));
        $this->assertSame('', $savedDraft($client->request('GET', '/aktivitaeten/routen/' . $route->getId())));

        // Eine vorhandene Route: erledigt ist der Entwurf zu dem Stand, mit dem der Editor geöffnet wurde.
        $form = $client->request('GET', '/aktivitaeten/routen/' . $existingId . '/bearbeiten')->selectButton('Speichern')->form();
        $client->submit($form);
        $this->assertResponseRedirects('/aktivitaeten/routen/' . $existingId);
        $this->assertSame($existingKey, $savedDraft($client->followRedirect()));
    }

    public function testTheThrottleAnswersWithTheFormAndKeepsWhatWasDrawn(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $polyline = $route->getPolyline();
        $line = RouteGeometry::encodePolyline($this->points(3));

        $limiter = static::getContainer()->get('limiter.track_edit')->create('user-' . $owner->getId());
        $limiter->reset();
        $this->assertTrue($limiter->consume(20)->isAccepted());

        $form = $client->request('GET', '/aktivitaeten/routen/' . $route->getId() . '/bearbeiten')->selectButton('Speichern')->form();
        $form['planned_route[polyline]'] = $line;
        $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "straight"}]';
        $form['planned_route[elevations]'] = '';
        $crawler = $client->submit($form);

        // Keine Fehlerseite: Das Formular kommt mit dem abgeschickten Stand zurück.
        $this->assertResponseStatusCodeSame(429);
        $this->assertPrivate($client);
        $this->assertGreaterThanOrEqual(1, (int) $client->getResponse()->headers->get('Retry-After'));
        $this->assertStringContainsString('Zu viele Änderungen', $this->editor($crawler)->text());

        $form = $crawler->selectButton('Speichern')->form();
        $this->assertSame($line, $form['planned_route[polyline]']->getValue());
        // Der Editor erfährt, dass dieser Stand nicht gespeichert ist: Sonst fragte der Browser
        // beim Verlassen nicht nach.
        $this->assertSame('true', $this->editor($crawler)->attr('data-map--route-editor-unsaved-value'));
        $this->assertSame('false', $this->editor($client->request('GET', '/aktivitaeten/routen/' . $route->getId() . '/bearbeiten'))->attr('data-map--route-editor-unsaved-value'));

        $unchanged = $this->reload($route);
        $this->assertNotNull($unchanged);
        $this->assertSame('Feierabendrunde', $unchanged->getTitle());
        $this->assertSame($polyline, $unchanged->getPolyline());

        // Mit Kontingent geht derselbe Stand durch.
        $limiter->reset();
        $client->submit($form);
        $this->assertResponseRedirects('/aktivitaeten/routen/' . $route->getId());
        $saved = $this->reload($route);
        $this->assertInstanceOf(PlannedRoute::class, $saved);
        $this->assertSame($line, $saved->getPolyline());
        $this->assertSame('Feierabendrunde', $saved->getTitle());
    }

    public function testAFullAccountKeepsWhatWasDrawnAndCanStillEdit(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $line = RouteGeometry::encodePolyline($this->points(3));
        $connection = $this->manager()->getConnection();
        $connection->executeStatement(
            "INSERT INTO planned_route (title, polyline, distance, source, createdat, updatedat, user_id) SELECT 'voll', '', 1, 'test_full', '2020-01-01', '2020-01-01', :user FROM generate_series(1, :rows)",
            ['user' => $owner->getId(), 'rows' => PlannedRouteRepository::MAX_PER_ACCOUNT - 1],
        );

        try {
            foreach (['/neu' => false, '/' . $route->getId() . '/bearbeiten' => true] as $path => $saved) {
                $form = $client->request('GET', '/aktivitaeten/routen' . $path)->selectButton('Speichern')->form();
                $form['planned_route[polyline]'] = $line;
                $form['planned_route[waypoints]'] = '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "straight"}]';
                $form['planned_route[elevations]'] = '';
                $crawler = $client->submit($form);

                if ($saved) {
                    $this->assertResponseRedirects('/aktivitaeten/routen/' . $route->getId());

                    continue;
                }

                $this->assertStringContainsString(PlannedRouteRepository::MESSAGE_FULL, $this->editor($crawler)->text());
                $this->assertSame($line, $crawler->selectButton('Speichern')->form()['planned_route[polyline]']->getValue());
            }

            $path = sys_get_temp_dir() . '/planned-route-full-' . uniqid() . '.gpx';
            file_put_contents($path, RouteTestFiles::track(61));
            $form = $client->request('GET', '/aktivitaeten/routen/import')->selectButton('Importieren')->form();
            $file = $form->get('planned_route_import[file]');
            $this->assertInstanceOf(FileFormField::class, $file);
            $file->upload($path);
            $crawler = $client->submit($form);
            unlink($path);
            $this->assertStringContainsString(PlannedRouteRepository::MESSAGE_FULL, $crawler->filter('#planned-route-import form')->text());
        } finally {
            $connection->executeStatement("DELETE FROM planned_route WHERE source = 'test_full'");
        }
    }

    public function testForeignAndUnknownRoutesAreNotFound(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);
        $foreign = $this->route($this->otherUser(), 'Fremde Runde');
        $polyline = $foreign->getPolyline();

        foreach ([(int) $foreign->getId(), 999999999] as $id) {
            $client->request('GET', '/aktivitaeten/routen/' . $id . '/bearbeiten');
            $this->assertResponseStatusCodeSame(404);

            $client->request('POST', '/aktivitaeten/routen/' . $id . '/bearbeiten', [
                'planned_route' => ['polyline' => RouteGeometry::encodePolyline($this->points(3)), 'waypoints' => '[{"i": 0, "mode": "straight"}, {"i": 2, "mode": "straight"}]'],
            ]);
            $this->assertResponseStatusCodeSame(404);
        }

        // Zehn und mehr Ziffern passen nicht in die Spalte; die Route nimmt sie gar nicht erst an.
        foreach (['2147483648', '12345678901234567890'] as $number) {
            foreach (['GET', 'POST'] as $method) {
                $client->request($method, '/aktivitaeten/routen/' . $number . '/bearbeiten');
                $this->assertLessThan(500, $client->getResponse()->getStatusCode(), $method . ' ' . $number);
                $this->assertNotSame(200, $client->getResponse()->getStatusCode(), $method . ' ' . $number);
            }
        }

        $unchanged = $this->reload($foreign);
        $this->assertNotNull($unchanged);
        $this->assertSame('Fremde Runde', $unchanged->getTitle());
        $this->assertSame($polyline, $unchanged->getPolyline());
    }

    public function testTheSegmentEndpointChecksTokenAndRequestBeforeAnythingElse(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);
        $token = $this->segmentToken($client);

        $client->request('GET', self::SEGMENT_PATH);
        $this->assertNotSame(200, $client->getResponse()->getStatusCode(), 'Abschnitte gibt es nur per POST.');

        $this->segment($client, self::SEGMENT_BODY, null);
        $this->assertResponseStatusCodeSame(403);
        $this->assertPrivate($client);
        $this->assertSame('{}', $client->getResponse()->getContent());

        $this->segment($client, self::SEGMENT_BODY, 'falsch');
        $this->assertResponseStatusCodeSame(403);

        foreach ([
            '',
            'kaputt',
            '{"profile": "car-fast", "segments": [{"from": [53.25, 10.41], "to": [53.26, 10.42]}]}',
            '{"profile": "car-vario", "segments": [{"from": [53.25, 10.41], "to": [53.26, 10.42]}]}',
            '{"profile": "trekking", "segments": [{"from": [0, 0], "to": [53.26, 10.42]}]}',
            '{"profile": "trekking", "segments": [{"from": [53.25, 10.41], "to": [48.78, 9.18]}]}',
            '{"profile": "trekking", "segments": []}',
        ] as $body) {
            $this->segment($client, $body, $token);
            $this->assertResponseStatusCodeSame(400, $body);
            $this->assertPrivate($client);
            // Die Antwort wiederholt nichts aus der Anfrage.
            $this->assertSame('{}', $client->getResponse()->getContent(), $body);
        }

        // Ohne Routing-Dienst: 503; der Editor legt neue Abschnitte dann gerade an.
        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseStatusCodeSame(503);
        $this->assertPrivate($client);
        $this->assertSame('{}', $client->getResponse()->getContent());
    }

    public function testWithARoutingServiceTheEndpointAnswersEverySegmentInOrder(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $router = $this->fakeRouter();

        // Mit Dienst entstehen neue Abschnitte entlang von Wegen, und das Profil steht zur Wahl.
        $crawler = $client->request('GET', '/aktivitaeten/routen/neu');
        $this->assertSame('true', $this->editor($crawler)->attr('data-map--route-editor-routing-value'));
        $this->assertStringNotContainsString('d-none', (string) $this->editor($crawler)->filter('select[data-map--route-editor-target="profile"]')->ancestors()->first()->attr('class'));
        $token = (string) $this->editor($crawler)->attr('data-map--route-editor-csrf-value');

        $this->segment($client, (string) json_encode([
            'profile' => 'fastbike',
            'segments' => [
                ['from' => [53.25, 10.41], 'to' => [53.27, 10.43]],
                ['from' => [53.27, 10.43], 'to' => [53.27, 10.43]],
                ['from' => [53.27, 10.43], 'to' => [53.29, 10.45]],
            ],
        ]), $token);

        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $this->assertSame(['fastbike'], $router->profiles);
        // Ohne Angabe gilt die gewöhnliche Streckenführung.
        $this->assertSame([RoutingPreference::Balanced], $router->preferences);

        $segments = json_decode((string) $client->getResponse()->getContent(), true)['segments'];
        $this->assertCount(3, $segments);
        $this->assertNull($segments[1], 'Wo der Dienst keinen Weg findet, steht null.');
        $this->assertSame([[53.25, 10.41], [53.26, 10.42], [53.27, 10.43]], RouteGeometry::decodeCoordinates($segments[0]['polyline']));
        $this->assertEquals([10, 12, 14], $segments[0]['elevations']);
        $this->assertCount(3, (array) RouteGeometry::decodeCoordinates($segments[2]['polyline']));

        // Gezählt wird je Abschnitt: Ist das Kontingent leer, heißt es warten, nicht begradigen.
        $limiter = static::getContainer()->get('limiter.route_segment')->create('user-' . $owner->getId());
        $limiter->reset();
        $this->assertTrue($limiter->consume(119)->isAccepted());

        $this->segment($client, (string) json_encode([
            'profile' => 'trekking',
            'segments' => [
                ['from' => [53.25, 10.41], 'to' => [53.26, 10.42]],
                ['from' => [53.26, 10.42], 'to' => [53.27, 10.43]],
            ],
        ]), $token);

        $this->assertResponseStatusCodeSame(429);
        $this->assertPrivate($client);
        $this->assertGreaterThanOrEqual(1, (int) $client->getResponse()->headers->get('Retry-After'));
        $this->assertSame(['fastbike'], $router->profiles, 'Ohne Kontingent wird der Dienst nicht gefragt.');

        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseIsSuccessful();

        // Die Streckenführung reist neben dem Profil bis zum Dienst.
        $limiter->reset();
        $router->profiles = $router->preferences = [];
        $segment = ['from' => [53.25, 10.41], 'to' => [53.26, 10.42]];

        foreach (['balanced', 'shortest', 'comfortable', 'flat', 'hilly'] as $preference) {
            $this->segment($client, (string) json_encode(['profile' => 'gravel', 'preference' => $preference, 'segments' => [$segment]]), $token);
            $this->assertResponseIsSuccessful($preference);
        }

        $this->assertSame(RoutingPreference::cases(), $router->preferences);
        $this->assertSame(array_fill(0, 5, 'gravel'), $router->profiles);

        // Vier gewöhnliche Abschnitte und einer mit vier Kandidaten: acht Marken. (Der Eimer
        // füllt sich um eine Marke je Sekunde, deshalb etwas Luft.)
        $this->assertTrue($limiter->consume(112)->isAccepted());
        $this->assertFalse($limiter->consume(3)->isAccepted());

        // „Viele Höhenmeter“ kostet vier Marken je Abschnitt, weil der Dienst viermal rechnet.
        $limiter->reset();
        $this->assertTrue($limiter->consume(119)->isAccepted());
        $this->segment($client, (string) json_encode(['profile' => 'gravel', 'preference' => 'hilly', 'segments' => [$segment]]), $token);
        $this->assertResponseStatusCodeSame(429);
        $this->assertCount(5, $router->preferences, 'Ohne Kontingent wird der Dienst nicht gefragt.');
        // Für einen gewöhnlichen Abschnitt reicht der Rest.
        $this->segment($client, (string) json_encode(['profile' => 'gravel', 'preference' => 'flat', 'segments' => [$segment]]), $token);
        $this->assertResponseIsSuccessful();

        // Eine unbekannte Streckenführung und zwei Abschnitte mit „Viele Höhenmeter“ sind unbrauchbar.
        $limiter->reset();

        foreach ([
            ['profile' => 'gravel', 'preference' => 'scenic', 'segments' => [$segment]],
            ['profile' => 'gravel', 'preference' => 7, 'segments' => [$segment]],
            ['profile' => 'gravel', 'preference' => 'hilly', 'segments' => [$segment, $segment]],
        ] as $body) {
            $this->segment($client, (string) json_encode($body), $token);
            $this->assertResponseStatusCodeSame(400);
            $this->assertSame('{}', $client->getResponse()->getContent());
        }

        $this->assertCount(6, $router->preferences);
        $this->assertTrue($limiter->consume(120)->isAccepted(), 'Eine abgelehnte Anfrage verbraucht kein Kontingent.');

        // Fällt der Dienst als Ganzes aus, ist das dieselbe Antwort wie ohne Dienst.
        $limiter->reset();
        $router->broken = true;
        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseStatusCodeSame(503);
        $this->assertSame('{}', $client->getResponse()->getContent());
    }

    public function testOnlyOneCallPerAccountIsRoutedAtATime(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $router = $this->fakeRouter();
        $token = $this->segmentToken($client);

        /** @var LockFactory $lockFactory */
        $lockFactory = static::getContainer()->get('lock.factory');
        // Ein zweites Fenster des Editors, dessen Aufruf noch rechnet.
        $lock = $lockFactory->createLock(PlannedRouteSegmentController::LOCK_PREFIX . $owner->getId());
        $limiter = static::getContainer()->get('limiter.route_segment')->create('user-' . $owner->getId());
        $limiter->reset();

        try {
            $this->assertTrue($lock->acquire());

            $this->segment($client, self::SEGMENT_BODY, $token);

            // Warten und nachholen, wie beim leeren Kontingent.
            $this->assertResponseStatusCodeSame(429);
            $this->assertSame('1', $client->getResponse()->headers->get('Retry-After'));
            $this->assertPrivate($client);
            $this->assertSame('{}', $client->getResponse()->getContent());
            $this->assertSame([], $router->profiles, 'Solange für das Konto gerechnet wird, geht nichts an den Dienst.');
        } finally {
            $lock->release();
        }

        // Wer nur gewartet hat, hat kein Kontingent verbraucht.
        $this->assertTrue($limiter->consume(120)->isAccepted());
        $limiter->reset();

        // Die Anmeldung hat das Warten überstanden, und danach wird wieder gerechnet.
        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['trekking'], $router->profiles);

        // Die Sperre gilt je Konto: Rechnet ein anderes, wartet dieses nicht.
        $other = $lockFactory->createLock(PlannedRouteSegmentController::LOCK_PREFIX . ($owner->getId() + 1));

        try {
            $this->assertTrue($other->acquire());
            $this->segment($client, self::SEGMENT_BODY, $token);
            $this->assertResponseIsSuccessful();
        } finally {
            $other->release();
        }
    }

    public function testTheConfiguredRouterIsBRouterAndItsHttpClientKeepsNoLog(): void
    {
        static::createClient();
        $router = static::getContainer()->get(SegmentRouterInterface::class);

        $this->assertInstanceOf(BRouterClient::class, $router);
        // In der Testumgebung ist ROUTING_URL leer.
        $this->assertFalse($router->isAvailable());

        // Der gemeinsame `http_client` schreibt jede Adresse ins Log, und in der Adresse stehen
        // die Koordinaten. Der Client des Routings ist deshalb ein eigener, ohne Logger und
        // ohne die Aufzeichnung des Profilers.
        $http = (new \ReflectionProperty(BRouterClient::class, 'client'))->getValue($router);
        $this->assertNotSame(static::getContainer()->get('http_client'), $http);
        $this->assertStringStartsWith('Symfony\\Component\\HttpClient\\', $http::class);
        $this->assertStringNotContainsString('Traceable', $http::class);
        $this->assertNull((new \ReflectionProperty($http, 'logger'))->getValue($http));
    }

    public function testASegmentTheServiceFailedForIsToldApartFromOneWithoutAWay(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        static::getContainer()->get('limiter.route_segment')->create('user-' . $owner->getId())->reset();

        // Der Reihe nach: innerer Fehler, ein Weg, kein Weg.
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 500]),
            new MockResponse((string) json_encode([
                'type' => 'FeatureCollection',
                'features' => [['type' => 'Feature', 'geometry' => ['type' => 'LineString', 'coordinates' => [[10.42, 53.26, 12], [10.43, 53.27, 14]]]]],
            ])),
            new MockResponse("target island detected for section 0\n", ['http_code' => 400]),
        ]);
        static::getContainer()->set(SegmentRouterInterface::class, new BRouterClient($http, new NullLogger(), 'http://127.0.0.1:17777'));

        $this->segment($client, (string) json_encode([
            'profile' => 'trekking',
            'segments' => [
                ['from' => [53.25, 10.41], 'to' => [53.26, 10.42]],
                ['from' => [53.26, 10.42], 'to' => [53.27, 10.43]],
                ['from' => [53.27, 10.43], 'to' => [53.28, 10.44]],
            ],
        ]), $this->segmentToken($client));

        $this->assertResponseIsSuccessful();
        $segments = json_decode((string) $client->getResponse()->getContent(), true)['segments'];
        // Ausgefallen: Der Editor versucht es noch einmal. Ohne Weg: null, und er lässt es.
        $this->assertSame(['failed' => true], $segments[0]);
        $this->assertArrayHasKey('polyline', $segments[1]);
        $this->assertNull($segments[2]);
    }

    public function testASegmentThatRanOutOfTimeIsMarkedAsSuch(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        static::getContainer()->get('limiter.route_segment')->create('user-' . $owner->getId())->reset();

        // Der Reihe nach: erst ein Aufruf mit zwei Abschnitten, dann einer mit einem.
        $timeout = static fn (): MockResponse => new MockResponse("operation timeout after 10 seconds\n", ['http_code' => 400]);
        $http = new MockHttpClient([
            $timeout(),
            new MockResponse((string) json_encode([
                'type' => 'FeatureCollection',
                'features' => [['type' => 'Feature', 'geometry' => ['type' => 'LineString', 'coordinates' => [[10.42, 53.26, 12], [10.43, 53.27, 14]]]]],
            ])),
            $timeout(),
        ]);
        static::getContainer()->set(SegmentRouterInterface::class, new BRouterClient($http, new NullLogger(), 'http://127.0.0.1:17777'));
        $token = $this->segmentToken($client);

        $this->segment($client, (string) json_encode([
            'profile' => 'trekking',
            'segments' => [
                ['from' => [53.25, 10.41], 'to' => [53.26, 10.42]],
                ['from' => [53.26, 10.42], 'to' => [53.27, 10.43]],
            ],
        ]), $token);

        $this->assertResponseIsSuccessful();
        $segments = json_decode((string) $client->getResponse()->getContent(), true)['segments'];
        // Vom Dienst abgebrochen: Der Editor fragt dafür nicht von selbst erneut.
        $this->assertSame(['failed' => true, 'timeout' => true], $segments[0]);
        $this->assertArrayHasKey('polyline', $segments[1]);

        // Auch wenn es dem einzigen Abschnitt so geht, hat der Dienst geantwortet: kein 503.
        $this->segment($client, self::SEGMENT_BODY, $token);

        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $this->assertSame(['segments' => [['failed' => true, 'timeout' => true]]], json_decode((string) $client->getResponse()->getContent(), true));
        $this->assertSame(3, $http->getRequestsCount());
    }

    public function testTheSecondAttemptForMountainbikeCostsNoExtraToken(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->grant($client, self::OWNER_EMAIL);

        // Der Reihe nach: kein Weg, dann — mit Treppen — ein Weg.
        $urls = [];
        $responses = [
            new MockResponse("no track found at pass=0\n", ['http_code' => 400]),
            new MockResponse((string) json_encode([
                'type' => 'FeatureCollection',
                'features' => [['type' => 'Feature', 'geometry' => ['type' => 'LineString', 'coordinates' => [[10.41, 53.25, 12], [10.42, 53.26, 14]]]]],
            ])),
        ];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$urls, $responses): MockResponse {
            $urls[] = $url;

            return $responses[count($urls) - 1];
        });
        static::getContainer()->set(SegmentRouterInterface::class, new BRouterClient($http, new NullLogger(), 'http://127.0.0.1:17777'));
        $token = $this->segmentToken($client);

        $limiter = static::getContainer()->get('limiter.route_segment')->create('user-' . $owner->getId());
        $limiter->reset();

        $this->segment($client, '{"profile": "mtb", "segments": [{"from": [53.25, 10.41], "to": [53.26, 10.42]}]}', $token);

        $this->assertResponseIsSuccessful();
        $segments = json_decode((string) $client->getResponse()->getContent(), true)['segments'];
        $this->assertCount(1, $segments);
        $this->assertArrayHasKey('polyline', $segments[0]);

        $this->assertCount(2, $urls);
        $this->assertStringNotContainsString('allow_steps', $urls[0]);
        $this->assertStringEndsWith('&profile:allow_steps=1', $urls[1]);

        // Zwei Rechnungen am Dienst, eine Marke. (Der Eimer füllt sich um eine Marke je
        // Sekunde, deshalb etwas Luft.)
        $this->assertTrue($limiter->consume(116)->isAccepted());
        $this->assertFalse($limiter->consume(5)->isAccepted());
    }

    public function testBehindTheEndpointBRouterAnswersAreTurnedIntoSegments(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->grant($client, self::OWNER_EMAIL);

        $urls = [];
        // Was der Dienst als Nächstes antwortet; ist nichts vorgemerkt, ein innerer Fehler.
        $answers = new \SplQueue();
        $http = new MockHttpClient(static function (string $method, string $url) use (&$urls, $answers): MockResponse {
            $urls[] = $url;

            $answer = $answers->isEmpty() ? null : $answers->dequeue();

            return $answer instanceof MockResponse ? $answer : new MockResponse('', ['http_code' => 500]);
        });
        static::getContainer()->set(SegmentRouterInterface::class, new BRouterClient($http, new NullLogger(), 'http://127.0.0.1:17777'));
        $token = $this->segmentToken($client);

        $line = static fn (array $coordinates): MockResponse => new MockResponse((string) json_encode([
            'type' => 'FeatureCollection',
            'features' => [['type' => 'Feature', 'properties' => ['track-length' => '1312'], 'geometry' => ['type' => 'LineString', 'coordinates' => $coordinates]]],
        ]));

        // Ein Weg mit Höhen, einmal kein Weg (BRouter: 400 mit Text), ein Abschnitt ohne Länge.
        $answers->enqueue($line([[10.41, 53.25, 12.25], [10.413, 53.256, 17.5], [10.42, 53.26, 21]]));
        $answers->enqueue(new MockResponse("to-position not mapped in existing datafile\n", ['http_code' => 400]));
        $this->segment($client, (string) json_encode([
            'profile' => 'gravel',
            'segments' => [
                ['from' => [53.25, 10.41], 'to' => [53.26, 10.42]],
                ['from' => [53.26, 10.42], 'to' => [53.27, 10.43]],
                ['from' => [53.27, 10.43], 'to' => [53.27, 10.43]],
            ],
        ]), $token);

        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $segments = json_decode((string) $client->getResponse()->getContent(), true)['segments'];
        $this->assertCount(3, $segments);
        $this->assertSame([[53.25, 10.41], [53.256, 10.413], [53.26, 10.42]], RouteGeometry::decodeCoordinates($segments[0]['polyline']));
        $this->assertEquals([12.3, 17.5, 21.0], $segments[0]['elevations']);
        $this->assertNull($segments[1]);
        $this->assertNull($segments[2]);

        // Gefragt wird in der Form von BRouter: Länge vor Breite, das gewählte Profil, GeoJSON.
        $this->assertCount(2, $urls, 'Ein Abschnitt ohne Länge geht gar nicht erst hinaus.');
        parse_str((string) parse_url($urls[0], \PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('http://127.0.0.1:17777/brouter?', $urls[0]);
        $this->assertSame(['lonlats' => '10.410000,53.250000|10.420000,53.260000', 'profile' => 'gravel', 'alternativeidx' => '0', 'format' => 'geojson'], $query);

        // Fällt der Dienst aus (hier: innerer Fehler), heißt das 503 und nichts sonst.
        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseStatusCodeSame(503);
        $this->assertPrivate($client);
        $this->assertSame('{}', $client->getResponse()->getContent());
        $this->assertCount(3, $urls);

        // Die Streckenführung steht als Parameter des Profils in der Adresse, mit wörtlichem Doppelpunkt.
        $answers->enqueue($line([[10.41, 53.25], [10.42, 53.26]]));
        $this->segment($client, '{"profile": "mtb", "preference": "flat", "segments": [{"from": [53.25, 10.41], "to": [53.26, 10.42]}]}', $token);
        $this->assertResponseIsSuccessful();
        $this->assertStringEndsWith('&profile=mtb&alternativeidx=0&format=geojson&profile:uphillcost=200&profile:downhillcost=200', $urls[3]);
        $this->assertStringNotContainsStringIgnoringCase('%3A', $urls[3]);

        // „Viele Höhenmeter“ fragt vier Kandidaten und gibt den mit dem größten Anstieg zurück.
        foreach ([[10, 20, 10], [10, 80, 10], [10, 40, 10], [10, 60, 10]] as $alternative => [$from, $top, $to]) {
            $answers->enqueue($line([[10.41, 53.25, $from], [10.415 + $alternative / 10000, 53.255, $top], [10.42, 53.26, $to]]));
        }

        $this->segment($client, '{"profile": "trekking", "preference": "hilly", "segments": [{"from": [53.25, 10.41], "to": [53.26, 10.42]}]}', $token);
        $this->assertResponseIsSuccessful();
        $segments = json_decode((string) $client->getResponse()->getContent(), true)['segments'];
        $this->assertEquals([10, 80, 10], $segments[0]['elevations']);
        $this->assertSame([53.255, 10.4151], RouteGeometry::decodeCoordinates($segments[0]['polyline'])[1]);
        $this->assertSame(['0', '1', '2', '3'], array_map(static function (string $url): string {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

            return $query['alternativeidx'];
        }, array_slice($urls, 4)));
        $urls = array_slice($urls, 0, 3);

        // Unbrauchbares in der Antwort ebenso.
        $answers->enqueue(new MockResponse('{"features": [{"geometry": {"type": "LineString", "coordinates": [[0, 0], [10.42, 53.26]]}}]}'));
        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseStatusCodeSame(503);
        $this->assertSame('{}', $client->getResponse()->getContent());
        $this->assertCount(4, $urls);

        // Die Drossel greift vor dem Dienst: Ohne Kontingent geht keine Anfrage hinaus.
        $limiter = static::getContainer()->get('limiter.route_segment')->create('user-' . $owner->getId());
        $limiter->reset();
        $this->assertTrue($limiter->consume(120)->isAccepted());
        $answers->enqueue($line([[10.41, 53.25], [10.42, 53.26]]));
        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseStatusCodeSame(429);
        $this->assertGreaterThanOrEqual(1, (int) $client->getResponse()->headers->get('Retry-After'));
        $this->assertCount(4, $urls);

        // Mit Kontingent kommt die wartende Antwort an; ohne Höhen bleibt die Liste leer.
        $limiter->reset();
        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseIsSuccessful();
        $segments = json_decode((string) $client->getResponse()->getContent(), true)['segments'];
        $this->assertSame([[53.25, 10.41], [53.26, 10.42]], RouteGeometry::decodeCoordinates($segments[0]['polyline']));
        $this->assertNull($segments[0]['elevations']);
        $this->assertCount(5, $urls);
    }

    public function testASessionThatEndsWhileRoutingDoesNotComeBack(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->grant($client, self::OWNER_EMAIL);
        $router = $this->fakeRouter();
        $token = $this->segmentToken($client);

        // Während gerechnet wird, ist die Sitzung freigegeben. Bleibt sie dieselbe, ist
        // das Konto danach weiter angemeldet.
        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseIsSuccessful();
        $client->request('GET', '/aktivitaeten/routen');
        $this->assertResponseIsSuccessful();

        // Endet die Sitzung in dieser Zeit (Abmelden in einem zweiten Fenster), darf die
        // Antwort die Anmeldung nicht in eine neue Sitzung zurückschreiben. Der Dienst
        // spielt hier das zweite Fenster: Er verwirft die Sitzung, während er rechnet.
        $router->during = static function (): void {
            static::getContainer()->get('request_stack')->getSession()->invalidate();
        };
        $this->segment($client, self::SEGMENT_BODY, $token);
        $this->assertResponseStatusCodeSame(403);
        $this->assertPrivate($client);
        $this->assertSame('{}', $client->getResponse()->getContent());

        $router->during = null;
        $client->request('GET', '/aktivitaeten/routen');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testEditorAndViewLoadTheOwnHeatmapNewestYearFirst(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $route = $this->route($owner, 'Feierabendrunde');
        $id = (int) $route->getId();

        // Ohne Aktivitäten gibt es nichts zu laden.
        $this->assertSame([], $this->heatUrls($client->request('GET', '/aktivitaeten/routen/' . $id)->filter('[data-controller="map--planned-route-map"]'), 'data-map--planned-route-map-heat-urls-value'));

        $this->activity($owner, '2024-05-03 16:00:00');
        $this->activity($owner, '2026-05-04 10:00:00');
        $this->activity($this->otherUser(), '2019-05-05 10:00:00');
        $expected = ['/aktivitaeten/heatmap/2026', '/aktivitaeten/heatmap/2025', '/aktivitaeten/heatmap/2024'];

        $map = $client->request('GET', '/aktivitaeten/routen/' . $id)->filter('[data-controller="map--planned-route-map"]');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $map);
        $this->assertSame($route->getPolyline(), $map->attr('data-map--planned-route-map-polyline-value'));
        $this->assertSame($expected, $this->heatUrls($map, 'data-map--planned-route-map-heat-urls-value'));

        foreach (['/aktivitaeten/routen/neu', '/aktivitaeten/routen/' . $id . '/bearbeiten'] as $path) {
            $this->assertSame($expected, $this->heatUrls($this->editor($client->request('GET', $path)), 'data-map--route-editor-heat-urls-value'), $path);
        }

        // Die Adressen liefern, was die Heatmap der Aktivitäten liefert — nur die eigenen.
        $client->request('GET', '/aktivitaeten/heatmap/2026');
        $this->assertResponseIsSuccessful();
        $client->request('GET', '/aktivitaeten/heatmap/2019');
        $this->assertSame([], json_decode((string) $client->getResponse()->getContent(), true)['tracks'] ?? null);
    }

    /**
     * @return list<string>
     */
    private function heatUrls(Crawler $element, string $attribute): array
    {
        $this->assertCount(1, $element);

        return json_decode((string) $element->attr($attribute), true);
    }

    private function editor(Crawler $crawler): Crawler
    {
        $editor = $crawler->filter('#planned-route-editor[data-controller="map--route-editor"]');
        $this->assertCount(1, $editor);

        return $editor;
    }

    private function segmentToken(KernelBrowser $client): string
    {
        return (string) $this->editor($client->request('GET', '/aktivitaeten/routen/neu'))->attr('data-map--route-editor-csrf-value');
    }

    private function segment(KernelBrowser $client, string $body, ?string $token): void
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if (null !== $token) {
            $server['HTTP_X_CSRF_TOKEN'] = $token;
        }

        $client->request('POST', self::SEGMENT_PATH, server: $server, content: $body);
    }

    /**
     * Ein Routing-Dienst, der jeden Abschnitt über seine Mitte führt und keinen Weg
     * findet, wo Anfang und Ende zusammenfallen.
     */
    private function fakeRouter(): object
    {
        $router = new class implements SegmentRouterInterface {
            /** @var list<string> */
            public array $profiles = [];
            /** @var list<RoutingPreference> */
            public array $preferences = [];
            public bool $broken = false;
            public ?\Closure $during = null;

            public function isAvailable(): bool
            {
                return true;
            }

            public function route(string $profile, array $segments, RoutingPreference $preference = RoutingPreference::DEFAULT): array
            {
                if ($this->broken) {
                    throw new SegmentRoutingException('Der Dienst antwortet nicht.');
                }

                $this->profiles[] = $profile;
                $this->preferences[] = $preference;

                if (null !== $this->during) {
                    ($this->during)();
                }

                return array_map(static function (SegmentRequest $segment): ?RoutedSegment {
                    if ($segment->from->latitude === $segment->to->latitude && $segment->from->longitude === $segment->to->longitude) {
                        return null;
                    }

                    return new RoutedSegment([
                        new RoutePoint($segment->from->latitude, $segment->from->longitude, 10.0),
                        new RoutePoint(($segment->from->latitude + $segment->to->latitude) / 2, ($segment->from->longitude + $segment->to->longitude) / 2, 12.0),
                        new RoutePoint($segment->to->latitude, $segment->to->longitude, 14.0),
                    ]);
                }, $segments);
            }
        };

        static::getContainer()->set(SegmentRouterInterface::class, $router);

        return $router;
    }

    private function assertPrivate(KernelBrowser $client): void
    {
        $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    private function created(KernelBrowser $client): PlannedRoute
    {
        $this->assertResponseStatusCodeSame(302);
        $this->assertPrivate($client);
        $location = (string) $client->getResponse()->headers->get('Location');
        $this->assertMatchesRegularExpression('#^/aktivitaeten/routen/\d+$#', $location);

        $id = (int) substr($location, strlen('/aktivitaeten/routen/'));
        $this->createdIds[] = $id;

        $this->manager()->clear();
        $route = $this->manager()->getRepository(PlannedRoute::class)->find($id);
        $this->assertInstanceOf(PlannedRoute::class, $route);

        return $route;
    }

    /**
     * Nach Norden ab Lüneburg, je Punkt ein Tausendstel Grad (rund 111 m) und zehn Meter höher.
     *
     * @return list<RoutePoint>
     */
    private function points(int $count): array
    {
        $points = [];

        for ($i = 0; $i < $count; ++$i) {
            $points[] = new RoutePoint(round(53.25 + $i / 1000, 5), 10.41, 20.0 + 10 * $i);
        }

        return $points;
    }

    /**
     * Rund 5 km geradeaus mit 60 m Anstieg, importiert und deshalb ohne Stützpunkte.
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

    private function activity(User $user, string $start): Activity
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'activity_');
        file_put_contents($file, ActivityTestFiles::gpx($start));

        $result = static::getContainer()->get(ActivityImporter::class)->import($user, $file, 'fahrt.gpx', new ActivityMetadata(self::SOURCE, null, 'Fahrt', 'Ride'));
        unlink($file);

        $this->assertNotNull($result->activity, (string) $result->reason);
        $this->manager()->flush();

        return $result->activity;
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

        // Die Begrenzer zählen je Konto und überdauern den Testlauf (var/cache/test).
        $this->limitedUserIds[] = (int) $user->getId();
        $this->resetLimiters((int) $user->getId());

        $client->loginUser($user, 'user');

        return $user;
    }

    private function resetLimiters(int $userId): void
    {
        foreach (['upload', 'track_edit', 'route_segment'] as $limiter) {
            static::getContainer()->get('limiter.' . $limiter)->create('user-' . $userId)->reset();
        }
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
