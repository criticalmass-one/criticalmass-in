<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Criticalmass\Image\PhotoManipulator\PhotoManipulatorInterface;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Timeline\Item\RidePhotoItem;
use App\Design\DesignChoice;
use App\Entity\Photo;
use App\Entity\Ride;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Tests\Controller\AbstractControllerTestCase;
use Tests\Controller\Photo\Double\FakePhotoStorage;
use Tests\Controller\Photo\Double\RecordingPhotoManipulator;

/**
 * Fotos in der neuen Ansicht: Werkzeuge, Verwaltung, Sichtbarkeit und Verpixelung.
 */
class PhotoToolsTest extends AbstractControllerTestCase
{
    private const string PHOTO = 'hamburg_ride_001.jpg';
    private const string OTHERS_PHOTO = 'hamburg_ride_002.jpg';
    private const string DISABLED_PHOTO = 'berlin_ride_disabled.jpg';
    private const string DELETED_PHOTO = 'hamburg_ride_deleted.jpg';
    private const string OWNER = 'testuser@criticalmass.in';
    private const string OTHER = 'cyclist@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';

    private FakePhotoStorage $storage;
    private RecordingPhotoManipulator $manipulator;

    /** @var list<array<string, mixed>> */
    private array $photoRows = [];

    /** @var list<array<string, mixed>> */
    private array $rideRows = [];

    /** @var list<string> */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['FEATURE_DESIGN_V2'] = 'true';

        static::bootKernel();
        $this->photoRows = $this->connection()->fetchAllAssociative(
            'SELECT id, enabled, deleted, hiddenbymoderation, latitude, longitude, imagename, updatedat FROM photo',
        );
        $this->rideRows = $this->connection()->fetchAllAssociative('SELECT id, featured_photo FROM ride');
        static::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        static::ensureKernelShutdown();
        static::bootKernel();
        $connection = $this->connection();

        foreach ($this->photoRows as $row) {
            foreach (['enabled', 'deleted', 'hiddenbymoderation'] as $flag) {
                $row[$flag] = $row[$flag] ? 'true' : 'false';
            }

            $connection->update('photo', $row, ['id' => $row['id']]);
        }

        foreach ($this->rideRows as $row) {
            $connection->update('ride', $row, ['id' => $row['id']]);
        }

        $connection->executeStatement('UPDATE photo SET coordinates = ST_SetSRID(ST_MakePoint(longitude, latitude), 4326) WHERE latitude IS NOT NULL');
        $connection->executeStatement('UPDATE app_user SET blurgalleries = false');

        foreach ($this->createdFiles as $file) {
            @unlink($file);
        }

        unset($_ENV['FEATURE_DESIGN_V2']);

        parent::tearDown();
    }

    private function client(?string $email = null): KernelBrowser
    {
        static::ensureKernelShutdown();
        $client = static::createClient();
        // Die ersetzten Dienste muessen mehrere Anfragen ueberdauern.
        $client->disableReboot();
        $client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, DesignChoice::V2));

        $this->storage = new FakePhotoStorage();
        $this->manipulator = new RecordingPhotoManipulator();
        static::getContainer()->set(PhotoStorageInterface::class, $this->storage);
        static::getContainer()->set(PhotoManipulatorInterface::class, $this->manipulator);

        if (null !== $email) {
            $this->loginAs($client, $email);
        }

        return $client;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function photo(string $imageName = self::PHOTO): Photo
    {
        $this->manager()->clear();
        $photo = $this->manager()->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);
        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    private function path(Photo|Ride $entity, ?string $route = null): string
    {
        return static::getContainer()->get(ObjectRouterInterface::class)->generate($entity, $route);
    }

    private function open(KernelBrowser $client, string $path): Crawler
    {
        $crawler = $client->request('GET', $path);
        self::assertResponseIsSuccessful($path);
        self::assertSelectorExists('body.cm-v2');

        return $crawler;
    }

    private function managePage(KernelBrowser $client, string $imageName = self::PHOTO): Crawler
    {
        return $this->open($client, $this->path($this->photo($imageName)->getRide(), 'caldera_criticalmass_photo_manage'));
    }

    private function blurGalleriesOf(string $email): void
    {
        $this->connection()->executeStatement('UPDATE app_user SET blurgalleries = true WHERE email = ?', [$email]);
    }

    /** @param list<string> $allowed Filter, die fuer dieses Foto vorkommen duerfen */
    private function assertRenditions(string $html, string $imageName, array $allowed): void
    {
        preg_match_all('#(gallery_photo_[a-z]+)/' . preg_quote($imageName, '#') . '#', $html, $matches);

        self::assertNotSame([], $matches[1], $imageName . ' kommt auf der Seite nicht vor.');
        self::assertSame($allowed, array_values(array_unique($matches[1])));
    }

    public function testGuestsOnlyGetTheBlurredPhotoOnThePhotoPage(): void
    {
        $client = $this->client();
        $this->blurGalleriesOf(self::OWNER);

        $this->open($client, $this->path($this->photo()));

        $this->assertRenditions((string) $client->getResponse()->getContent(), self::PHOTO, ['gallery_photo_blurred']);
        self::assertSelectorNotExists('a[href$="/download"]');

        $client = $this->client(self::OTHER);
        $crawler = $this->open($client, $this->path($this->photo()));
        self::assertStringContainsString('gallery_photo_standard', (string) $crawler->filter('img#photo')->attr('src'));
    }

    public function testGuestsOnlyGetBlurredPhotosOnTheRidePage(): void
    {
        $client = $this->client();
        $this->blurGalleriesOf(self::OWNER);

        $this->open($client, $this->path($this->photo()->getRide()));
        $this->assertRenditions((string) $client->getResponse()->getContent(), self::PHOTO, ['gallery_photo_blurred']);

        $client = $this->client(self::OTHER);
        $crawler = $this->open($client, $this->path($this->photo()->getRide()));
        self::assertCount(0, $crawler->filter('img[src*="gallery_photo_blurred"]'));
    }

    /** Das Timeline-HTML liegt fuer alle gemeinsam im Cache, deshalb gilt dort immer die Fassung fuer Gaeste. */
    public function testTheTimelineAlwaysUsesTheBlurredPhoto(): void
    {
        $this->client();
        $this->blurGalleriesOf(self::OWNER);
        $photo = $this->photo();

        $item = (new RidePhotoItem())->setRide($photo->getRide())->setCounter(1)->addPreviewPhoto($photo)->setRideEnabled(true);
        $item->setUser($photo->getUser())->setDateTime($photo->getRide()->getDateTime());

        $html = static::getContainer()->get('twig')->render('v2/Timeline/Items/ridePhoto.html.twig', ['item' => $item]);

        $this->assertRenditions($html, self::PHOTO, ['gallery_photo_blurred']);
    }

    public function testThePhotoPageLinksToTheToolsForThoseWhoMayEdit(): void
    {
        foreach ([self::OWNER, self::ADMIN] as $email) {
            $client = $this->client($email);
            $photo = $this->photo();
            $crawler = $this->open($client, $this->path($photo));

            self::assertCount(1, $crawler->filter(sprintf('a.cm-btn[href="/photo/%d/censor"]', $photo->getId())), $email);
            self::assertCount(1, $crawler->filter(sprintf('a.cm-btn[href="/photo/%d/place"]', $photo->getId())), $email);
        }

        foreach ([null, self::OTHER] as $email) {
            $crawler = $this->open($this->client($email), $this->path($this->photo()));

            self::assertCount(0, $crawler->filter('a[href$="/censor"], a[href$="/place"]'), (string) $email);
        }

        $client = $this->client(self::OWNER);
        $this->storage->missing = [self::PHOTO];
        $crawler = $this->open($client, $this->path($this->photo()));
        self::assertCount(0, $crawler->filter('a[href$="/censor"]'), 'Ohne Originaldatei gibt es nichts zu zensieren.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function hiddenPhotos(): iterable
    {
        yield 'geloescht' => [self::DELETED_PHOTO, 'Dieses Foto wurde gelöscht.'];
        yield 'deaktiviert' => [self::DISABLED_PHOTO, 'Dieses Foto ist deaktiviert.'];
    }

    #[DataProvider('hiddenPhotos')]
    public function testAdministratorsSeeHiddenPhotosWithANotice(string $imageName, string $notice): void
    {
        $client = $this->client(self::ADMIN);
        $photo = $this->photo($imageName);

        $this->open($client, $this->path($photo));

        self::assertSelectorTextContains('.cm-flash-danger', $notice);
        self::assertSelectorExists('.cm-flash-danger a[href="/moderation/fotos"]');
        self::assertSelectorExists(sprintf('img#photo[src="/photo/%d/hidden-image"]', $photo->getId()));
        self::assertSelectorNotExists('a[href$="/download"]');
        self::assertSelectorNotExists('[data-bs-target="#modal-add-post"], #form-post');

        $client = $this->client(self::OTHER);
        $client->request('GET', $this->path($this->photo(self::DELETED_PHOTO)));
        self::assertResponseStatusCodeSame(404);
    }

    public function testAVisiblePhotoShowsNoNoticeAndTakesComments(): void
    {
        $this->open($this->client(self::ADMIN), $this->path($this->photo()));

        self::assertSelectorNotExists('.cm-flash-danger');
        self::assertSelectorExists('[data-bs-target="#modal-add-post"]');
    }

    /** Der Dialog gibt den Text als HTML aus, der Stadtname kommt von Nutzern. */
    public function testTheCommentHintEscapesTheCityName(): void
    {
        $client = $this->client();
        $photo = $this->photo();
        $city = $photo->getRide()->getCity();
        $name = $city->getCity();
        $this->connection()->executeStatement('UPDATE city SET city = ? WHERE id = ?', ['<img src=x onerror=alert(1)>', $city->getId()]);

        try {
            foreach ([$this->path($photo), $this->path($photo->getRide(), 'caldera_criticalmass_photo_ride_list')] as $path) {
                $this->manager()->clear();
                $crawler = $this->open($client, $path);
                $hints = $crawler->filter('.cm-page [data-modal-hint-text], main [data-modal-hint-text]');
                self::assertGreaterThan(0, $hints->count(), $path);

                foreach ($hints->each(static fn (Crawler $node): string => (string) $node->attr('data-modal-hint-text')) as $text) {
                    self::assertStringNotContainsString('<img', $text, $path);
                }
            }
        } finally {
            $this->connection()->executeStatement('UPDATE city SET city = ? WHERE id = ?', [$name, $city->getId()]);
        }
    }

    public function testManagingAPhotoWorksOnlyThroughTheFormsOnThePage(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $form = fn (string $action, string $extra = ''): Crawler => $this->managePage($client)
            ->filter(sprintf('form[method="post"][action="%s"]%s', $this->path($photo, 'caldera_criticalmass_photo_' . $action), $extra));

        self::assertCount(0, $this->managePage($client)->filter('a[href$="/toggle"], a[href$="/delete"], a[href*="/rotate"], a[href$="/featured"]'));

        $client->submit($form('toggle')->form());
        self::assertResponseRedirects();
        self::assertFalse($this->photo()->isEnabled());

        self::assertSame('Aktivieren', trim($form('toggle')->text()));
        $client->submit($form('toggle')->form());
        self::assertTrue($this->photo()->isEnabled());

        $client->submit($form('featured')->form());
        self::assertResponseRedirects();
        self::assertSame($photo->getId(), $this->photo()->getRide()->getFeaturedPhoto()?->getId());

        $client->submit($form('rotate', ':has(input[value="left"])')->form());
        self::assertResponseRedirects();
        $client->submit($form('rotate', ':has(input[value="right"])')->form());
        self::assertResponseRedirects();
        self::assertCount(2, $this->manipulator->rotateCalls);
        self::assertSame(0, array_sum($this->manipulator->rotateCalls), 'Links und rechts heben sich auf.');

        $client->submit($form('delete')->form());
        self::assertResponseRedirects();
        self::assertTrue($this->photo()->isDeleted());
    }

    public function testAPhotoHiddenByTheModerationHasNoSwitchForItsOwner(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $toggle = sprintf('form[action="%s"]', $this->path($photo, 'caldera_criticalmass_photo_toggle'));

        $this->connection()->update('photo', ['enabled' => 'false'], ['id' => $photo->getId()]);
        $this->manager()->clear();
        self::assertCount(1, $this->managePage($client)->filter($toggle), 'Selbst Ausgeblendetes laesst sich wieder einblenden.');

        $this->connection()->update('photo', ['hiddenbymoderation' => 'true'], ['id' => $photo->getId()]);
        $this->manager()->clear();
        self::assertCount(0, $this->managePage($client)->filter($toggle));
    }

    public function testCensoringSendsTheAreasToTheManipulator(): void
    {
        $client = $this->client(self::OWNER);
        static::getContainer()->get('limiter.photo_censor')->create('user-' . $this->getUser(self::OWNER)->getId())->reset();
        $url = sprintf('/photo/%d/censor', $this->photo()->getId());

        $crawler = $this->open($client, $url);
        self::assertSelectorTextContains('.cm-page-head h1', 'zensieren');
        self::assertSelectorExists('[data-controller="photo-censor"] img[data-photo-censor-target="image"]');

        $form = $crawler->filter('form[name="photo_censor"]')->form();
        $form['photo_censor[areas]'] = (string) json_encode([['x' => 10, 'y' => 20, 'width' => 30, 'height' => 40]]);
        $form['photo_censor[width]'] = '1600';
        $form['photo_censor[height]'] = '1200';
        $client->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertCount(1, $this->manipulator->censorCalls);
        self::assertSame(1, $this->manipulator->saved);

        $client->followRedirect();
        self::assertSelectorTextContains('.cm-flash-success', 'Foto gespeichert.');

        // Eine leere Auswahl kommt mit der Meldung zurueck.
        $client->submit($this->open($client, $url)->filter('form[name="photo_censor"]')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('body.cm-v2 .alert-danger, body.cm-v2 .invalid-feedback');
        self::assertCount(1, $this->manipulator->censorCalls);
    }

    public function testPlacingSavesThePosition(): void
    {
        $client = $this->client(self::OWNER);

        $crawler = $this->open($client, sprintf('/photo/%d/place', $this->photo()->getId()));
        self::assertSelectorTextContains('.cm-page-head h1', 'verorten');
        self::assertSelectorExists('[data-controller="map--photo-place"] [data-map--photo-place-target="map"]');

        $form = $crawler->filter('form[name="photo_coord"]')->form();
        $form['photo_coord[latitude]'] = '53.550123';
        $form['photo_coord[longitude]'] = '9.993456';
        $client->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(53.550123, $this->photo()->getLatitude());
        self::assertSame(9.993456, $this->photo()->getLongitude());

        $client->followRedirect();
        self::assertSelectorTextContains('.cm-flash-success', 'Position gespeichert.');
    }

    public function testRelocatingListsOwnPhotosOnlyAndSavesThem(): void
    {
        $client = $this->client(self::OWNER);
        $photo = $this->photo();
        $url = $this->path($photo->getRide(), 'caldera_criticalmass_photo_relocate');

        self::assertCount(1, $this->managePage($client)->filter(sprintf('a[href="%s"]', $url)));

        $crawler = $this->open($client, $url);
        self::assertSelectorTextContains('.cm-page-head h1', 'Fotos verorten');
        self::assertCount(1, $crawler->filter(sprintf('[data-photo-id="%d"]', $photo->getId())));
        self::assertCount(0, $crawler->filter(sprintf('[data-photo-id="%d"]', $this->photo(self::OTHERS_PHOTO)->getId())));
        self::assertCount(0, $crawler->filter(sprintf('[data-photo-id="%d"]', $this->photo(self::DELETED_PHOTO)->getId())));

        $form = $crawler->filter('form[name="photo_positions"]')->form();
        $form['photo_positions[positions]'] = (string) json_encode([['id' => $photo->getId(), 'latitude' => 53.55, 'longitude' => 9.99]]);
        $client->submit($form);

        self::assertResponseRedirects($url, 303);
        self::assertSame(53.55, $this->photo()->getLatitude());

        $client->followRedirect();
        self::assertSelectorTextContains('.cm-flash-success', 'Positionen gespeichert.');
    }

    public function testSomeoneWithoutPhotosSeesAnEmptyRelocatePage(): void
    {
        $client = $this->client(self::ADMIN);

        $this->open($client, $this->path($this->photo()->getRide(), 'caldera_criticalmass_photo_relocate'));

        self::assertSelectorNotExists('form[name="photo_positions"]');
        self::assertSelectorTextContains('main', 'Keine Fotos.');
    }

    public function testHiddenPhotosAreListedFilteredAndPurged(): void
    {
        $client = $this->client(self::ADMIN);
        $deleted = $this->photo(self::DELETED_PHOTO)->getId();
        $disabled = $this->photo(self::DISABLED_PHOTO)->getId();
        $file = static::getContainer()->getParameter('photo.hidden_directory') . '/photos/' . self::DELETED_PHOTO;
        @mkdir(\dirname($file), 0775, true);
        file_put_contents($file, 'image-bytes');
        $this->createdFiles[] = $file;

        $this->open($client, '/moderation/fotos');
        self::assertSelectorTextContains('.cm-forum-head h1', 'Ausgeblendete Fotos');
        self::assertSelectorExists('#hidden-photo-' . $deleted);
        self::assertSelectorExists('#hidden-photo-' . $disabled);
        self::assertSelectorNotExists('#hidden-photo-' . $this->photo()->getId());
        self::assertSelectorExists('a[href="/moderation/reports"]');

        $crawler = $this->open($client, '/moderation/fotos?status=geloescht');
        self::assertSelectorExists(sprintf('#hidden-photo-%d img', $deleted));
        self::assertSelectorNotExists('#hidden-photo-' . $disabled);

        $form = $crawler->filter(sprintf('#hidden-photo-%d form', $deleted));
        self::assertStringContainsString('confirm-submit', (string) $form->attr('data-controller'));
        $client->submit($form->form());

        self::assertResponseRedirects('/moderation/fotos?status=geloescht');
        self::assertFileDoesNotExist($file);

        $client->followRedirect();
        self::assertSelectorTextContains('.cm-flash-success', 'endgültig gelöscht');
        self::assertSelectorTextContains('#hidden-photo-' . $deleted, 'ohne Dateien');
        self::assertSelectorNotExists(sprintf('#hidden-photo-%d form', $deleted));
    }

    public function testHiddenPhotosAreForAdministratorsOnly(): void
    {
        $client = $this->client(self::OWNER);

        $client->request('GET', '/moderation/fotos');

        self::assertResponseStatusCodeSame(403);
    }
}
