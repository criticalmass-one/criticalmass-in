<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\PlaceSuggest\PhotonPlaceSuggester;
use App\Criticalmass\PlaceSuggest\PlaceQuery;
use App\Criticalmass\PlaceSuggest\PlaceSuggesterInterface;
use App\Criticalmass\PlaceSuggest\PlaceSuggestException;
use App\Criticalmass\PlaceSuggest\PlaceSuggestion;
use App\Criticalmass\PlannedRoute\Routing\BRouterClient;
use App\Criticalmass\PlannedRoute\Routing\SegmentRouterInterface;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Ortsvorschläge im Suchfeld des Routeneditors: der Endpunkt und was die Editor-Seite dem
 * Browser dafür mitgibt. Was das Feld im Browser tut, prüft kein Test hier.
 */
class PlannedRoutePlaceControllerTest extends AbstractControllerTestCase
{
    private const string OWNER_EMAIL = 'testuser@criticalmass.in';
    private const string PLACES_PATH = '/aktivitaeten/routen/orte';
    private const string BODY = '{"q": "Goslar", "lat": 51.906123, "lon": 10.428765}';

    /** @var array<int, array<string>> Rollen vor dem Test, je Konto */
    private array $originalRoles = [];

    protected function tearDown(): void
    {
        $manager = $this->manager();
        $manager->clear();

        foreach ($this->originalRoles as $id => $roles) {
            $manager->find(User::class, $id)?->setRoles($roles);
            static::getContainer()->get('limiter.place_suggest')->create('user-' . $id)->reset();
        }

        $manager->flush();

        parent::tearDown();
    }

    public function testGuestsAndAccountsWithoutTheRoleGetNoPlaces(): void
    {
        $client = static::createClient();

        $this->ask($client, self::BODY, 'egal');
        $this->assertResponseRedirects();

        // Ein Konto ohne die Rolle: dieselbe Absage wie überall unter /aktivitaeten.
        $this->loginAs($client, 'cyclist@criticalmass.in');
        $this->ask($client, self::BODY, 'egal');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testWithoutAServiceTheFieldSearchesOnlyOnEnterAndButton(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);

        // In der Testumgebung ist PLACE_SUGGEST_URL leer.
        $crawler = $client->request('GET', '/aktivitaeten/routen/neu');
        $this->assertResponseIsSuccessful();

        $search = $crawler->filter('#planned-route-editor .route-editor__search');
        $this->assertCount(1, $search);
        $this->assertSame('geocoding', $search->attr('data-controller'));
        $this->assertNull($search->attr('data-place-suggest-url-value'));
        $this->assertCount(0, $crawler->filter('[data-place-suggest-target]'));
        $this->assertCount(0, $crawler->filter('[role="listbox"]'));

        $input = $search->filter('input[type="search"]');
        $this->assertCount(1, $input);
        $this->assertSame('keydown.enter->geocoding#search', $input->attr('data-action'));
        $this->assertSame('click->geocoding#search', $search->filter('button')->attr('data-action'));

    }

    public function testWithAServiceTheEditorCarriesListEndpointAndToken(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->grant($client, self::OWNER_EMAIL);
        $this->fakeSuggester();

        $crawler = $client->request('GET', '/aktivitaeten/routen/neu');
        $this->assertResponseIsSuccessful();

        $search = $crawler->filter('#planned-route-editor .route-editor__search');
        $this->assertCount(1, $search);
        // Die Suche auf Enter und Knopf bleibt daneben bestehen.
        $this->assertSame('geocoding place-suggest', $search->attr('data-controller'));
        $this->assertSame(self::PLACES_PATH, $search->attr('data-place-suggest-url-value'));
        $this->assertNotSame('', (string) $search->attr('data-place-suggest-csrf-value'));

        $input = $search->filter('input[data-place-suggest-target="input"]');
        $this->assertCount(1, $input);
        $this->assertSame('planned_route[search]', $input->attr('name'));
        $this->assertSame('search', $input->attr('type'));
        $this->assertSame('off', $input->attr('autocomplete'));
        $this->assertSame($search->attr('data-geocoding-query-selector-value'), '#' . $input->attr('id'));
        // Die Reihenfolge zählt: Erst die Vorschläge, dann die Suche — so kann Enter auf einem
        // markierten Eintrag die Suche aufhalten.
        $this->assertSame('input->place-suggest#input keydown->place-suggest#key keydown.enter->geocoding#search', $input->attr('data-action'));
        $this->assertSame('click->place-suggest#dismiss click->geocoding#search', $search->filter('button')->attr('data-action'));

        $list = $search->filter('ul[data-place-suggest-target="list"]');
        $this->assertCount(1, $list);
        $this->assertSame('listbox', $list->attr('role'));
        $this->assertNotNull($list->attr('hidden'));
        $this->assertSame('Orte', $list->attr('aria-label'));
        $this->assertCount(0, $list->children());
        $this->assertSame('mousedown->place-suggest#hold mousemove->place-suggest#hover mouseleave->place-suggest#leave click->place-suggest#pick', $list->attr('data-action'));

        // Kein Wort der Erklärung: Im Kasten steht neben dem Feld nur der Knopf.
        $this->assertSame('Ort', trim($search->text()));
    }

    public function testTheEndpointChecksTokenAndRequestBeforeAskingAnyone(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->grant($client, self::OWNER_EMAIL);
        $suggester = $this->fakeSuggester();
        $token = $this->token($client);

        $client->request('GET', self::PLACES_PATH . '?q=Goslar');
        $this->assertNotSame(200, $client->getResponse()->getStatusCode(), 'Vorschläge gibt es nur per POST: Der Suchbegriff stünde sonst im Zugriffslog.');

        $this->ask($client, self::BODY, null);
        $this->assertResponseStatusCodeSame(403);
        $this->assertPrivate($client);
        $this->assertSame('{}', $client->getResponse()->getContent());

        $this->ask($client, self::BODY, 'falsch');
        $this->assertResponseStatusCodeSame(403);

        foreach ([
            '',
            'kaputt',
            '[]',
            '{"q": "Go"}',
            '{"q": "' . str_repeat('a', 101) . '"}',
            '{"q": 5}',
            '{"q": "Goslar", "lat": 51.9}',
            '{"q": "Goslar", "lat": 151.9, "lon": 10.4}',
            '{"q": "Goslar", "lat": "51.9", "lon": "10.4"}',
        ] as $body) {
            $this->ask($client, $body, $token);
            $this->assertResponseStatusCodeSame(400, $body);
            $this->assertPrivate($client);
            // Die Antwort wiederholt nichts aus der Anfrage.
            $this->assertSame('{}', $client->getResponse()->getContent(), $body);
        }

        $this->assertSame([], $suggester->queries);
    }

    public function testPlacesComeBackInANarrowFormat(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->grant($client, self::OWNER_EMAIL);
        $suggester = $this->fakeSuggester();
        $token = $this->token($client);

        $this->ask($client, self::BODY, $token);

        $this->assertResponseIsSuccessful();
        $this->assertPrivate($client);
        $this->assertSame('application/json', $client->getResponse()->headers->get('Content-Type'));
        $this->assertSame(['places' => [
            ['label' => 'Goslar', 'detail' => 'Landkreis Goslar, Deutschland', 'lat' => 51.905994, 'lon' => 10.426628, 'bounds' => [51.843985, 52.005995, 10.3159, 10.65119]],
            ['label' => 'Goslar <b>', 'detail' => '', 'lat' => 51.911729, 'lon' => 10.420725],
        ]], json_decode((string) $client->getResponse()->getContent(), true, 8, \JSON_THROW_ON_ERROR));
        // Spitze Klammern stehen in der Antwort nie wörtlich.
        $this->assertStringNotContainsString('<', (string) $client->getResponse()->getContent());

        // Der Dienst bekommt den geprüften Text und die gerundete Mitte.
        $this->assertCount(1, $suggester->queries);
        $this->assertSame('Goslar', $suggester->queries[0]->text);
        $this->assertSame(51.91, $suggester->queries[0]->latitude);
        $this->assertSame(10.43, $suggester->queries[0]->longitude);

        // Ohne Treffer: eine leere Liste, kein Fehler.
        $suggester->places = [];
        $this->ask($client, '{"q": "xqzxqz"}', $token);
        $this->assertResponseIsSuccessful();
        $this->assertSame('{"places":[]}', $client->getResponse()->getContent());

        // Mehr als fünf werden es nie, was der Dienst auch liefert.
        $suggester->places = array_map(static fn (int $i): PlaceSuggestion => new PlaceSuggestion('Ort ' . $i, '', 51.0 + $i / 100, 10.0), range(1, 9));
        $this->ask($client, self::BODY, $token);
        $this->assertCount(PlaceSuggesterInterface::MAX_PLACES, json_decode((string) $client->getResponse()->getContent(), true)['places']);
    }

    public function testAnOutageIsAnswered503AndTheThrottle429(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $suggester = $this->fakeSuggester();
        $token = $this->token($client);

        $suggester->broken = true;
        $this->ask($client, self::BODY, $token);
        $this->assertResponseStatusCodeSame(503);
        $this->assertPrivate($client);
        $this->assertSame('{}', $client->getResponse()->getContent());
        $suggester->broken = false;

        // Ohne Dienst ebenso, und gefragt wird er dann gar nicht.
        $suggester->available = false;
        $asked = count($suggester->queries);
        $this->ask($client, self::BODY, $token);
        $this->assertResponseStatusCodeSame(503);
        $this->assertSame('{}', $client->getResponse()->getContent());
        $this->assertCount($asked, $suggester->queries);
        $suggester->available = true;

        // Ein Eimer von 60: Wer tippt, kommt damit aus.
        $limiter = static::getContainer()->get('limiter.place_suggest')->create('user-' . $owner->getId());
        $limiter->reset();
        $this->assertTrue($limiter->consume(59)->isAccepted());

        $this->ask($client, self::BODY, $token);
        $this->assertResponseIsSuccessful();

        $asked = count($suggester->queries);
        $this->ask($client, self::BODY, $token);
        $this->assertResponseStatusCodeSame(429);
        $this->assertPrivate($client);
        $this->assertSame('{}', $client->getResponse()->getContent());
        $this->assertGreaterThanOrEqual(1, (int) $client->getResponse()->headers->get('Retry-After'));
        $this->assertCount($asked, $suggester->queries, 'Über dem Kontingent wird der Dienst nicht gefragt.');

        // Eine unbrauchbare Anfrage verbraucht nichts.
        $limiter->reset();
        $this->ask($client, '{"q": "Go"}', $token);
        $this->assertResponseStatusCodeSame(400);
        $this->assertTrue($limiter->consume(60)->isAccepted());
        $limiter->reset();
    }

    public function testTheSessionIsFreeWhileTheServiceIsAsked(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->grant($client, self::OWNER_EMAIL);
        $suggester = $this->fakeSuggester();
        $token = $this->token($client);

        // Sonst reihten sich die Anfragen eines Kontos an der Sitzungsdatei hintereinander,
        // auch die im Browser längst abgebrochenen.
        $started = [];
        $suggester->during = static function () use (&$started): void {
            $started[] = static::getContainer()->get('request_stack')->getSession()->isStarted();
        };
        $this->ask($client, self::BODY, $token);
        $this->assertResponseIsSuccessful();
        $this->assertSame([false], $started);

        // Auch bei einem Ausfall bleibt das Konto angemeldet.
        $suggester->broken = true;
        $this->ask($client, self::BODY, $token);
        $this->assertResponseStatusCodeSame(503);
        $this->assertSame([false, false], $started);
        $suggester->broken = false;
        $client->request('GET', '/aktivitaeten/routen');
        $this->assertResponseIsSuccessful();
    }

    public function testASessionThatEndsWhileAskingDoesNotComeBack(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->grant($client, self::OWNER_EMAIL);
        $suggester = $this->fakeSuggester();
        $token = $this->token($client);

        // Endet die Sitzung, während der Dienst gefragt wird (Abmelden in einem zweiten
        // Fenster), darf die Antwort die Anmeldung nicht in eine neue Sitzung zurückschreiben.
        $suggester->during = static function (): void {
            static::getContainer()->get('request_stack')->getSession()->invalidate();
        };
        $this->ask($client, self::BODY, $token);
        $this->assertResponseStatusCodeSame(403);
        $this->assertPrivate($client);
        $this->assertSame('{}', $client->getResponse()->getContent());

        $suggester->during = null;
        $client->request('GET', '/aktivitaeten/routen');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testTheConfiguredServiceIsPhotonAndItsHttpClientKeepsNoLog(): void
    {
        static::createClient();
        $suggester = static::getContainer()->get(PlaceSuggesterInterface::class);

        $this->assertInstanceOf(PhotonPlaceSuggester::class, $suggester);
        $this->assertFalse($suggester->isAvailable());

        // In der Adresse steht der Suchbegriff: derselbe Client ohne Logger wie beim Routing.
        $http = (new \ReflectionProperty(PhotonPlaceSuggester::class, 'client'))->getValue($suggester);
        $router = static::getContainer()->get(SegmentRouterInterface::class);
        $this->assertSame((new \ReflectionProperty(BRouterClient::class, 'client'))->getValue($router), $http);
        $this->assertNotSame(static::getContainer()->get('http_client'), $http);
        $this->assertStringNotContainsString('Traceable', $http::class);
        $this->assertNull((new \ReflectionProperty($http, 'logger'))->getValue($http));

        $this->assertSame(
            static::getContainer()->get('cache.place_suggest'),
            (new \ReflectionProperty(PhotonPlaceSuggester::class, 'cache'))->getValue($suggester),
        );
    }

    public function testBehindTheEndpointPhotonAnswersAreTurnedIntoPlaces(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->grant($client, self::OWNER_EMAIL);

        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse((string) file_get_contents(__DIR__ . '/../Criticalmass/PlaceSuggest/Fixtures/photon-goslar.json'));
        });
        static::getContainer()->set(PlaceSuggesterInterface::class, new PhotonPlaceSuggester($http, new NullLogger(), new ArrayAdapter(), 'https://photon.example/api/', 'geheim'));
        $token = $this->token($client);

        $this->ask($client, self::BODY, $token);
        $this->assertResponseIsSuccessful();

        $places = json_decode((string) $client->getResponse()->getContent(), true, 8, \JSON_THROW_ON_ERROR)['places'];
        $this->assertCount(3, $places);
        $this->assertSame(['label' => 'Goslar', 'detail' => 'Landkreis Goslar, Deutschland', 'lat' => 51.905994, 'lon' => 10.426628, 'bounds' => [51.843985, 52.005995, 10.3159, 10.65119]], $places[0]);

        $this->assertCount(1, $urls);
        $this->assertStringContainsString('lat=51.91&lon=10.43', $urls[0]);

        // Dieselbe Frage noch einmal: aus dem Zwischenspeicher.
        $this->ask($client, '{"q": "goslar", "lat": 51.9099, "lon": 10.4312}', $token);
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $urls);
    }

    /**
     * Ein Dienst, der immer dieselben zwei Orte kennt und sich merkt, was er gefragt wurde.
     */
    private function fakeSuggester(): object
    {
        $suggester = new class implements PlaceSuggesterInterface {
            /** @var list<PlaceQuery> */
            public array $queries = [];
            /** @var list<PlaceSuggestion> */
            public array $places = [];
            public bool $broken = false;
            public bool $available = true;
            public ?\Closure $during = null;

            public function isAvailable(): bool
            {
                return $this->available;
            }

            public function suggest(PlaceQuery $query): array
            {
                $this->queries[] = $query;

                if (null !== $this->during) {
                    ($this->during)();
                }

                if ($this->broken) {
                    throw new PlaceSuggestException();
                }

                return $this->places;
            }
        };

        $suggester->places = [
            new PlaceSuggestion('Goslar', 'Landkreis Goslar, Deutschland', 51.905994, 10.426628, [51.843985, 52.005995, 10.3159, 10.65119]),
            new PlaceSuggestion('Goslar <b>', '', 51.911729, 10.420725),
        ];

        static::getContainer()->set(PlaceSuggesterInterface::class, $suggester);

        return $suggester;
    }

    private function token(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/aktivitaeten/routen/neu');
        $search = $crawler->filter('.route-editor__search');
        $this->assertCount(1, $search);

        return (string) $search->attr('data-place-suggest-csrf-value');
    }

    private function ask(KernelBrowser $client, string $body, ?string $token): void
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if (null !== $token) {
            $server['HTTP_X_CSRF_TOKEN'] = $token;
        }

        $client->request('POST', self::PLACES_PATH, server: $server, content: $body);
    }

    private function assertPrivate(KernelBrowser $client): void
    {
        $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    private function grant(KernelBrowser $client, string $email): User
    {
        $user = $this->getUser($email);
        $this->originalRoles[(int) $user->getId()] ??= array_values(array_diff($user->getRoles(), ['ROLE_ACTIVITIES']));
        $user->setRoles(array_values(array_unique([...$user->getRoles(), 'ROLE_ACTIVITIES'])));
        $this->manager()->flush();

        // Der Begrenzer zählt je Konto und überdauert den Testlauf (var/cache/test).
        static::getContainer()->get('limiter.place_suggest')->create('user-' . $user->getId())->reset();

        $client->loginUser($user, 'user');

        return $user;
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
