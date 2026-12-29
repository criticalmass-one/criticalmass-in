<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use App\Entity\Photo;
use App\Entity\RideRoute;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Tests\Controller\Photo\Double\FakePhotoStorage;

/**
 * Ein einzelnes Foto verorten: Wer darf die Seite sehen und absenden, welche
 * Positionen werden angenommen, und was aendert sich dabei am Foto.
 */
class PhotoPlaceControllerTest extends AbstractControllerTestCase
{
    private const string OWNER = 'testuser@criticalmass.in';
    private const string OTHER = 'cyclist@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';
    private const string PHOTO = 'hamburg_ride_001.jpg';
    private const string OTHERS_PHOTO = 'hamburg_ride_002.jpg';
    private const string DELETED_PHOTO = 'hamburg_ride_deleted.jpg';

    /** Die Fixture-Fotos, die diese Tests anfassen: Name => [Breite, Laenge]. */
    private const array ORIGINAL = [
        self::PHOTO => [53.5611, 9.9895],
        self::OTHERS_PHOTO => [53.5520, 9.9930],
        self::DELETED_PHOTO => [53.5650, 9.9850],
    ];

    /** @var array<string, array{ride: ?int, city: ?int}> */
    private array $relations = [];

    /** @var list<int> */
    private array $routes = [];

    private ?bool $rideEnabled = null;

    protected function tearDown(): void
    {
        // Die Testdatenbank wird nicht je Test zurueckgesetzt.
        $manager = $this->manager();
        $manager->clear();
        $connection = $this->connection();

        foreach ($this->relations as $imageName => $relation) {
            $connection->executeStatement('UPDATE photo SET ride_id = ?, city_id = ? WHERE imagename = ?', [$relation['ride'], $relation['city'], $imageName]);
        }

        foreach ($this->routes as $id) {
            $connection->executeStatement('DELETE FROM ride_route WHERE id = ?', [$id]);
        }

        if (null !== $this->rideEnabled) {
            $connection->executeStatement(
                'UPDATE ride SET enabled = ? WHERE id = (SELECT ride_id FROM photo WHERE imagename = ?)',
                [$this->rideEnabled ? 'true' : 'false', self::PHOTO],
            );
        }

        foreach (self::ORIGINAL as $imageName => [$latitude, $longitude]) {
            $photo = $manager->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);

            if (null !== $photo) {
                $photo->setLatitude($latitude)->setLongitude($longitude);
            }
        }

        $manager->flush();

        parent::tearDown();
    }

    private function client(?string $email): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        // Die Fotoverwaltung fragt nach den Originaldateien; die Fixtures haben keine.
        static::getContainer()->set(PhotoStorageInterface::class, new FakePhotoStorage());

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

    private function photo(string $imageName = self::PHOTO): Photo
    {
        $manager = $this->manager();
        $manager->clear();
        $photo = $manager->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);
        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    /** @return array{latitude: ?float, longitude: ?float, point: ?string, updatedat: ?string} */
    private function stored(string $imageName = self::PHOTO): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT latitude, longitude, ST_AsText(coordinates::geometry) AS point, updatedat FROM photo WHERE imagename = ?',
            [$imageName],
        );
        self::assertIsArray($row);

        return [
            'latitude' => null === $row['latitude'] ? null : (float) $row['latitude'],
            'longitude' => null === $row['longitude'] ? null : (float) $row['longitude'],
            'point' => $row['point'],
            'updatedat' => $row['updatedat'],
        ];
    }

    /** Loest das Foto von Tour und/oder Stadt; tearDown() haengt es wieder an. */
    private function relate(string $imageName, ?int $rideId, ?int $cityId): void
    {
        $this->relations[$imageName] ??= [
            'ride' => $this->connection()->fetchOne('SELECT ride_id FROM photo WHERE imagename = ?', [$imageName]),
            'city' => $this->connection()->fetchOne('SELECT city_id FROM photo WHERE imagename = ?', [$imageName]),
        ];

        $this->connection()->executeStatement('UPDATE photo SET ride_id = ?, city_id = ? WHERE imagename = ?', [$rideId, $cityId, $imageName]);
        $this->manager()->clear();
    }

    private function url(Photo $photo): string
    {
        return sprintf('/photo/%d/place', $photo->getId());
    }

    private function page(KernelBrowser $client, Photo $photo): Crawler
    {
        $crawler = $client->request('GET', $this->url($photo));
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function token(KernelBrowser $client, Photo $photo): string
    {
        return (string) $this->page($client, $photo)->filter('input[name="photo_coord[_token]"]')->attr('value');
    }

    /** @param array<string, mixed> $fields */
    private function post(KernelBrowser $client, Photo $photo, array $fields): void
    {
        $client->request('POST', $this->url($photo), ['photo_coord' => $fields]);
    }

    private function assertUnchanged(string $imageName = self::PHOTO): void
    {
        [$latitude, $longitude] = self::ORIGINAL[$imageName];
        $stored = $this->stored($imageName);

        self::assertSame($latitude, $stored['latitude']);
        self::assertSame($longitude, $stored['longitude']);
        self::assertSame(sprintf('POINT(%s %s)', $longitude, $latitude), $stored['point']);
    }

    public function testGuestIsSentToTheLogin(): void
    {
        $client = $this->client(null);
        $photo = $this->photo();

        $client->request('GET', $this->url($photo));
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        $this->post($client, $photo, ['latitude' => '48.1', 'longitude' => '11.5', '_token' => 'egal']);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
        $this->assertUnchanged();
    }

    public function testSomeoneElseMayNeitherSeeNorSubmitThePage(): void
    {
        $client = $this->client(self::OTHER);
        $photo = $this->photo();

        $client->request('GET', $this->url($photo));
        self::assertResponseStatusCodeSame(403);

        $this->post($client, $photo, ['latitude' => '48.1', 'longitude' => '11.5', '_token' => 'egal']);
        self::assertResponseStatusCodeSame(403);
        $this->assertUnchanged();
    }

    public function testOwnerSeesTheMapWithThePositionAndTheTracksOfTheRide(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $crawler = $this->page($client, $photo);

        self::assertSelectorTextContains('h2', 'Foto verorten');
        self::assertSelectorExists(sprintf('form[method="post"][action="%s"]', $this->url($photo)));
        self::assertSelectorExists('[data-controller="map--photo-place"] [data-map--photo-place-target="map"]');
        self::assertSame('53.5611', $crawler->filter('input[type="hidden"][name="photo_coord[latitude]"][data-map--photo-place-target="latitude"]')->attr('value'));
        self::assertSame('9.9895', $crawler->filter('input[type="hidden"][name="photo_coord[longitude]"][data-map--photo-place-target="longitude"]')->attr('value'));
        self::assertNotSame('', (string) $crawler->filter('input[name="photo_coord[_token]"]')->attr('value'));
        self::assertSelectorExists('button[type="submit"][data-map--photo-place-target="save"]');
        self::assertSelectorExists('button[type="button"][data-map--photo-place-target="remove"][data-action="map--photo-place#remove"]');
        // Keine Erklaertexte in der Oberflaeche.
        self::assertSelectorNotExists('.lead');
        self::assertSelectorExists('a[href$="/managephotos"]');

        $map = $crawler->filter('[data-controller="map--photo-place"]');

        // Ausgangspunkt ist der Treffpunkt der Tour.
        self::assertSame('53.5611', $map->attr('data-map--photo-place-center-latitude-value'));
        self::assertSame('9.9895', $map->attr('data-map--photo-place-center-longitude-value'));
        self::assertSame('14', $map->attr('data-map--photo-place-zoom-value'));
        self::assertSame('', $map->attr('data-map--photo-place-route-value'));

        $lines = json_decode((string) $map->attr('data-map--photo-place-lines-value'), true, 4, JSON_THROW_ON_ERROR);
        $visibleTracks = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM track t WHERE t.ride_id = ? AND t.enabled = true AND t.deleted = false AND EXISTS (SELECT 1 FROM track_polyline p WHERE p.track_id = t.id)',
            [$photo->getRide()->getId()],
        );

        // Die sichtbaren Tracks der Tour, nicht der geloeschte.
        self::assertGreaterThanOrEqual(2, $visibleTracks);
        self::assertCount($visibleTracks, $lines);

        foreach ($lines as $line) {
            self::assertSame(['polyline', 'color'], array_keys($line));
            self::assertNotSame('', $line['polyline']);
            self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $line['color']);
        }
    }

    public function testAdministratorSeesThePageOfSomeoneElsesPhoto(): void
    {
        $client = $this->client(self::ADMIN);
        $photo = $this->photo(self::OTHERS_PHOTO);

        $this->page($client, $photo);

        self::assertSelectorExists('[data-controller="map--photo-place"]');
        // Fremdes Foto: zurueck auf die Fotoseite, nicht in die eigene Fotoverwaltung.
        self::assertSelectorExists(sprintf('a[href="/photo/%d"]', $photo->getId()));
        self::assertSelectorNotExists('a[href$="/managephotos"]');
    }

    public function testPhotoWithoutPositionHasEmptyFields(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $photo->setLatitude(null)->setLongitude(null);
        $this->manager()->flush();

        $crawler = $this->page($client, $photo);

        self::assertSame('', (string) $crawler->filter('input[name="photo_coord[latitude]"]')->attr('value'));
        self::assertSame('', (string) $crawler->filter('input[name="photo_coord[longitude]"]')->attr('value'));
        // Die Karte beginnt am Treffpunkt der Tour, nicht auf 0/0.
        self::assertSame('53.5611', $crawler->filter('[data-controller="map--photo-place"]')->attr('data-map--photo-place-center-latitude-value'));
    }

    public function testPlaceholderPositionOnNullIslandCountsAsNoPosition(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $this->connection()->executeStatement('UPDATE photo SET latitude = 0, longitude = 0, coordinates = NULL WHERE id = ?', [$photo->getId()]);

        $crawler = $this->page($client, $this->photo());

        self::assertSame('', (string) $crawler->filter('input[name="photo_coord[latitude]"]')->attr('value'));
        self::assertSame('', (string) $crawler->filter('input[name="photo_coord[longitude]"]')->attr('value'));
    }

    public function testPhotoWithoutRideStartsAtTheCity(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $this->relate(self::PHOTO, null, $photo->getCity()->getId());

        $crawler = $this->page($client, $this->photo());
        $map = $crawler->filter('[data-controller="map--photo-place"]');

        self::assertSame('[]', $map->attr('data-map--photo-place-lines-value'));
        self::assertSame('', $map->attr('data-map--photo-place-route-value'));
        self::assertSame('53.5511', $map->attr('data-map--photo-place-center-latitude-value'));
        self::assertSame('9.9937', $map->attr('data-map--photo-place-center-longitude-value'));
        self::assertSame('12', $map->attr('data-map--photo-place-zoom-value'));
        self::assertSelectorNotExists('a[href$="/managephotos"]');

        $this->post($client, $photo, ['latitude' => '53.55', 'longitude' => '9.99', '_token' => (string) $crawler->filter('input[name="photo_coord[_token]"]')->attr('value')]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(sprintf('/photo/%d', $photo->getId()), $client->getResponse()->headers->get('Location'));
        self::assertSame(53.55, $this->stored()['latitude']);
    }

    public function testPhotoWithoutRideAndCityStillRenders(): void
    {
        $client = $this->client(self::OWNER);
        $this->relate(self::PHOTO, null, null);

        $crawler = $this->page($client, $this->photo());
        $map = $crawler->filter('[data-controller="map--photo-place"]');

        self::assertNull($map->attr('data-map--photo-place-center-latitude-value'));
        self::assertSame('5', $map->attr('data-map--photo-place-zoom-value'));
    }

    public function testRouteOfTheRideIsShownUnlessTheRideIsCancelled(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $ride = $photo->getRide();

        $route = (new RideRoute())->setRide($ride)->setPolyline('_p~iF~ps|U_ulLnnqC_mqNvxq`@')->setDistance(1.0);
        $this->manager()->persist($route);
        $this->manager()->flush();
        $this->routes[] = (int) $route->getId();

        $map = $this->page($client, $this->photo())->filter('[data-controller="map--photo-place"]');
        self::assertSame('_p~iF~ps|U_ulLnnqC_mqNvxq`@', $map->attr('data-map--photo-place-route-value'));

        $this->rideEnabled = true;
        $this->connection()->executeStatement('UPDATE ride SET enabled = false WHERE id = ?', [$ride->getId()]);

        $map = $this->page($client, $this->photo())->filter('[data-controller="map--photo-place"]');
        self::assertSame('', $map->attr('data-map--photo-place-route-value'));
    }

    public function testDeletedPhotoIsOnlyThereForAdministrators(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo(self::DELETED_PHOTO);

        $client->request('GET', $this->url($photo));
        self::assertResponseStatusCodeSame(404);

        $this->post($client, $photo, ['latitude' => '48.1', 'longitude' => '11.5', '_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);
        $this->assertUnchanged(self::DELETED_PHOTO);
    }

    public function testAdministratorMayPlaceADeletedPhoto(): void
    {
        $client = $this->client(self::ADMIN);

        $this->page($client, $this->photo(self::DELETED_PHOTO));

        self::assertSelectorExists('[data-controller="map--photo-place"]');
    }

    public function testPhotoOfADisabledCityIsNotThere(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $cityId = $photo->getCity()->getId();
        $connection = $this->connection();

        // In einer Transaktion, die zurueckgerollt wird: Ein festgeschriebenes
        // UPDATE legte die Zeile der Stadt an eine andere Stelle der Tabelle,
        // und Tests, die sich "die erste Stadt" holen, bekaemen eine andere.
        $connection->beginTransaction();

        try {
            $connection->executeStatement('UPDATE city SET enabled = false WHERE id = ?', [$cityId]);
            $this->manager()->clear();

            $client->request('GET', $this->url($photo));
            self::assertResponseStatusCodeSame(404);

            $this->post($client, $photo, ['latitude' => '48.1', 'longitude' => '11.5', '_token' => 'egal']);
            self::assertResponseStatusCodeSame(404);
        } finally {
            $connection->rollBack();
            $this->manager()->clear();
        }

        $this->assertUnchanged();
    }

    public function testOtherMethodsAreNotAllowed(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        foreach (['PUT', 'DELETE', 'PATCH'] as $method) {
            $client->request($method, $this->url($photo), ['photo_coord' => ['latitude' => '48.1', 'longitude' => '11.5']]);
            self::assertResponseStatusCodeSame(405, $method);
        }

        $this->assertUnchanged();
    }

    public function testPostWithoutTokenIsForbidden(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $this->post($client, $photo, ['latitude' => '48.1', 'longitude' => '11.5']);

        self::assertResponseStatusCodeSame(403);
        $this->assertUnchanged();
    }

    public function testPostWithWrongTokenIsForbidden(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $this->page($client, $photo);

        $this->post($client, $photo, ['latitude' => '48.1', 'longitude' => '11.5', '_token' => 'geraten']);
        self::assertResponseStatusCodeSame(403);

        $this->post($client, $photo, ['latitude' => '48.1', 'longitude' => '11.5', '_token' => ['kein', 'Text']]);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', $this->url($photo), ['photo_coord' => 'kein Formular']);
        self::assertResponseStatusCodeSame(403);

        // Das Token gehoert ins Formular, nicht daneben.
        $client->request('POST', $this->url($photo), ['_token' => $this->token($client, $photo), 'photo_coord' => ['latitude' => '48.1', 'longitude' => '11.5']]);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', $this->url($photo));
        self::assertResponseStatusCodeSame(403);

        $this->assertUnchanged();
    }

    public function testTokenOfAnotherPhotoOrAnotherToolIsForbidden(): void
    {
        $client = $this->client(self::ADMIN);
        $photo = $this->photo();
        $tokenOfAnotherPhoto = $this->token($client, $this->photo(self::OTHERS_PHOTO));

        $this->post($client, $photo, ['latitude' => '48.1', 'longitude' => '11.5', '_token' => $tokenOfAnotherPhoto]);
        self::assertResponseStatusCodeSame(403);

        $crawler = $client->request('GET', sprintf('/photo/%d/censor', $photo->getId()));
        self::assertResponseIsSuccessful();
        $censorToken = (string) $crawler->filter('input[name="photo_censor[_token]"]')->attr('value');

        $this->post($client, $photo, ['latitude' => '48.1', 'longitude' => '11.5', '_token' => $censorToken]);
        self::assertResponseStatusCodeSame(403);

        $this->assertUnchanged();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidInput(): iterable
    {
        yield 'Text statt Zahl' => [['latitude' => 'abc', 'longitude' => '9.99']];
        yield 'Breite zu gross' => [['latitude' => '91', 'longitude' => '9.99']];
        yield 'Breite knapp zu gross' => [['latitude' => '90.000001', 'longitude' => '9.99']];
        yield 'Breite zu klein' => [['latitude' => '-90.5', 'longitude' => '9.99']];
        yield 'Laenge zu gross' => [['latitude' => '53.5', 'longitude' => '180.1']];
        yield 'Laenge weit daneben' => [['latitude' => '53.5', 'longitude' => '999']];
        yield 'Laenge zu klein' => [['latitude' => '53.5', 'longitude' => '-181']];
        yield 'nur Breite' => [['latitude' => '53.5', 'longitude' => '']];
        yield 'nur Laenge' => [['latitude' => '', 'longitude' => '9.99']];
        yield 'Breite fehlt' => [['longitude' => '9.99']];
        yield 'Laenge fehlt' => [['latitude' => '53.5']];
        yield 'Null-Insel' => [['latitude' => '0', 'longitude' => '0']];
        yield 'Breite genau 0' => [['latitude' => '0', 'longitude' => '9.99']];
        yield 'Laenge genau 0' => [['latitude' => '53.5', 'longitude' => '0.000']];
        yield 'minus null' => [['latitude' => '-0.0', 'longitude' => '9.99']];
        yield 'Exponent' => [['latitude' => '5e1', 'longitude' => '9.99']];
        yield 'Komma' => [['latitude' => '53,5', 'longitude' => '9,99']];
        yield 'hexadezimal' => [['latitude' => '0x35', 'longitude' => '9.99']];
        yield 'Leerraum davor' => [['latitude' => ' 53.5', 'longitude' => '9.99']];
        yield 'Leerraum dahinter' => [['latitude' => '53.5', 'longitude' => '9.99 ']];
        yield 'Zeilenende' => [['latitude' => "53.5\n", 'longitude' => '9.99']];
        yield 'Pluszeichen' => [['latitude' => '+53.5', 'longitude' => '9.99']];
        yield 'NaN' => [['latitude' => 'NaN', 'longitude' => '9.99']];
        yield 'unendlich' => [['latitude' => 'INF', 'longitude' => '9.99']];
        yield 'zu viele Stellen' => [['latitude' => '53.' . str_repeat('5', 400), 'longitude' => '9.99']];
        yield 'Liste statt Text' => [['latitude' => ['53.5'], 'longitude' => '9.99']];
        yield 'zusaetzliches Feld' => [['latitude' => '53.5', 'longitude' => '9.99', 'mehr' => 'x']];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('invalidInput')]
    public function testInvalidInputIsRefusedAndChangesNothing(array $fields): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $this->post($client, $photo, $fields + ['_token' => $this->token($client, $photo)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-controller="map--photo-place"]');
        self::assertSelectorExists('.alert-danger, .invalid-feedback');
        $this->assertUnchanged();
    }

    public function testValidPositionChangesExactlyThisPhoto(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $before = $this->stored();

        $this->post($client, $photo, ['latitude' => '53.550123', 'longitude' => '-9.993456', '_token' => $this->token($client, $photo)]);

        self::assertResponseStatusCodeSame(303);
        self::assertStringEndsWith('/managephotos', (string) $client->getResponse()->headers->get('Location'));

        $stored = $this->stored();
        self::assertSame(53.550123, $stored['latitude']);
        self::assertSame(-9.993456, $stored['longitude']);
        // In der Geometrie steht die Laenge vor der Breite.
        self::assertSame('POINT(-9.993456 53.550123)', $stored['point']);
        // Verorten ist keine Bearbeitung des Bildes.
        self::assertSame($before['updatedat'], $stored['updatedat']);

        $this->assertUnchanged(self::OTHERS_PHOTO);
        $this->assertUnchanged(self::DELETED_PHOTO);

        $reloaded = $this->photo();
        self::assertSame($photo->getRide()->getId(), $reloaded->getRide()->getId());
        self::assertSame(self::PHOTO, $reloaded->getImageName());
        self::assertTrue($reloaded->isEnabled());

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-success', 'Position gespeichert.');
        self::assertSelectorExists(sprintf('a[href="%s"]', $this->url($photo)));
    }

    public function testPositionAtTheEdgesOfTheGlobeIsAccepted(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $this->post($client, $photo, ['latitude' => '-90', 'longitude' => '180', '_token' => $this->token($client, $photo)]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(-90.0, $this->stored()['latitude']);
        self::assertSame(180.0, $this->stored()['longitude']);
    }

    public function testEmptyFieldsRemoveThePosition(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $this->post($client, $photo, ['latitude' => '', 'longitude' => '', '_token' => $this->token($client, $photo)]);

        self::assertResponseStatusCodeSame(303);

        $stored = $this->stored();
        self::assertNull($stored['latitude']);
        self::assertNull($stored['longitude']);
        self::assertNull($stored['point']);
        $this->assertUnchanged(self::OTHERS_PHOTO);

        $client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Position entfernt.');
    }

    public function testSubmittingThePageAsItIsKeepsThePosition(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $client->submit($this->page($client, $photo)->selectButton('Speichern')->form());

        self::assertResponseStatusCodeSame(303);
        $this->assertUnchanged();
    }

    public function testAdministratorPlacesSomeoneElsesPhotoAndReturnsToItsPage(): void
    {
        $client = $this->client(self::ADMIN);
        $photo = $this->photo(self::OTHERS_PHOTO);

        $this->post($client, $photo, ['latitude' => '53.6', 'longitude' => '10.1', '_token' => $this->token($client, $photo)]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(sprintf('/photo/%d', $photo->getId()), $client->getResponse()->headers->get('Location'));
        self::assertSame(53.6, $this->stored(self::OTHERS_PHOTO)['latitude']);
        $this->assertUnchanged();
    }

    public function testPhotoManagementLinksToThePage(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $crawler = $client->request('GET', sprintf('/hamburg/%s/managephotos', $photo->getRide()->getDateTime()->format('Y-m-d')));
        self::assertResponseIsSuccessful();

        $link = $crawler->filter(sprintf('a.dropdown-item[href="%s"]', $this->url($photo)));
        self::assertCount(1, $link);
        self::assertStringContainsString('Verorten', $link->text());
        // Ein Link, kein Formular: Die Seite aendert erst beim Speichern etwas.
        self::assertSelectorNotExists(sprintf('form[action="%s"]', $this->url($photo)));
    }
}
