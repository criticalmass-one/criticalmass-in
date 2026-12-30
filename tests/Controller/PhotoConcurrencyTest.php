<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\HiddenPhoto\PhotoFilePurger;
use App\Criticalmass\Image\HiddenPhoto\PhotoVisibilityChanger;
use App\Criticalmass\Image\HiddenPhoto\PrivatePhotoRenderer;
use App\Criticalmass\Image\HiddenPhoto\PublicPhotoImages;
use App\Criticalmass\Image\PhotoUpdate\LockedPhotoUpdater;
use App\Criticalmass\Imagine\Rendition\RenditionGate;
use App\Entity\Photo;
use App\Entity\User;
use App\EventListener\PhotoVisibilityListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\ORM\EntityManagerInterface;
use Imagine\Gd\Imagine as GdImagine;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Zwei Anfragen aendern dasselbe Foto. Die zweite spielt eine eigene Datenbankverbindung:
 * Das geladene Foto kennt ihre Aenderung nicht.
 */
final class PhotoConcurrencyTest extends AbstractControllerTestCase
{
    private const string PHOTO = 'hamburg_ride_001.jpg';
    private const string OWNER = 'testuser@criticalmass.in';

    /** 1x1 PNG, genug fuer Liip und GD. */
    private const string IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private KernelBrowser $client;

    /** @var array<string, mixed> */
    private array $original;

    private Connection $other;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->other = DriverManager::getConnection($this->manager()->getConnection()->getParams());
        $row = $this->other->fetchAssociative('SELECT * FROM photo WHERE imagename = ?', [self::PHOTO]);
        self::assertIsArray($row);
        $this->original = $row;
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        $columns = array_keys($this->original);
        $this->other->executeStatement(
            sprintf('UPDATE photo SET %s WHERE id = :id', implode(', ', array_map(static fn (string $column): string => sprintf('%1$s = :%1$s', $column), $columns))),
            array_map(static fn (mixed $value): mixed => \is_bool($value) ? ($value ? 'true' : 'false') : $value, $this->original),
        );
        $this->other->close();

        parent::tearDown();
    }

    public function testShowingRespectsAModerationDecisionMadeInTheMeantime(): void
    {
        $this->elsewhere('enabled = false');
        $photo = $this->photo();
        $this->elsewhere('hiddenbymoderation = true');

        try {
            $this->service(LockedPhotoUpdater::class)->update($photo, fn (Photo $photo) => $this->service(PhotoVisibilityChanger::class)->setEnabled($photo, true, $photo->getUser(), false));
            self::fail('Die Entscheidung der Moderation gilt.');
        } catch (AccessDeniedException) {
        }

        self::assertFalse((bool) $this->column('enabled'));
    }

    public function testAnUpdateHoldsTheRowUntilItIsSaved(): void
    {
        $this->other->executeStatement("SET lock_timeout = '200ms'");
        $blocked = false;

        $this->service(LockedPhotoUpdater::class)->update($this->photo(), function () use (&$blocked): void {
            try {
                $this->elsewhere('deleted = true');
            } catch (DBALException) {
                $blocked = true;
            }
        });

        self::assertTrue($blocked);
        $this->elsewhere('deleted = true');
        self::assertTrue((bool) $this->column('deleted'));
    }

    /** Auch ein Weg, der nur Flag und flush() benutzt, holt keine Fassung eines geloeschten Fotos zurueck. */
    public function testRenditionsStayPrivateWhenThePhotoWasDeletedInTheMeantime(): void
    {
        $this->elsewhere('enabled = false');
        $photo = $this->photo();
        $hidden = $this->file($this->hiddenDirectory('media/cache/gallery_photo_thumb'), self::PHOTO);
        $public = $this->projectFile('public/media/cache/gallery_photo_thumb', self::PHOTO);
        $this->elsewhere('deleted = true');

        $photo->setEnabled(true);
        $this->manager()->flush();

        self::assertFileDoesNotExist($public);
        self::assertFileExists($hidden);
    }

    public function testTheSecondPassLeavesAPhotoPublicThatWasShownAgain(): void
    {
        $photo = $this->photo();
        $photo->setEnabled(false);
        $this->manager()->flush();

        $this->elsewhere('enabled = true');
        $public = $this->file($this->projectFile('public/media/cache/gallery_photo_thumb'), self::PHOTO);
        $this->files[] = $this->hiddenDirectory('media/cache/gallery_photo_thumb/' . self::PHOTO);
        $this->service(PhotoVisibilityListener::class)->sweepAgain();

        self::assertFileExists($public);
    }

    /** Eine Bearbeitung hat das Bild ersetzt, nachdem die Loeschung das Foto geladen hat. */
    public function testPurgingRemovesTheFilesOfTheCurrentImage(): void
    {
        $photo = $this->photo();
        $this->elsewhere("deleted = true, imagename = 'concurrency-new.jpg', backupname = 'concurrency-backup.jpg'");
        $directory = $this->hiddenDirectory('photos');
        $files = [$this->file($directory, 'concurrency-new.jpg'), $this->file($directory, 'concurrency-backup.jpg')];

        $removed = $this->service(PhotoFilePurger::class)->purge($photo, $this->user('admin@criticalmass.in'));

        self::assertSame(2, $removed);

        foreach ($files as $file) {
            self::assertFileDoesNotExist($file);
        }

        self::assertNotNull($this->column('purged_at'));

        // Spaeter fertige Fassungen verwirft HiddenPhotoCache.
        $images = $this->service(PublicPhotoImages::class);
        self::assertTrue($images->isPurged('concurrency-new.jpg'));
        self::assertFalse($images->isPurged(self::PHOTO), 'Diesen Namen kennt kein Foto mehr.');
        self::assertFalse($images->isPurged('hamburg_ride_002.jpg'));
    }

    public function testThePrivateRouteRendersWithinItsLimitAndStillServesStoredRenditions(): void
    {
        $this->renderWithoutImagick();
        $this->elsewhere('enabled = false');
        $this->file((string) static::getContainer()->getParameter('upload_destination.photo'), self::PHOTO, (string) base64_decode(self::IMAGE));
        $this->files[] = $thumb = $this->hiddenDirectory('media/cache/gallery_photo_thumb/' . self::PHOTO);
        $this->files[] = $standard = $this->hiddenDirectory('media/cache/gallery_photo_standard/' . self::PHOTO);
        $this->files[] = $large = $this->hiddenDirectory('media/cache/gallery_photo_large/' . self::PHOTO);

        $owner = $this->user(self::OWNER);
        $this->loginAs($this->client, self::OWNER);
        $limiter = static::getContainer()->get('limiter.private_image_rendition')->create('user-' . $owner->getId());
        $limiter->reset();

        try {
            $limiter->consume(999);
            $this->requestImage('gallery_photo_thumb');
            self::assertResponseIsSuccessful();
            self::assertFileExists($thumb);

            // Das Kontingent ist leer: Es kommt die vorhandene Fassung, gerechnet wird nicht.
            $this->requestImage('gallery_photo_large');
            self::assertResponseIsSuccessful();
            self::assertFileDoesNotExist($large);

            unlink($thumb);
            $this->requestImage('gallery_photo_standard');
            self::assertResponseStatusCodeSame(429);
            self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
            self::assertFileDoesNotExist($standard);

            // Was schon liegt, zaehlt nicht.
            $this->file(\dirname($thumb), self::PHOTO);
            $this->requestImage('gallery_photo_thumb');
            self::assertResponseIsSuccessful();
        } finally {
            $limiter->reset();
        }
    }

    public function testAnAccountOnlyGetsItsShareOfTheRenderPlaces(): void
    {
        $this->elsewhere('enabled = false');
        $this->loginAs($this->client, self::OWNER);
        $client = 'user-' . $this->user(self::OWNER)->getId();
        $held = [];

        for ($place = 0; $place < RenditionGate::MAX_PER_CLIENT; ++$place) {
            $held[] = $lock = $this->service(LockFactory::class)->createLock('rendition-client-' . hash('xxh128', $client) . '-' . $place);
            self::assertTrue($lock->acquire(false));
        }

        $this->requestImage('gallery_photo_thumb');
        self::assertResponseStatusCodeSame(503);
        self::assertResponseHasHeader('Retry-After');

        array_walk($held, static fn (LockInterface $lock) => $lock->release());
    }

    public function testALogoutWhileAnImageIsRenderedStaysALogout(): void
    {
        $this->elsewhere('enabled = false');
        $this->loginAs($this->client, self::OWNER);
        $this->client->request('GET', '/photos/list');
        self::assertResponseIsSuccessful();

        $started = null;
        $renderer = $this->createStub(PrivatePhotoRenderer::class);
        $renderer->method('render')->willReturnCallback(static function () use (&$started): ?string {
            $session = static::getContainer()->get('request_stack')->getSession();
            $started = $session->isStarted();
            $session->invalidate();

            return null;
        });
        static::getContainer()->set(PrivatePhotoRenderer::class, $renderer);

        $this->requestImage('gallery_photo_thumb');
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($started, 'Waehrend des Rechnens ist die Sitzung frei.');

        $this->client->request('GET', '/photos/list');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function requestImage(string $filter): void
    {
        $this->manager()->clear();
        $this->client->request('GET', sprintf('/photo/%d/image/%s', $this->original['id'], $filter));
    }

    private function elsewhere(string $assignments): void
    {
        $this->other->executeStatement(sprintf('UPDATE photo SET %s WHERE id = ?', $assignments), [$this->original['id']]);
    }

    private function column(string $name): mixed
    {
        return $this->other->fetchOne(sprintf('SELECT %s FROM photo WHERE id = ?', $name), [$this->original['id']]);
    }

    private function photo(): Photo
    {
        $this->manager()->clear();
        $photo = $this->manager()->find(Photo::class, $this->original['id']);
        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    private function user(string $email): User
    {
        $user = $this->manager()->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        return static::getContainer()->get($class);
    }

    private function file(string $directory, string $name, string $content = 'image-bytes'): string
    {
        $file = $directory . '/' . $name;
        self::assertFileDoesNotExist($file, 'Rest aus einem frueheren Lauf');

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }

    private function hiddenDirectory(string $path): string
    {
        return static::getContainer()->getParameter('photo.hidden_directory') . '/' . $path;
    }

    private function projectFile(string $directory, string $name = ''): string
    {
        $path = static::getContainer()->getParameter('kernel.project_dir') . '/' . $directory . ('' === $name ? '' : '/' . $name);

        if ('' !== $name) {
            $this->files[] = $path;
        }

        return $path;
    }

    private function renderWithoutImagick(): void
    {
        if (!\extension_loaded('imagick')) {
            static::getContainer()->set('liip_imagine.imagick', new GdImagine());
        }
    }
}
