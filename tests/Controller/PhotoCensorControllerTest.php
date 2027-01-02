<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulatorInterface;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use App\Entity\Photo;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Tests\Controller\Photo\Double\FakePhotoStorage;
use Tests\Controller\Photo\Double\RecordingPhotoManipulator;

/**
 * Foto zensieren: Wer darf die Seite sehen und absenden, was wird angenommen,
 * und was erreicht den Manipulator. Ohne Bilddateien und ohne Bildtreiber —
 * was mit dem Bild geschieht, pruefen die Tests unter
 * tests/Criticalmass/Image/PhotoManipulator.
 */
class PhotoCensorControllerTest extends AbstractControllerTestCase
{
    private const string OWNER = 'testuser@criticalmass.in';
    private const string OTHER = 'cyclist@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';
    private const string PHOTO = 'hamburg_ride_001.jpg';
    private const string OTHERS_PHOTO = 'hamburg_ride_002.jpg';
    private const string DELETED_PHOTO = 'hamburg_ride_deleted.jpg';

    private const array AREAS = [
        ['x' => 10, 'y' => 20, 'width' => 300, 'height' => 150],
        ['x' => 700, 'y' => 400, 'width' => 80, 'height' => 60],
    ];

    private RecordingPhotoManipulator $manipulator;
    private string $image = '';
    private FakePhotoStorage $storage;

    private function client(?string $email): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        $this->manipulator = new RecordingPhotoManipulator();
        $this->storage = new FakePhotoStorage();
        static::getContainer()->set(PhotoManipulatorInterface::class, $this->manipulator);
        static::getContainer()->set(PhotoStorageInterface::class, $this->storage);

        if (null !== $email) {
            $this->loginAs($client, $email);
            $this->limiter($email)->reset();
        }

        return $client;
    }

    private function limiter(string $email): \Symfony\Component\RateLimiter\LimiterInterface
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.photo_censor');

        return $factory->create('user-' . $this->getUser($email)->getId());
    }

    private function photo(string $imageName = self::PHOTO): Photo
    {
        $manager = static::getContainer()->get('doctrine')->getManager();
        $manager->clear();
        $photo = $manager->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);
        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    private function url(Photo $photo): string
    {
        return sprintf('/photo/%d/censor', $photo->getId());
    }

    private function page(KernelBrowser $client, Photo $photo): Crawler
    {
        $crawler = $client->request('GET', $this->url($photo));
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function token(KernelBrowser $client, Photo $photo): string
    {
        $page = $this->page($client, $photo);
        $this->image = (string) $page->filter('input[name="photo_censor[image]"]')->attr('value');

        return (string) $page->filter('input[name="photo_censor[_token]"]')->attr('value');
    }

    /** @param array<string, mixed> $fields */
    private function post(KernelBrowser $client, Photo $photo, array $fields): void
    {
        $client->request('POST', $this->url($photo), ['photo_censor' => $fields]);
    }

    /** @return array<string, string> */
    private function valid(string $token): array
    {
        return ['areas' => (string) json_encode(self::AREAS), 'width' => '1600', 'height' => '1200', 'image' => $this->image, '_token' => $token];
    }

    private function assertNothingHappened(): void
    {
        self::assertSame([], $this->manipulator->censorCalls);
        self::assertSame(0, $this->manipulator->saved);
    }

    public function testGuestIsSentToTheLogin(): void
    {
        $client = $this->client(null);
        $photo = $this->photo();

        $client->request('GET', $this->url($photo));
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        $this->post($client, $photo, $this->valid('egal'));
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
        $this->assertNothingHappened();
    }

    public function testSomeoneElseMayNeitherSeeNorSubmitThePage(): void
    {
        $client = $this->client(self::OTHER);
        $photo = $this->photo();

        $client->request('GET', $this->url($photo));
        self::assertResponseStatusCodeSame(403);

        $this->post($client, $photo, $this->valid('egal'));
        self::assertResponseStatusCodeSame(403);
        $this->assertNothingHappened();
    }

    public function testOwnerSeesTheEditor(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $crawler = $this->page($client, $photo);

        self::assertSelectorExists('[data-controller="photo-censor"]');
        self::assertSelectorExists(sprintf('form[method="post"][action="%s"]', $this->url($photo)));
        self::assertSelectorExists('input[type="hidden"][name="photo_censor[areas]"][data-photo-censor-target="areas"]');
        self::assertSelectorExists('input[type="hidden"][name="photo_censor[width]"][data-photo-censor-target="width"]');
        self::assertNotSame('', (string) $crawler->filter('input[name="photo_censor[_token]"]')->attr('value'));
        self::assertSelectorExists('img[data-photo-censor-target="image"]');
        self::assertSelectorExists('[data-photo-censor-target="overlay"]');
        // Ohne JavaScript laesst sich nichts absenden.
        self::assertSelectorExists('button[type="submit"][data-photo-censor-target="save"][disabled]');
        self::assertSelectorTextContains('h2', 'Foto zensieren');
        // Keine Erklaertexte in der Oberflaeche.
        self::assertSelectorNotExists('.lead');
        self::assertSelectorExists('a[href$="/managephotos"]');
    }

    public function testAdministratorSeesTheEditorOfSomeoneElsesPhoto(): void
    {
        $client = $this->client(self::ADMIN);
        $photo = $this->photo(self::OTHERS_PHOTO);

        $this->page($client, $photo);

        self::assertSelectorExists('[data-controller="photo-censor"]');
        // Fremdes Foto: zurueck auf die Fotoseite, nicht in die eigene Fotoverwaltung.
        self::assertSelectorExists(sprintf('a[href="/photo/%d"]', $photo->getId()));
    }

    public function testPostWithoutTokenIsForbidden(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $fields = $this->valid('unused');
        unset($fields['_token']);

        $this->post($client, $photo, $fields);

        self::assertResponseStatusCodeSame(403);
        $this->assertNothingHappened();
    }

    public function testPostWithWrongTokenIsForbidden(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $this->page($client, $photo);

        $this->post($client, $photo, $this->valid('geraten'));
        self::assertResponseStatusCodeSame(403);

        $this->post($client, $photo, ['areas' => '[]', 'width' => '1600', '_token' => ['kein', 'Text']]);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', $this->url($photo), ['photo_censor' => 'kein Formular']);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', $this->url($photo));
        self::assertResponseStatusCodeSame(403);

        $this->assertNothingHappened();
    }

    public function testTokenOfAnotherPhotoIsForbidden(): void
    {
        $client = $this->client(self::ADMIN);
        $tokenOfAnotherPhoto = $this->token($client, $this->photo(self::OTHERS_PHOTO));

        $this->post($client, $this->photo(), $this->valid($tokenOfAnotherPhoto));

        self::assertResponseStatusCodeSame(403);
        $this->assertNothingHappened();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidInput(): iterable
    {
        $area = ['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10];

        yield 'kein JSON' => [['areas' => '{kaputt', 'width' => '1600']];
        yield 'keine Liste' => [['areas' => '{"x":1}', 'width' => '1600']];
        yield 'keine Flaeche' => [['areas' => '[]', 'width' => '1600']];
        yield 'leeres Feld' => [['areas' => '', 'width' => '1600']];
        yield 'Feld fehlt' => [['width' => '1600']];
        yield '51 Flaechen' => [['areas' => json_encode(array_fill(0, 51, $area)), 'width' => '1600']];
        yield '10000 Flaechen' => [['areas' => json_encode(array_fill(0, 10000, $area)), 'width' => '1600']];
        yield 'negative Lage' => [['areas' => json_encode([['x' => -5] + $area]), 'width' => '1600']];
        yield 'Text statt Zahl' => [['areas' => json_encode([['x' => 'a'] + $area]), 'width' => '1600']];
        yield 'Zahl statt Flaeche' => [['areas' => '[5]', 'width' => '1600']];
        yield 'Flaeche ohne Groesse' => [['areas' => json_encode([['width' => 0] + $area]), 'width' => '1600']];
        yield 'neben dem Bild' => [['areas' => json_encode([['x' => 1600] + $area]), 'width' => '1600']];
        yield 'zu tief verschachtelt' => [['areas' => '[[[[[1]]]]]', 'width' => '1600']];
        yield 'Breite 0' => [['areas' => json_encode([$area]), 'width' => '0']];
        yield 'Breite 10001' => [['areas' => json_encode([$area]), 'width' => '10001']];
        yield 'Breite kein Zahlwort' => [['areas' => json_encode([$area]), 'width' => 'breit']];
        yield 'Breite gebrochen' => [['areas' => json_encode([$area]), 'width' => '800.5']];
        yield 'Breite negativ' => [['areas' => json_encode([$area]), 'width' => '-800']];
        yield 'Breite fehlt' => [['areas' => json_encode([$area])]];
        yield 'Breite als Liste' => [['areas' => json_encode([$area]), 'width' => ['1600']]];
        yield 'Hoehe fehlt' => [['areas' => json_encode([$area]), 'width' => '1600', 'height' => null]];
        yield 'Hoehe 0' => [['areas' => json_encode([$area]), 'width' => '1600', 'height' => '0']];
        yield 'zusaetzliches Feld' => [['areas' => json_encode([$area]), 'width' => '1600', 'mehr' => 'x']];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('invalidInput')]
    public function testInvalidInputIsRefusedWithoutReachingTheImage(array $fields): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $this->post($client, $photo, $fields + ['_token' => $this->token($client, $photo)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-controller="photo-censor"]');
        self::assertSelectorExists('.alert-danger, .invalid-feedback');
        $this->assertNothingHappened();
    }

    public function testValidAreasReachTheManipulatorExactlyOnce(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $this->post($client, $photo, $this->valid($this->token($client, $photo)));

        self::assertResponseStatusCodeSame(303);
        self::assertStringEndsWith('/managephotos', (string) $client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->manipulator->saved);
        self::assertCount(1, $this->manipulator->censorCalls);
        self::assertSame(1600, $this->manipulator->censorCalls[0]['width']);
        self::assertSame(1200, $this->manipulator->censorCalls[0]['height']);
        self::assertEquals(self::AREAS, $this->manipulator->censorCalls[0]['areas']);
        self::assertSame([], $this->manipulator->rotateCalls);

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-success', 'Foto gespeichert.');
    }

    public function testAdministratorReturnsToThePhotoPageOfSomeoneElsesPhoto(): void
    {
        $client = $this->client(self::ADMIN);
        $photo = $this->photo(self::OTHERS_PHOTO);

        $this->post($client, $photo, $this->valid($this->token($client, $photo)));

        self::assertResponseStatusCodeSame(303);
        self::assertSame(sprintf('/photo/%d', $photo->getId()), $client->getResponse()->headers->get('Location'));
        self::assertCount(1, $this->manipulator->censorCalls);
    }

    public function testAreasOutsideTheImageAreAnInputError(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $token = $this->token($client, $photo);
        $this->manipulator->areasOutsideImage = true;

        $this->post($client, $photo, $this->valid($token));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.alert-danger');
        $this->assertNothingHappened();
    }

    /** Die Flaechen gelten fuer das gezeigte Bild, nicht fuer eines, das inzwischen gedreht wurde. */
    public function testAreasForAnImageReplacedMeanwhileAreNotApplied(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $token = $this->token($client, $photo);
        $this->manipulator->onOpen = static function (ManipulateablePhotoInterface $opened): void {
            $opened->setImageName('rotated-meanwhile.jpg');
        };

        $this->post($client, $photo, $this->valid($token));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'Das Foto wurde inzwischen geändert.');
        $this->assertNothingHappened();
    }

    /** Die Seite blieb offen, waehrend das Foto in einem anderen Fenster gedreht wurde. */
    public function testAreasMarkedOnAnOlderImageAreNotApplied(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $fields = $this->valid($this->token($client, $photo));
        $connection = static::getContainer()->get('doctrine')->getConnection();
        $connection->executeStatement('UPDATE photo SET imagename = ? WHERE id = ?', ['rotated-meanwhile.jpg', $photo->getId()]);
        static::getContainer()->get('doctrine')->getManager()->clear();

        try {
            $this->post($client, $photo, $fields);

            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('.alert-danger', 'Das Foto wurde inzwischen geändert.');
            $this->assertNothingHappened();

            // Die Seite zeigt jetzt das neue Bild; darauf markierte Flaechen gelten.
            $fields['image'] = (string) $client->getCrawler()->filter('input[name="photo_censor[image]"]')->attr('value');
            $this->post($client, $photo, $fields);
            self::assertResponseStatusCodeSame(303);
        } finally {
            $connection->executeStatement('UPDATE photo SET imagename = ? WHERE id = ?', [self::PHOTO, $photo->getId()]);
        }
    }

    public function testCensoringIsRateLimited(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $token = $this->token($client, $photo);
        $limiter = $this->limiter(self::OWNER);

        while ($limiter->consume()->isAccepted()) {
        }

        try {
            $this->post($client, $photo, $this->valid($token));

            self::assertResponseStatusCodeSame(429);
            $this->assertNothingHappened();
        } finally {
            $limiter->reset();
        }
    }

    /**
     * Ungueltige Eingaben kosten kein Kontingent — sonst sperrte ein Tippfehler aus.
     */
    public function testInvalidInputDoesNotUseUpTheLimit(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $token = $this->token($client, $photo);

        for ($i = 0; $i < 15; ++$i) {
            $this->post($client, $photo, ['areas' => '[]', 'width' => '1600', '_token' => $token]);
            self::assertResponseStatusCodeSame(422);
        }

        $this->post($client, $photo, $this->valid($token));
        self::assertResponseStatusCodeSame(303);
    }

    public function testDeletedPhotoIsNotFoundForItsOwner(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo(self::DELETED_PHOTO);

        $client->request('GET', $this->url($photo));
        self::assertResponseStatusCodeSame(404);

        $this->post($client, $photo, $this->valid('egal'));
        self::assertResponseStatusCodeSame(404);
        $this->assertNothingHappened();
    }

    public function testPhotoWithoutOriginalFileIsNotFound(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $token = $this->token($client, $photo);
        $this->storage->missing = [self::PHOTO];

        $client->request('GET', $this->url($photo));
        self::assertResponseStatusCodeSame(404);

        $this->post($client, $photo, $this->valid($token));
        self::assertResponseStatusCodeSame(404);
        $this->assertNothingHappened();
    }

    public function testGetNeverChangesAnything(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();

        $client->request('GET', $this->url($photo) . '?' . http_build_query(['photo_censor' => $this->valid($this->token($client, $photo))]));

        self::assertResponseIsSuccessful();
        $this->assertNothingHappened();
    }

    public function testPhotoManagementLinksTheEditorOnlyForPhotosWithAnOriginal(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $managePath = static::getContainer()->get(\App\Criticalmass\Router\ObjectRouterInterface::class)
            ->generate($photo->getRide(), 'caldera_criticalmass_photo_manage');

        $client->request('GET', $managePath);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf('a.dropdown-item[href="%s"]', $this->url($photo)));

        $this->storage->missing = [self::PHOTO];

        $client->request('GET', $managePath);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(sprintf('a[href="%s"]', $this->url($photo)));
    }
}
