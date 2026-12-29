<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use App\Entity\Photo;
use App\Entity\RideRoute;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Tests\Controller\Photo\Double\FakePhotoStorage;

/**
 * Die Fotos einer Tour verorten: Wer sieht welche Fotos, welche Listen werden
 * angenommen, und was aendert sich beim Speichern — genau die genannten Fotos
 * oder gar nichts.
 */
class PhotoRelocateControllerTest extends AbstractControllerTestCase
{
    private const string OWNER = 'testuser@criticalmass.in';
    private const string OTHER = 'cyclist@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';
    private const string NO_PHOTOS = 'photodownloader@criticalmass.in';

    private const string PHOTO = 'hamburg_ride_001.jpg';
    private const string OTHERS_PHOTO = 'hamburg_ride_002.jpg';
    private const string DELETED_PHOTO = 'hamburg_ride_deleted.jpg';
    private const string OTHER_RIDE_PHOTO = 'berlin_ride_001.jpg';

    /** Eigene Fotos an der Hamburger Tour, die nur diese Tests anlegen. */
    private const string PLACED = 'relocate_test_placed.jpg';
    private const string UNPLACED = 'relocate_test_unplaced.jpg';
    private const string NULL_ISLAND = 'relocate_test_null_island.jpg';
    private const string VIDEO = 'relocate_test_video.mov';

    private const string MARK = 'relocate-test';

    /** @var array<int, array{latitude: ?string, longitude: ?string, point: ?string, updatedat: ?string}> */
    private array $before = [];

    /** @var list<int> */
    private array $routes = [];

    private FakePhotoStorage $storage;

    protected function setUp(): void
    {
        parent::setUp();

        static::createClient();
        $manager = $this->manager();
        $this->connection()->executeStatement('DELETE FROM photo WHERE description = ?', [self::MARK]);

        $fixture = $manager->getRepository(Photo::class)->findOneBy(['imageName' => self::PHOTO]);
        self::assertInstanceOf(Photo::class, $fixture);
        $ride = $fixture->getRide();
        $owner = $fixture->getUser();
        self::assertNotNull($ride);
        self::assertInstanceOf(User::class, $owner);

        $extra = [
            // Name => [Breite, Laenge, aktiv, Dateiart, Minuten nach dem Start]
            self::PLACED => [53.57, 9.97, true, 'image/jpeg', 10],
            self::UNPLACED => [null, null, true, null, 20],
            self::NULL_ISLAND => [0.0, 0.0, false, 'image/jpeg', 25],
            self::VIDEO => [53.58, 9.96, true, 'video/quicktime', 40],
        ];

        foreach ($extra as $imageName => [$latitude, $longitude, $enabled, $mimeType, $minutes]) {
            $photo = new Photo();
            $photo->setRide($ride);
            $photo->setCity($ride->getCity());
            $photo->setUser($owner);
            $photo->setImageName($imageName);
            $photo->setImageMimeType($mimeType);
            $photo->setLatitude($latitude);
            $photo->setLongitude($longitude);
            $photo->setExifCreationDate((clone $ride->getDateTime())->modify(sprintf('+%d minutes', $minutes)));
            $photo->setEnabled($enabled);
            $photo->setDeleted(false);
            $photo->setDescription(self::MARK);
            $manager->persist($photo);
        }

        $manager->flush();
        $manager->clear();

        $this->before = $this->snapshot();

        static::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        // Die Testdatenbank wird nicht je Test zurueckgesetzt.
        static::ensureKernelShutdown();
        static::createClient();
        $manager = $this->manager();
        $connection = $this->connection();

        foreach ($this->routes as $id) {
            $connection->executeStatement('DELETE FROM ride_route WHERE id = ?', [$id]);
        }

        $connection->executeStatement('DELETE FROM photo WHERE description = ?', [self::MARK]);

        foreach ($this->snapshot() as $id => $row) {
            if (isset($this->before[$id]) && $row !== $this->before[$id]) {
                $photo = $manager->find(Photo::class, $id);
                self::assertInstanceOf(Photo::class, $photo);
                $photo
                    ->setLatitude(null === $this->before[$id]['latitude'] ? null : (float) $this->before[$id]['latitude'])
                    ->setLongitude(null === $this->before[$id]['longitude'] ? null : (float) $this->before[$id]['longitude']);
            }
        }

        $manager->flush();

        parent::tearDown();
    }

    private function client(?string $email): KernelBrowser
    {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->disableReboot();

        // Fotoverwaltung und Fotoseite fragen nach den Originaldateien; die Fixtures haben keine.
        $this->storage = new FakePhotoStorage();
        static::getContainer()->set(PhotoStorageInterface::class, $this->storage);

        if (null !== $email) {
            $this->loginAs($client, $email);
        }

        return $client;
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    /**
     * Position, Geometrie und Aenderungszeit aller Fotos der Datenbank.
     *
     * @return array<int, array{latitude: ?string, longitude: ?string, point: ?string, updatedat: ?string}>
     */
    private function snapshot(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, latitude::text AS latitude, longitude::text AS longitude, ST_AsText(coordinates::geometry) AS point, updatedat::text AS updatedat FROM photo ORDER BY id',
        );
        $snapshot = [];

        foreach ($rows as $row) {
            $snapshot[(int) $row['id']] = [
                'latitude' => $row['latitude'],
                'longitude' => $row['longitude'],
                'point' => $row['point'],
                'updatedat' => $row['updatedat'],
            ];
        }

        return $snapshot;
    }

    /** @param array<int, array{latitude: ?string, longitude: ?string, point: ?string}> $expectedChanges je Foto-ID */
    private function assertOnlyChanged(array $expectedChanges): void
    {
        $expected = $this->before;

        foreach ($expectedChanges as $id => $change) {
            self::assertArrayHasKey($id, $expected);
            $expected[$id] = $change + ['updatedat' => $expected[$id]['updatedat']];
        }

        self::assertSame($expected, $this->snapshot());
    }

    private function assertNothingChanged(): void
    {
        $this->assertOnlyChanged([]);
    }

    /**
     * Die Foto-IDs der Listeneintraege, ohne Fotos, die andere Testklassen an
     * der Tour hinterlassen haben.
     *
     * @return list<int>
     */
    private function listed(Crawler $items): array
    {
        $known = array_map($this->id(...), [self::PHOTO, self::OTHERS_PHOTO, self::DELETED_PHOTO, self::OTHER_RIDE_PHOTO, self::PLACED, self::UNPLACED, self::NULL_ISLAND, self::VIDEO]);
        $ids = $items->each(static fn (Crawler $item): int => (int) $item->attr('data-photo-id'));

        return array_values(array_intersect($ids, $known));
    }

    private function id(string $imageName): int
    {
        $id = $this->connection()->fetchOne('SELECT id FROM photo WHERE imagename = ?', [$imageName]);
        self::assertNotFalse($id, $imageName);

        return (int) $id;
    }

    private function rideId(string $imageName = self::PHOTO): int
    {
        return (int) $this->connection()->fetchOne('SELECT ride_id FROM photo WHERE imagename = ?', [$imageName]);
    }

    private function url(string $imageName = self::PHOTO): string
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT r.datetime::date::text AS day, s.slug FROM photo p JOIN ride r ON r.id = p.ride_id JOIN city c ON c.id = r.city_id JOIN cityslug s ON s.id = c.main_slug_id WHERE p.imagename = ?',
            [$imageName],
        );
        self::assertIsArray($row);

        return sprintf('/%s/%s/relocatephotos', $row['slug'], $row['day']);
    }

    private function page(KernelBrowser $client, ?string $url = null): Crawler
    {
        $crawler = $client->request('GET', $url ?? $this->url());
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function token(KernelBrowser $client, ?string $url = null): string
    {
        return (string) $this->page($client, $url)->filter('input[name="photo_positions[_token]"]')->attr('value');
    }

    /** @param array<string, mixed> $fields */
    private function post(KernelBrowser $client, array $fields, ?string $url = null): void
    {
        $client->request('POST', $url ?? $this->url(), ['photo_positions' => $fields]);
    }

    /** @param list<array<string, mixed>> $positions */
    private function save(KernelBrowser $client, array $positions): void
    {
        $this->post($client, ['positions' => json_encode($positions, JSON_THROW_ON_ERROR), '_token' => $this->token($client)]);
    }

    /** @return array{id: int, latitude: float, longitude: float} */
    private function entry(string $imageName, float $latitude = 53.55, float $longitude = 9.99): array
    {
        return ['id' => $this->id($imageName), 'latitude' => $latitude, 'longitude' => $longitude];
    }

    public function testGuestIsSentToTheLogin(): void
    {
        $client = $this->client(null);

        $client->request('GET', $this->url());
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        $this->post($client, ['positions' => json_encode([$this->entry(self::PHOTO)]), '_token' => 'egal']);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
        $this->assertNothingChanged();
    }

    public function testOwnerSeesTheOwnPhotosOfTheRideInTwoLists(): void
    {
        $client = $this->client(self::OWNER);
        $crawler = $this->page($client);

        self::assertSelectorTextContains('h2', 'Fotos verorten');
        self::assertSelectorExists(sprintf('form[method="post"][action="%s"]', $this->url()));
        self::assertSelectorExists('[data-controller="map--photo-relocate"] [data-map--photo-relocate-target="map"]');
        self::assertSame('', (string) $crawler->filter('input[type="hidden"][name="photo_positions[positions]"][data-map--photo-relocate-target="positions"]')->attr('value'));
        self::assertNotSame('', (string) $crawler->filter('input[name="photo_positions[_token]"]')->attr('value'));
        self::assertSelectorExists('button[type="submit"][data-map--photo-relocate-target="save"]');
        self::assertSelectorExists('button[type="button"][data-map--photo-relocate-target="remove"][data-action="map--photo-relocate#remove"]');
        self::assertSelectorExists('button[type="button"][data-map--photo-relocate-target="reset"][data-action="map--photo-relocate#reset"]');
        self::assertSelectorExists('a[href$="/managephotos"]');
        // Keine Erklaertexte in der Oberflaeche.
        self::assertSelectorNotExists('.lead');
        self::assertSelectorNotExists('.alert');

        // Eigene, nicht geloeschte Bilder dieser Tour — nicht das fremde, nicht
        // das geloeschte, nicht das der Berliner Tour, nicht das Video.
        $placed = $crawler->filter('[data-map--photo-relocate-target="placed"] [data-map--photo-relocate-target="item"]');
        $unplaced = $crawler->filter('[data-map--photo-relocate-target="unplaced"] [data-map--photo-relocate-target="item"]');

        self::assertSame([$this->id(self::PHOTO), $this->id(self::PLACED)], $this->listed($placed));
        // Auch der Platzhalter 0/0 gilt als "ohne Position".
        self::assertSame([$this->id(self::UNPLACED), $this->id(self::NULL_ISLAND)], $this->listed($unplaced));

        $first = $placed->eq(0);
        self::assertSame('53.5611', $first->attr('data-latitude'));
        self::assertSame('9.9895', $first->attr('data-longitude'));
        self::assertSame('button', $first->attr('type'));
        self::assertSame('map--photo-relocate#select', $first->attr('data-action'));
        self::assertMatchesRegularExpression('/^Foto \\d+, \\d\\d:\\d\\d:\\d\\d Uhr$/', (string) $first->attr('aria-label'));
        self::assertCount(1, $first->filter('img[alt=""]'));

        $unplaced->each(static function (Crawler $item): void {
            self::assertSame('', $item->attr('data-latitude'));
            self::assertSame('', $item->attr('data-longitude'));
        });

        // Die Reihenfolge der Aufnahme haelt die Listen beim Umsortieren zusammen.
        $orders = array_map(
            static fn (int $id): int => (int) $crawler->filter(sprintf('[data-photo-id="%d"]', $id))->attr('data-order'),
            [$this->id(self::PHOTO), $this->id(self::PLACED), $this->id(self::UNPLACED), $this->id(self::NULL_ISLAND)],
        );
        $sorted = $orders;
        sort($sorted);
        self::assertSame($sorted, $orders);
        self::assertSame($orders, array_values(array_unique($orders)));
        self::assertGreaterThanOrEqual(1, $orders[0]);

        $map = $crawler->filter('[data-controller="map--photo-relocate"]');

        // Ausgangspunkt ist der Treffpunkt der Tour.
        self::assertSame('53.5611', $map->attr('data-map--photo-relocate-center-latitude-value'));
        self::assertSame('9.9895', $map->attr('data-map--photo-relocate-center-longitude-value'));
        self::assertSame('', $map->attr('data-map--photo-relocate-route-value'));

        $lines = json_decode((string) $map->attr('data-map--photo-relocate-lines-value'), true, 4, JSON_THROW_ON_ERROR);
        $visibleTracks = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM track t WHERE t.ride_id = ? AND t.enabled = true AND t.deleted = false AND EXISTS (SELECT 1 FROM track_polyline p WHERE p.track_id = t.id)',
            [$this->rideId()],
        );

        self::assertGreaterThanOrEqual(2, $visibleTracks);
        self::assertCount($visibleTracks, $lines);
    }

    public function testTheRouteOfTheRideIsShown(): void
    {
        $client = $this->client(self::OWNER);
        $ride = $this->manager()->getRepository(Photo::class)->findOneBy(['imageName' => self::PHOTO])?->getRide();
        self::assertNotNull($ride);

        $route = (new RideRoute())->setRide($ride)->setPolyline('_p~iF~ps|U_ulLnnqC_mqNvxq`@')->setDistance(1.0);
        $this->manager()->persist($route);
        $this->manager()->flush();
        $this->routes[] = (int) $route->getId();

        $map = $this->page($client)->filter('[data-controller="map--photo-relocate"]');

        self::assertSame('_p~iF~ps|U_ulLnnqC_mqNvxq`@', $map->attr('data-map--photo-relocate-route-value'));
    }

    public function testSomeoneWithoutPhotosAtTheRideSeesAnEmptyPage(): void
    {
        $client = $this->client(self::NO_PHOTOS);
        $crawler = $this->page($client);

        self::assertSelectorTextContains('h2', 'Fotos verorten');
        self::assertCount(0, $crawler->filter('[data-map--photo-relocate-target="item"]'));
        self::assertSelectorNotExists('form[action$="/relocatephotos"]');
        self::assertSelectorNotExists('[data-map--photo-relocate-target="map"]');
        self::assertSelectorTextContains('.container p.text-muted', 'Keine Fotos');
    }

    public function testEveryoneOnlySeesTheirOwnPhotos(): void
    {
        $items = '[data-map--photo-relocate-target="item"]';

        self::assertSame([$this->id(self::OTHERS_PHOTO)], $this->listed($this->page($this->client(self::OTHER))->filter($items)));
        // Auch die Administration verortet hier nur eigene Fotos.
        self::assertSame([], $this->listed($this->page($this->client(self::ADMIN))->filter($items)));
    }

    public function testTheRideOfADisabledCityIsNotThere(): void
    {
        $client = $this->client(self::OWNER);
        $url = $this->url();
        $entry = $this->entry(self::PHOTO);
        $connection = $this->connection();

        // In einer Transaktion, die zurueckgerollt wird: Ein festgeschriebenes
        // UPDATE legte die Zeile der Stadt an eine andere Stelle der Tabelle,
        // und Tests, die sich "die erste Stadt" holen, bekaemen eine andere.
        $connection->beginTransaction();

        try {
            $connection->executeStatement('UPDATE city SET enabled = false WHERE id = (SELECT city_id FROM ride WHERE id = ?)', [$this->rideId()]);
            $this->manager()->clear();

            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);

            $this->post($client, ['positions' => json_encode([$entry]), '_token' => 'egal'], $url);
            self::assertResponseStatusCodeSame(404);
        } finally {
            $connection->rollBack();
            $this->manager()->clear();
        }

        $this->assertNothingChanged();
    }

    public function testOtherMethodsAreNotAllowed(): void
    {
        $client = $this->client(self::OWNER);

        foreach (['PUT', 'DELETE', 'PATCH'] as $method) {
            $client->request($method, $this->url(), ['photo_positions' => ['positions' => json_encode([$this->entry(self::PHOTO)])]]);
            self::assertResponseStatusCodeSame(405, $method);
        }

        $this->assertNothingChanged();
    }

    public function testPostWithoutOrWithWrongTokenIsForbidden(): void
    {
        $client = $this->client(self::OWNER);
        $positions = json_encode([$this->entry(self::PHOTO)], JSON_THROW_ON_ERROR);
        $token = $this->token($client);

        $this->post($client, ['positions' => $positions]);
        self::assertResponseStatusCodeSame(403);

        $this->post($client, ['positions' => $positions, '_token' => 'geraten']);
        self::assertResponseStatusCodeSame(403);

        $this->post($client, ['positions' => $positions, '_token' => ['kein', 'Text']]);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', $this->url(), ['photo_positions' => 'kein Formular']);
        self::assertResponseStatusCodeSame(403);

        // Das Token gehoert ins Formular, nicht daneben.
        $client->request('POST', $this->url(), ['_token' => $token, 'photo_positions' => ['positions' => $positions]]);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', $this->url());
        self::assertResponseStatusCodeSame(403);

        $this->assertNothingChanged();
    }

    public function testTokenOfAnotherRideOrAnotherToolIsForbidden(): void
    {
        $client = $this->client(self::OWNER);
        $positions = json_encode([$this->entry(self::PHOTO)], JSON_THROW_ON_ERROR);

        $tokenOfAnotherRide = $this->token($client, $this->url(self::OTHER_RIDE_PHOTO));
        self::assertNotSame('', $tokenOfAnotherRide);

        $this->post($client, ['positions' => $positions, '_token' => $tokenOfAnotherRide]);
        self::assertResponseStatusCodeSame(403);

        $crawler = $client->request('GET', sprintf('/photo/%d/place', $this->id(self::PHOTO)));
        self::assertResponseIsSuccessful();
        $placeToken = (string) $crawler->filter('input[name="photo_coord[_token]"]')->attr('value');

        $this->post($client, ['positions' => $positions, '_token' => $placeToken]);
        self::assertResponseStatusCodeSame(403);

        $this->assertNothingChanged();
    }

    /** @return iterable<string, array{string|list<string>|null}> */
    public static function invalidInput(): iterable
    {
        yield 'Feld fehlt' => [null];
        yield 'Feld leer' => [''];
        yield 'kein JSON' => ['kaputt'];
        yield 'leere Liste' => ['[]'];
        yield 'Objekt statt Liste' => ['{"id":%d,"latitude":53.5,"longitude":10.1}'];
        yield 'Breite zu gross' => ['[{"id":%d,"latitude":90.5,"longitude":10.1}]'];
        yield 'Laenge zu gross' => ['[{"id":%d,"latitude":53.5,"longitude":180.5}]'];
        yield 'Null-Insel' => ['[{"id":%d,"latitude":0,"longitude":0}]'];
        yield 'Breite genau 0' => ['[{"id":%d,"latitude":0,"longitude":10.1}]'];
        yield 'nur Breite' => ['[{"id":%d,"latitude":53.5,"longitude":null}]'];
        yield 'Laenge fehlt' => ['[{"id":%d,"latitude":53.5}]'];
        yield 'Breite als Text' => ['[{"id":%d,"latitude":"53.5","longitude":10.1}]'];
        yield 'zusaetzlicher Schluessel' => ['[{"id":%d,"latitude":53.5,"longitude":10.1,"enabled":false}]'];
        yield 'id als Text' => ['[{"id":"%d","latitude":53.5,"longitude":10.1}]'];
        yield 'id doppelt' => ['[{"id":%1$d,"latitude":53.5,"longitude":10.1},{"id":%1$d,"latitude":53.6,"longitude":10.2}]'];
        yield 'zu tief verschachtelt' => ['[{"id":%d,"latitude":{"a":{"b":1}},"longitude":10.1}]'];
        yield 'Liste statt Text' => [['[{"id":%d,"latitude":53.5,"longitude":10.1}]']];
        yield 'ein kaputter Eintrag hinter einem gueltigen' => ['[{"id":%d,"latitude":53.5,"longitude":10.1},{"id":0,"latitude":53.5,"longitude":10.1}]'];
    }

    /** @param string|list<string>|null $positions */
    #[DataProvider('invalidInput')]
    public function testInvalidInputIsRefusedAndChangesNothing(string|array|null $positions): void
    {
        $client = $this->client(self::OWNER);
        $id = $this->id(self::PHOTO);
        $fill = static fn (string $text): string => sprintf($text, $id);

        $fields = ['_token' => $this->token($client)];

        if (null !== $positions) {
            $fields['positions'] = \is_array($positions) ? array_map($fill, $positions) : $fill($positions);
        }

        $this->post($client, $fields);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-controller="map--photo-relocate"]');
        self::assertSelectorExists('.alert-danger, .invalid-feedback');
        $this->assertNothingChanged();
    }

    public function testTooManyEntriesAreRefused(): void
    {
        $client = $this->client(self::OWNER);
        $positions = [$this->entry(self::PHOTO)];

        for ($id = 1; \count($positions) <= 2000; ++$id) {
            $positions[] = ['id' => 1000000 + $id, 'latitude' => 53.5, 'longitude' => 10.1];
        }

        $this->save($client, $positions);

        self::assertResponseStatusCodeSame(422);
        $this->assertNothingChanged();
    }

    /** @return iterable<string, array{string}> */
    public static function photosThatAreNotOnThePage(): iterable
    {
        yield 'fremdes Foto derselben Tour' => [self::OTHERS_PHOTO];
        yield 'eigenes Foto einer anderen Tour' => [self::OTHER_RIDE_PHOTO];
        yield 'eigenes geloeschtes Foto' => [self::DELETED_PHOTO];
        yield 'eigene Datei, die kein Bild ist' => [self::VIDEO];
    }

    #[DataProvider('photosThatAreNotOnThePage')]
    public function testOnePhotoThatIsNotOnThePageRefusesTheWholeList(string $imageName): void
    {
        $client = $this->client(self::OWNER);

        // Die gueltigen Eintraege davor und dahinter werden ebenfalls nicht gespeichert.
        $this->save($client, [
            $this->entry(self::PHOTO, 53.6, 10.1),
            $this->entry($imageName, 53.6, 10.1),
            $this->entry(self::UNPLACED, 53.6, 10.1),
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.alert-danger, .invalid-feedback');
        // Die Meldung verraet nicht, welches Foto es war.
        self::assertStringNotContainsString((string) $this->id($imageName), (string) $client->getCrawler()->filter('.alert-danger, .invalid-feedback')->text());
        $this->assertNothingChanged();
    }

    public function testUnknownPhotoRefusesTheWholeList(): void
    {
        $client = $this->client(self::OWNER);

        $this->save($client, [
            $this->entry(self::PHOTO, 53.6, 10.1),
            ['id' => 2000000000, 'latitude' => 53.6, 'longitude' => 10.1],
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertNothingChanged();
    }

    public function testAdministratorCannotMoveSomeoneElsesPhotosHere(): void
    {
        // Ohne eigene Fotos zeigt die Seite kein Formular; die Administration
        // bekommt deshalb ein eigenes Foto an der Tour.
        $this->connection()->executeStatement(
            'UPDATE photo SET user_id = (SELECT id FROM app_user WHERE email = ?) WHERE imagename = ?',
            [self::ADMIN, self::UNPLACED],
        );

        $client = $this->client(self::ADMIN);
        $items = $this->page($client)->filter('[data-map--photo-relocate-target="item"]');
        self::assertSame([$this->id(self::UNPLACED)], $this->listed($items));

        $this->save($client, [
            $this->entry(self::UNPLACED, 53.6, 10.1),
            $this->entry(self::OTHERS_PHOTO, 53.6, 10.1),
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertNothingChanged();
    }

    public function testSavingChangesExactlyTheNamedPhotos(): void
    {
        $client = $this->client(self::OWNER);

        $this->save($client, [
            // verschoben
            ['id' => $this->id(self::PLACED), 'latitude' => 53.550123, 'longitude' => -9.993456],
            // neu gesetzt
            ['id' => $this->id(self::UNPLACED), 'latitude' => 54, 'longitude' => 10.000001],
            // Position entfernt
            ['id' => $this->id(self::PHOTO), 'latitude' => null, 'longitude' => null],
        ]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame($this->url(), $client->getResponse()->headers->get('Location'));

        // Nur diese drei; Verorten ist keine Bearbeitung des Bildes (updatedat bleibt).
        // In der Geometrie steht die Laenge vor der Breite.
        $this->assertOnlyChanged([
            $this->id(self::PLACED) => ['latitude' => '53.550123', 'longitude' => '-9.993456', 'point' => 'POINT(-9.993456 53.550123)'],
            $this->id(self::UNPLACED) => ['latitude' => '54', 'longitude' => '10.000001', 'point' => 'POINT(10.000001 54)'],
            $this->id(self::PHOTO) => ['latitude' => null, 'longitude' => null, 'point' => null],
        ]);

        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-success', 'Positionen gespeichert.');

        $unplaced = $crawler->filter('[data-map--photo-relocate-target="unplaced"] [data-map--photo-relocate-target="item"]');

        self::assertSame([$this->id(self::PHOTO), $this->id(self::NULL_ISLAND)], $this->listed($unplaced));
        self::assertSame('54', $crawler->filter(sprintf('[data-photo-id="%d"]', $this->id(self::UNPLACED)))->attr('data-latitude'));
    }

    public function testADisabledPhotoCanBePlacedAndTheEdgesOfTheGlobeAreAccepted(): void
    {
        $client = $this->client(self::OWNER);

        $this->save($client, [
            ['id' => $this->id(self::NULL_ISLAND), 'latitude' => -90, 'longitude' => 180],
        ]);

        self::assertResponseStatusCodeSame(303);
        $this->assertOnlyChanged([
            $this->id(self::NULL_ISLAND) => ['latitude' => '-90', 'longitude' => '180', 'point' => 'POINT(180 -90)'],
        ]);
    }

    public function testSavingWhatIsAlreadyStoredChangesNothing(): void
    {
        $client = $this->client(self::OWNER);

        $this->save($client, [
            ['id' => $this->id(self::PHOTO), 'latitude' => 53.5611, 'longitude' => 9.9895],
            ['id' => $this->id(self::UNPLACED), 'latitude' => null, 'longitude' => null],
        ]);

        self::assertResponseStatusCodeSame(303);
        $this->assertNothingChanged();
    }

    public function testPhotoManagementLinksToThePage(): void
    {
        $client = $this->client(self::OWNER);
        $manageUrl = str_replace('/relocatephotos', '/managephotos', $this->url());

        $crawler = $client->request('GET', $manageUrl);
        self::assertResponseIsSuccessful();

        $link = $crawler->filter(sprintf('a.btn[href="%s"]', $this->url()));
        self::assertCount(1, $link);
        self::assertStringContainsString('Fotos verorten', $link->text());

        // Ohne eigene Fotos an der Tour gibt es nichts zu verorten.
        $crawler = $this->client(self::NO_PHOTOS)->request('GET', $manageUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(sprintf('a[href="%s"]', $this->url())));
    }
}
