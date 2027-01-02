<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\HiddenPhoto\PhotoVisibilityChanger;
use App\Criticalmass\Image\HiddenPhoto\PublicPhotoImages;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\User;
use App\EventListener\PhotoVisibilityListener;
use App\Repository\PhotoRepository;
use App\Repository\PostRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Imagine\Gd\Imagine as GdImagine;
use League\Flysystem\FilesystemOperator;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Data\DataManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Sicherheitspruefung 21.12.2026, Paket 2 (Sichtbarkeit von Fotos):
 *
 * - F16: Ausblenden/Loeschen raeumt die oeffentlichen Liip-Fassungen weg (ohne
 *   sie zu loeschen), Wieder-Einblenden holt sie zurueck; Vorschauen nicht
 *   oeffentlicher Fotos entstehen nie unter public/media/cache.
 * - F25: Was die Moderation ausgeblendet hat, schaltet der Hochladende nicht
 *   wieder ein.
 * - F13: Ausgeblendete Fotos kommen nicht ueber Kommentare zurueck auf die Timeline.
 * - F27: restrictedPhotoAccess gilt in API, MCP-gleichen Abfragen, Timeline,
 *   Stadtseite und im Liip-Loader.
 */
class PhotoVisibilitySecurityTest extends AbstractControllerTestCase
{
    private const string PUBLIC_PHOTO = 'hamburg_ride_001.jpg';
    private const string PUBLIC_PHOTO_BACKUP = 'hamburg_ride_001_original.jpg';
    private const string OWNER = 'testuser@criticalmass.in';
    private const string DISABLED_PHOTO = 'berlin_ride_disabled.jpg';
    private const string DISABLED_OWNER = 'cyclist@criticalmass.in';

    /** 1x1 PNG, genug fuer Liip und GD. */
    private const string IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /** @var list<string> */
    private array $createdFiles = [];

    /** @var list<string> */
    private array $writtenOriginals = [];

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if ([] !== $this->writtenOriginals) {
            /** @var FilesystemOperator $filesystem */
            $filesystem = static::getContainer()->get('oneup_flysystem.flysystem_photo_photo_filesystem');

            foreach ($this->writtenOriginals as $name) {
                $filesystem->delete($name);
            }
        }

        $connection = static::getContainer()->get('doctrine')->getConnection();
        $connection->executeStatement('UPDATE photo SET enabled = true, deleted = false, hiddenbymoderation = false WHERE imagename <> :disabled AND imagename <> :deleted', ['disabled' => self::DISABLED_PHOTO, 'deleted' => 'hamburg_ride_deleted.jpg']);
        $connection->executeStatement('UPDATE photo SET hiddenbymoderation = false');
        $connection->executeStatement('UPDATE ride SET restrictedphotoaccess = false');

        parent::tearDown();
    }

    // ---------------------------------------------------------------- F16

    public function testHidingMovesPublicRenditionsOutAndShowingBringsThemBack(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $thumb = $this->publicRendition('gallery_photo_thumb', self::PUBLIC_PHOTO, 'thumb');
        $backup = $this->publicRendition('gallery_photo_standard', self::PUBLIC_PHOTO_BACKUP, 'uncensored');
        $hiddenThumb = $this->hiddenRendition('gallery_photo_thumb', self::PUBLIC_PHOTO);
        $hiddenBackup = $this->hiddenRendition('gallery_photo_standard', self::PUBLIC_PHOTO_BACKUP);

        $this->toggle($client, $this->photo(self::PUBLIC_PHOTO));
        self::assertFalse($this->photo(self::PUBLIC_PHOTO)->isEnabled());

        self::assertFileDoesNotExist($thumb, 'nginx lieferte die Fassung des ausgeblendeten Fotos weiter aus');
        self::assertFileDoesNotExist($backup);
        self::assertStringEqualsFile($hiddenThumb, 'thumb', 'Die Fassung darf nicht verloren gehen (einzige Kopie bei ~1.000 Fotos)');
        self::assertStringEqualsFile($hiddenBackup, 'uncensored');

        $this->toggle($client, $this->photo(self::PUBLIC_PHOTO));
        self::assertTrue($this->photo(self::PUBLIC_PHOTO)->isEnabled());

        self::assertStringEqualsFile($thumb, 'thumb');
        self::assertFileDoesNotExist($backup, 'Die Fassung der Sicherung bleibt privat');
        self::assertFileExists($hiddenBackup);
    }

    public function testDeletingMovesPublicRenditionsOut(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $thumb = $this->publicRendition('gallery_photo_large', self::PUBLIC_PHOTO, 'large');
        $this->hiddenRendition('gallery_photo_large', self::PUBLIC_PHOTO);

        $photo = $this->photo(self::PUBLIC_PHOTO);
        $token = $this->tokenFromManagePage($client, $photo, 'caldera_criticalmass_photo_delete');
        $client->request('POST', $this->path($photo, 'caldera_criticalmass_photo_delete'), ['_token' => $token]);

        self::assertTrue($this->photo(self::PUBLIC_PHOTO)->isDeleted());
        self::assertFileDoesNotExist($thumb);
    }

    public function testAnyFlushThatHidesAPhotoMovesItsRenditions(): void
    {
        static::createClient();
        $thumb = $this->publicRendition('gallery_photo_thumb', self::PUBLIC_PHOTO, 'thumb');
        $this->hiddenRendition('gallery_photo_thumb', self::PUBLIC_PHOTO);

        // So wie API (PATCH/DELETE /api/photo/{id}), MCP (update_photo,
        // delete_photo) und Konsolenbefehle: Flag setzen, flush().
        $photo = $this->photo(self::PUBLIC_PHOTO);
        $photo->setEnabled(false);
        $this->entityManager()->flush();

        self::assertFileDoesNotExist($thumb);
    }

    public function testRestrictingARideMovesTheRenditionsOfItsPhotos(): void
    {
        static::createClient();
        $thumb = $this->publicRendition('gallery_photo_thumb', self::PUBLIC_PHOTO, 'thumb');
        $this->hiddenRendition('gallery_photo_thumb', self::PUBLIC_PHOTO);

        $this->photo(self::PUBLIC_PHOTO)->getRide()->setRestrictedPhotoAccess(true);
        $this->entityManager()->flush();

        self::assertFileDoesNotExist($thumb);
    }

    public function testSwitchingACityMovesTheRenditionsOfItsPhotos(): void
    {
        $client = static::createClient();
        $this->keepKernel($client);
        $photo = $this->photo(self::PUBLIC_PHOTO);
        $cityId = (int) $photo->getRide()->getCity()->getId();
        $thumb = $this->publicRendition('gallery_photo_thumb', self::PUBLIC_PHOTO, 'thumb');
        $hiddenThumb = $this->hiddenRendition('gallery_photo_thumb', self::PUBLIC_PHOTO);
        $images = static::getContainer()->get(PublicPhotoImages::class);
        $service = ['HTTP_X_CRITICALMASS_TOKEN' => 'test-service-token', 'CONTENT_TYPE' => 'application/json'];

        try {
            self::assertTrue($images->contains(self::PUBLIC_PHOTO, 'gallery_photo_thumb'));

            $client->request('POST', '/api/hamburg/enabled', [], [], $service, '{"enabled":false}');
            self::assertResponseIsSuccessful();
            self::assertFileDoesNotExist($thumb);
            self::assertStringEqualsFile($hiddenThumb, 'thumb');
            self::assertFalse($images->contains(self::PUBLIC_PHOTO, 'gallery_photo_thumb'));

            $client->request('POST', '/api/hamburg/enabled', [], [], $service, '{"enabled":true}');
            self::assertResponseIsSuccessful();
            self::assertStringEqualsFile($thumb, 'thumb');
            self::assertFileDoesNotExist($hiddenThumb);
        } finally {
            $this->setCityEnabled($cityId, true);
        }
    }

    public function testDisabledPhotoIsNotLoadableForLiipEvenForItsOwner(): void
    {
        $client = static::createClient();
        $this->keepKernel($client);
        $this->useGdWithoutImagick();
        $this->writeOriginal(self::DISABLED_PHOTO);
        $this->loginAs($client, self::DISABLED_OWNER);

        $client->request('GET', '/media/cache/resolve/gallery_photo_thumb/' . self::DISABLED_PHOTO);

        self::assertResponseStatusCodeSame(404);
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_thumb', self::DISABLED_PHOTO));
    }

    public function testTheOwnerSeesTheDisabledPhotoThroughThePrivateRouteOnly(): void
    {
        $client = static::createClient();
        $this->keepKernel($client);
        $this->useGdWithoutImagick();
        $this->writeOriginal(self::DISABLED_PHOTO);
        $photo = $this->photo(self::DISABLED_PHOTO);
        $privateFile = $this->hiddenRendition('gallery_photo_thumb', self::DISABLED_PHOTO);
        $route = sprintf('/photo/%d/image/gallery_photo_thumb', $photo->getId());

        $client->request('GET', $route);
        self::assertResponseStatusCodeSame(404, 'anonym');

        $this->loginAs($client, self::OWNER);
        $client->request('GET', $route);
        self::assertResponseStatusCodeSame(404, 'fremdes Konto');

        $this->loginAs($client, self::DISABLED_OWNER);
        $client->request('GET', $route);
        self::assertResponseIsSuccessful();
        $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringContainsString('max-age=600', $cacheControl, 'Vorschaubilder sollen nicht bei jedem Besuch neu geladen werden');
        self::assertFileExists($privateFile);
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_thumb', self::DISABLED_PHOTO));

        // Die Fotoverwaltung zeigt die Vorschau ueber genau diese Route.
        $photo = $this->photo(self::DISABLED_PHOTO);
        $crawler = $client->request('GET', static::getContainer()->get(ObjectRouterInterface::class)->generate($photo->getRide(), 'caldera_criticalmass_photo_manage'));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('img[src="%s"]', $route)));
        self::assertCount(0, $crawler->filter(sprintf('img[src*="media/cache"][src*="%s"]', self::DISABLED_PHOTO)));
    }

    /**
     * Ein Resolve-Aufruf hat die Pruefung des Loaders bestanden, dann wird das
     * Foto ausgeblendet (Flush, postFlush und zweiter Durchgang laufen durch),
     * und erst danach legt Liip die fertige Fassung ab. Ohne den pruefenden
     * Cache-Resolver bliebe sie dauerhaft unter public/media/cache.
     */
    public function testARenditionStoredAfterThePhotoWasHiddenIsMovedOutAtOnce(): void
    {
        $client = static::createClient();
        $this->keepKernel($client);
        $this->useGdWithoutImagick();
        $this->writeOriginal(self::PUBLIC_PHOTO);
        $public = $this->publicPath('gallery_photo_thumb', self::PUBLIC_PHOTO);
        $this->createdFiles[] = $public;
        $hidden = $this->hiddenRendition('gallery_photo_thumb', self::PUBLIC_PHOTO);
        self::assertFileDoesNotExist($public, 'Rest aus einem frueheren Lauf');

        $container = static::getContainer();
        $binary = $container->get('liip_imagine.data.manager')->find('gallery_photo_thumb', self::PUBLIC_PHOTO);

        $photo = $this->photo(self::PUBLIC_PHOTO);
        $photo->setEnabled(false);
        $this->entityManager()->flush();
        $container->get(PhotoVisibilityListener::class)->sweepAgain();

        $filtered = $container->get('liip_imagine.filter.manager')->applyFilter($binary, 'gallery_photo_thumb');
        $container->get('liip_imagine.cache.manager')->store($filtered, self::PUBLIC_PHOTO, 'gallery_photo_thumb');

        self::assertFileDoesNotExist($public, 'Die nach dem Ausblenden abgelegte Fassung blieb oeffentlich');
        self::assertFileExists($hidden, 'Die Fassung wird verschoben, nicht geloescht');
    }

    public function testARenditionOfAPublicPhotoStaysPublic(): void
    {
        $client = static::createClient();
        $this->keepKernel($client);
        $this->useGdWithoutImagick();
        $this->writeOriginal(self::PUBLIC_PHOTO);
        $public = $this->publicPath('gallery_photo_thumb', self::PUBLIC_PHOTO);
        $this->createdFiles[] = $public;
        $this->hiddenRendition('gallery_photo_thumb', self::PUBLIC_PHOTO);

        $container = static::getContainer();
        $binary = $container->get('liip_imagine.data.manager')->find('gallery_photo_thumb', self::PUBLIC_PHOTO);
        $filtered = $container->get('liip_imagine.filter.manager')->applyFilter($binary, 'gallery_photo_thumb');
        $container->get('liip_imagine.cache.manager')->store($filtered, self::PUBLIC_PHOTO, 'gallery_photo_thumb');

        self::assertFileExists($public);
    }

    /**
     * Die private Route rendert oeffentliche Fotos nicht: Sonst legte jeder
     * anonyme Aufruf eine Dublette unter var/photos-hidden an.
     */
    public function testThePrivateRouteSendsPublicPhotosToTheirPublicAddress(): void
    {
        $client = static::createClient();
        $photo = $this->photo(self::PUBLIC_PHOTO);
        $hidden = $this->hiddenRendition('gallery_photo_large', self::PUBLIC_PHOTO);

        $client->request('GET', sprintf('/photo/%d/image/gallery_photo_large', $photo->getId()));

        self::assertResponseRedirects();
        self::assertStringContainsString('/media/cache/', (string) $client->getResponse()->headers->get('Location'));
        self::assertStringContainsString(self::PUBLIC_PHOTO, (string) $client->getResponse()->headers->get('Location'));
        self::assertFileDoesNotExist($hidden);
    }

    public function testAnonymousVisitorsGetNoRestrictedPhotoThroughThePrivateRoute(): void
    {
        $client = static::createClient();
        $this->keepKernel($client);
        $this->useGdWithoutImagick();
        $this->writeOriginal(self::PUBLIC_PHOTO);
        $photo = $this->photo(self::PUBLIC_PHOTO);
        $this->entityManager()->getConnection()->executeStatement('UPDATE ride SET restrictedphotoaccess = true WHERE id = :id', ['id' => $photo->getRide()->getId()]);
        $this->entityManager()->clear();
        $hidden = $this->hiddenRendition('gallery_photo_thumb', self::PUBLIC_PHOTO);

        $client->request('GET', sprintf('/photo/%d/image/gallery_photo_thumb', $photo->getId()));

        self::assertResponseStatusCodeSame(404);
        self::assertFileDoesNotExist($hidden);
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_thumb', self::PUBLIC_PHOTO));
    }

    public function testAForeignAccountGetsNoDeletedPhotoThroughThePrivateRoute(): void
    {
        $client = static::createClient();
        $photo = $this->photo(self::PUBLIC_PHOTO);
        $this->entityManager()->getConnection()->executeStatement('UPDATE photo SET deleted = true WHERE id = :id', ['id' => $photo->getId()]);
        $this->entityManager()->clear();
        $hidden = $this->hiddenRendition('gallery_photo_thumb', self::PUBLIC_PHOTO);

        $this->loginAs($client, self::DISABLED_OWNER);
        $client->request('GET', sprintf('/photo/%d/image/gallery_photo_thumb', $photo->getId()));

        self::assertResponseStatusCodeSame(404);
        self::assertFileDoesNotExist($hidden);
    }

    /**
     * Fuer den Bestand nach dem Deploy: Der Befehl verschiebt alles, was nicht
     * das aktuelle Bild eines oeffentlichen Fotos ist — auch die Fassungen
     * alter Namen nach dem Zensieren (F17) — und laesst den Rest liegen.
     */
    public function testTheSweepCommandMovesEveryNonPublicRenditionOnly(): void
    {
        $kernel = static::bootKernel();
        $public = $this->publicRendition('gallery_photo_thumb', self::PUBLIC_PHOTO, 'public');
        $backup = $this->publicRendition('gallery_photo_thumb', self::PUBLIC_PHOTO_BACKUP, 'uncensored');
        $disabled = $this->publicRendition('gallery_photo_thumb', self::DISABLED_PHOTO, 'disabled');
        $this->hiddenRendition('gallery_photo_thumb', self::PUBLIC_PHOTO_BACKUP);
        $this->hiddenRendition('gallery_photo_thumb', self::DISABLED_PHOTO);

        $tester = new CommandTester((new Application($kernel))->find('criticalmass:photos:conceal-renditions'));

        $tester->execute(['--dry-run' => true]);
        self::assertFileExists($backup, 'Ein Probelauf verschiebt nichts');

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        self::assertFileExists($public);
        self::assertFileDoesNotExist($backup);
        self::assertFileDoesNotExist($disabled);
        self::assertStringEqualsFile($this->hiddenPath('gallery_photo_thumb', self::PUBLIC_PHOTO_BACKUP), 'uncensored');
        self::assertStringEqualsFile($this->hiddenPath('gallery_photo_thumb', self::DISABLED_PHOTO), 'disabled');
    }

    // ---------------------------------------------------------------- F25

    public function testTheOwnerCannotReenableAPhotoHiddenByTheModeration(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $photo = $this->photo(self::PUBLIC_PHOTO);
        // Token holen, solange das Formular noch angeboten wird.
        $token = $this->tokenFromManagePage($client, $photo, 'caldera_criticalmass_photo_toggle');

        $changer = static::getContainer()->get(PhotoVisibilityChanger::class);
        $changer->setEnabled($photo, false, $this->user('admin@criticalmass.in'), true);
        $this->entityManager()->flush();

        $client->request('POST', $this->path($photo, 'caldera_criticalmass_photo_toggle'), ['_token' => $token]);

        self::assertResponseStatusCodeSame(403);
        $photo = $this->photo(self::PUBLIC_PHOTO);
        self::assertFalse($photo->isEnabled());
        self::assertTrue($photo->isHiddenByModeration());

        $crawler = $client->request('GET', static::getContainer()->get(ObjectRouterInterface::class)->generate($photo->getRide(), 'caldera_criticalmass_photo_manage'));
        self::assertCount(0, $crawler->filter(sprintf('form[action="%s"]', $this->path($photo, 'caldera_criticalmass_photo_toggle'))), 'Kein „Aktivieren“ mehr fuer den Hochladenden');
    }

    public function testTheOwnerMayStillReenableAPhotoHeHidHimself(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $this->toggle($client, $this->photo(self::PUBLIC_PHOTO));
        self::assertFalse($this->photo(self::PUBLIC_PHOTO)->isHiddenByModeration());

        $this->toggle($client, $this->photo(self::PUBLIC_PHOTO));
        self::assertTrue($this->photo(self::PUBLIC_PHOTO)->isEnabled());
    }

    // ---------------------------------------------------------------- F13

    public function testCommentingOnADisabledPhotoIsRefused(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);
        $photo = $this->photo(self::DISABLED_PHOTO);

        $client->request('GET', sprintf('/post/write/photo/%d', $photo->getId()));
        self::assertResponseStatusCodeSame(404);

        $client->request('POST', sprintf('/post/write/photo/%d', $photo->getId()), ['post' => ['message' => 'Hallo']]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testACommentOnAPhotoIsSaved(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);
        $photo = $this->photo(self::PUBLIC_PHOTO);
        $text = 'Kommentar ' . uniqid('', true);

        $crawler = $client->request('GET', $this->path($photo, 'caldera_criticalmass_photo_show_ride'));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter(sprintf('form[action$="/post/write/photo/%d"]', $photo->getId()))->form();
        $form['post[text]'] = $text;
        $client->submit($form);

        self::assertResponseRedirects();
        $connection = $this->entityManager()->getConnection();
        self::assertSame($photo->getId(), $connection->fetchOne('SELECT photo_id FROM post WHERE message = :text', ['text' => $text]));
        $connection->executeStatement('DELETE FROM post WHERE message = :text', ['text' => $text]);
    }

    public function testPhotosOfADisabledCityTakeNoComments(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);
        $photo = $this->photo(self::PUBLIC_PHOTO);
        $url = sprintf('/post/write/photo/%d', $photo->getId());
        $cityId = (int) $photo->getRide()->getCity()->getId();

        $client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $this->setCityEnabled($cityId, false);

        try {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
        } finally {
            $this->setCityEnabled($cityId, true);
        }
    }

    private function setCityEnabled(int $cityId, bool $enabled): void
    {
        $this->entityManager()->getConnection()->executeStatement(
            'UPDATE city SET enabled = :enabled WHERE id = :id',
            ['enabled' => $enabled, 'id' => $cityId],
            ['enabled' => ParameterType::BOOLEAN],
        );
        $this->entityManager()->clear();
    }

    public function testCommentsOnHiddenPhotosStayOffTheTimeline(): void
    {
        static::createClient();
        $restricted = $this->photo('hamburg_ride_002.jpg');
        $restricted->getRide()->setRestrictedPhotoAccess(true);
        $disabled = $this->entityManager()->getRepository(Photo::class)->findOneBy(['imageName' => self::DISABLED_PHOTO]);
        $author = $this->entityManager()->getRepository(User::class)->findOneBy(['email' => self::OWNER]);

        $posts = [];

        foreach ([$disabled, $restricted] as $photo) {
            $post = new Post();
            $post->setPhoto($photo)->setUser($author)->setText('Kommentar')->setDateTime(new \DateTime());
            $this->entityManager()->persist($post);
            $posts[] = $post;
        }

        $this->entityManager()->flush();

        try {
            $found = array_map(static fn (Post $post): int => (int) $post->getId(), static::getContainer()->get(PostRepository::class)->findForTimelinePhotoCommentCollector());

            foreach ($posts as $post) {
                self::assertNotContains($post->getId(), $found);
            }
        } finally {
            foreach ($posts as $post) {
                $this->entityManager()->remove($post);
            }

            $this->entityManager()->flush();
        }
    }

    // ---------------------------------------------------------------- F27

    public function testRestrictedRidePhotosStayOutOfEveryPublicOutput(): void
    {
        $client = static::createClient();
        $this->keepKernel($client);
        $this->useGdWithoutImagick();
        $this->writeOriginal(self::PUBLIC_PHOTO);

        $photo = $this->photo(self::PUBLIC_PHOTO);
        $ride = $photo->getRide();
        $photoId = $photo->getId();
        $this->entityManager()->getConnection()->executeStatement('UPDATE ride SET restrictedphotoaccess = true WHERE id = :id', ['id' => $ride->getId()]);
        $this->entityManager()->clear();

        $router = static::getContainer()->get(ObjectRouterInterface::class);
        $ride = $this->entityManager()->find(Ride::class, $ride->getId());

        $client->request('GET', $router->generate($ride, 'caldera_criticalmass_rest_photo_ridelist'));
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode((string) $client->getResponse()->getContent(), true));

        $client->request('GET', '/api/photo?size=100');
        self::assertNotContains($photoId, array_column(json_decode((string) $client->getResponse()->getContent(), true), 'id'));

        $client->request('GET', sprintf('/api/photo/%d', $photoId));
        self::assertResponseStatusCodeSame(404);

        /** @var PhotoRepository $repository */
        $repository = static::getContainer()->get(PhotoRepository::class);
        self::assertNotContains($photoId, array_map(static fn (Photo $p): int => (int) $p->getId(), $repository->findSomePhotos(100)));
        self::assertNotContains($photoId, array_map(static fn (Photo $p): int => (int) $p->getId(), $repository->findForTimelineRidePhotoCollector()));

        try {
            static::getContainer()->get('liip_imagine.data.manager')->find('gallery_photo_thumb', self::PUBLIC_PHOTO);
            self::fail('Liip rendered a photo of a ride with restricted photo access');
        } catch (NotLoadableException) {
            $this->addToAssertionCount(1);
        }

        // Angemeldet bleibt die Galerie erreichbar, die Vorschau kommt privat.
        $this->loginAs($client, 'cyclist@criticalmass.in');
        $crawler = $client->request('GET', $router->generate($ride, 'caldera_criticalmass_photo_ride_list'));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('img[src="/photo/%d/image/gallery_photo_thumb"]', $photoId)));

        $client->request('GET', sprintf('/photo/%d/image/gallery_photo_thumb', $photoId));
        self::assertResponseIsSuccessful();
        $this->createdFiles[] = $this->hiddenPath('gallery_photo_thumb', self::PUBLIC_PHOTO);
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_thumb', self::PUBLIC_PHOTO));
    }

    /**
     * /api/photo filtert eingeschraenkte Touren in der Abfrage, nicht danach:
     * Eine Seite mit size=N hat N Eintraege, solange es genug oeffentliche
     * Fotos gibt (activity liest so den Fotowert einer Stadt).
     */
    public function testThePhotoApiKeepsItsPageSizeWhenRestrictedPhotosAreLeftOut(): void
    {
        $client = static::createClient();
        $connection = $this->entityManager()->getConnection();
        $firstRideId = $connection->fetchOne('SELECT ride_id FROM photo WHERE enabled = true AND deleted = false AND ride_id IS NOT NULL ORDER BY id ASC LIMIT 1');
        $connection->executeStatement('UPDATE ride SET restrictedphotoaccess = true WHERE id = :id', ['id' => $firstRideId]);
        $restrictedIds = array_map('intval', $connection->fetchFirstColumn('SELECT id FROM photo WHERE ride_id = :id', ['id' => $firstRideId]));
        $visible = (int) $connection->fetchOne('SELECT count(*) FROM photo p LEFT JOIN ride r ON r.id = p.ride_id WHERE p.enabled = true AND p.deleted = false AND (r.restrictedphotoaccess IS NULL OR r.restrictedphotoaccess = false)');
        self::assertGreaterThanOrEqual(2, $visible, 'Fixtures brauchen zwei oeffentliche Fotos');

        $client->request('GET', '/api/photo?size=2&orderBy=id&orderDirection=asc');
        self::assertResponseIsSuccessful();
        $ids = array_column(json_decode((string) $client->getResponse()->getContent(), true), 'id');

        self::assertCount(2, $ids);
        self::assertSame([], array_intersect($ids, $restrictedIds));
    }

    // ---------------------------------------------------------------- helpers

    private function toggle(KernelBrowser $client, Photo $photo): void
    {
        $token = $this->tokenFromManagePage($client, $photo, 'caldera_criticalmass_photo_toggle');
        $client->request('POST', $this->path($photo, 'caldera_criticalmass_photo_toggle'), ['_token' => $token]);
        self::assertResponseRedirects();
    }

    private function tokenFromManagePage(KernelBrowser $client, Photo $photo, string $route): string
    {
        $managePath = static::getContainer()->get(ObjectRouterInterface::class)->generate($photo->getRide(), 'caldera_criticalmass_photo_manage');
        $crawler = $client->request('GET', $managePath);
        self::assertResponseIsSuccessful();

        $field = $crawler->filter(sprintf('form[method="post"][action="%s"] input[name="_token"]', $this->path($photo, $route)));
        self::assertGreaterThan(0, $field->count(), sprintf('Kein Formular fuer %s', $route));

        return (string) $field->first()->attr('value');
    }

    private function path(Photo $photo, string $route): string
    {
        return static::getContainer()->get(ObjectRouterInterface::class)->generate($photo, $route);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function photo(string $imageName): Photo
    {
        $this->entityManager()->clear();
        $photo = $this->entityManager()->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);
        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    private function user(string $email): User
    {
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function publicRendition(string $filter, string $name, string $content): string
    {
        $path = $this->publicPath($filter, $name);
        self::assertFileDoesNotExist($path, 'Rest aus einem frueheren Lauf');

        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0777, true);
        }

        file_put_contents($path, $content);
        $this->createdFiles[] = $path;

        return $path;
    }

    /** Merkt die private Datei zum Aufraeumen vor und gibt ihren Pfad zurueck. */
    private function hiddenRendition(string $filter, string $name): string
    {
        $path = $this->hiddenPath($filter, $name);
        $this->createdFiles[] = $path;

        return $path;
    }

    private function publicPath(string $filter, string $name): string
    {
        return sprintf('%s/public/media/cache/%s/%s', static::getContainer()->getParameter('kernel.project_dir'), $filter, $name);
    }

    private function hiddenPath(string $filter, string $name): string
    {
        return sprintf('%s/media/cache/%s/%s', static::getContainer()->getParameter('photo.hidden_directory'), $filter, $name);
    }

    private function writeOriginal(string $name): void
    {
        /** @var FilesystemOperator $filesystem */
        $filesystem = static::getContainer()->get('oneup_flysystem.flysystem_photo_photo_filesystem');

        if ($filesystem->fileExists($name)) {
            return;
        }

        $filesystem->write($name, (string) base64_decode(self::IMAGE));
        $this->writtenOriginals[] = $name;
    }

    private function useGdWithoutImagick(): void
    {
        if (extension_loaded('imagick')) {
            return;
        }

        if (!extension_loaded('gd')) {
            self::markTestSkipped('Weder Imagick noch GD vorhanden.');
        }

        static::getContainer()->set('liip_imagine.imagick', new GdImagine());
    }

    /** Der Austausch gegen GD ueberlebt nur ohne Neustart des Kernels zwischen den Anfragen. */
    private function keepKernel(KernelBrowser $client): void
    {
        $client->disableReboot();
    }
}
