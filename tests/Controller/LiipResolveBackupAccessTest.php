<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Photo;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Imagine\Gd\Imagine as GdImagine;
use Liip\ImagineBundle\Imagine\Data\DataManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * F2 der Sicherheitspruefung vom 21.12.2026: Ueber die oeffentliche und
 * unsignierte Route /media/cache/resolve/{filter}/{path} rendert Liip jede
 * Datei aus dem Speicher des Filters. Fuer die Galerie-Filter war das auch die
 * Sicherung des unbearbeiteten Originals (backupName) — ein zensiertes Foto
 * liess sich so unzensiert abrufen.
 *
 * Die Tests laufen ueber Liips DataManager und, fuer die Route, ueber den
 * ImagineController mit der echten Loader-Kette — also ueber genau die
 * Loader-Registrierung, die jeder Filter in Produktion nutzt. Fehlt Imagick
 * (lokal, frueher auch in der CI), tauscht {@see self::useGdWithoutImagick()}
 * nur die Imagine-Implementierung gegen GD; Zugriffspruefung, Loader und
 * Controller bleiben dieselben.
 */
class LiipResolveBackupAccessTest extends WebTestCase
{
    /** 1x1 PNG, genug fuer Liips MIME-Pruefung. */
    private const IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private const GALLERY_FILTERS = ['gallery_photo_thumb', 'gallery_photo_standard', 'gallery_photo_large', 'gallery_photo_blurred'];

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private FilesystemOperator $photoFilesystem;
    private Photo $editedPhoto;
    private string $backupName;
    private ?string $previousBackupName;

    /** @var list<string> */
    private array $writtenFiles = [];

    /** @var list<string> */
    private array $renderedCacheFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->useGdWithoutImagick();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
        $this->photoFilesystem = static::getContainer()->get('oneup_flysystem.flysystem_photo_photo_filesystem');

        $this->editedPhoto = $this->photoByImageName('hamburg_ride_001.jpg');
        $this->previousBackupName = $this->editedPhoto->getBackupName();
        $this->backupName = sprintf('f2-backup-%s.jpg', bin2hex(random_bytes(6)));
        $this->editedPhoto->setBackupName($this->backupName);
        $this->entityManager->flush();

        foreach (['hamburg_ride_001.jpg', 'berlin_ride_disabled.jpg', 'hamburg_ride_deleted.jpg', $this->backupName, 'f2-orphan.jpg'] as $name) {
            $this->writeImage($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->renderedCacheFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        foreach ($this->writtenFiles as $name) {
            $this->photoFilesystem->delete($name);
        }

        $photo = $this->entityManager->find(Photo::class, $this->editedPhoto->getId());
        $photo?->setBackupName($this->previousBackupName);
        $photo?->getUser()?->setBlurGalleries(false);
        $this->entityManager->flush();

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function galleryFilterProvider(): array
    {
        return array_combine(self::GALLERY_FILTERS, array_map(static fn (string $filter): array => [$filter], self::GALLERY_FILTERS));
    }

    /** @return array<string, array{string}> */
    public static function unwatermarkedGalleryFilterProvider(): array
    {
        return ['gallery_photo_thumb' => ['gallery_photo_thumb'], 'gallery_photo_blurred' => ['gallery_photo_blurred']];
    }

    #[DataProvider('galleryFilterProvider')]
    public function testCurrentImageOfAnActivePhotoIsLoadable(string $filter): void
    {
        self::assertInstanceOf(BinaryInterface::class, $this->dataManager()->find($filter, 'hamburg_ride_001.jpg'));
        // So reichen PhotoCache und der Twig-Filter den Pfad weiter.
        self::assertInstanceOf(BinaryInterface::class, $this->dataManager()->find($filter, '/hamburg_ride_001.jpg'));
    }

    #[DataProvider('galleryFilterProvider')]
    public function testBackupOfTheUneditedOriginalIsNotLoadable(string $filter): void
    {
        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find($filter, $this->backupName);
    }

    public function testOrphanedFileInThePhotoStorageIsNotLoadable(): void
    {
        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find('gallery_photo_large', 'f2-orphan.jpg');
    }

    public function testDeletedPhotoIsNotLoadableEvenForAnAdmin(): void
    {
        $this->actAs('admin@criticalmass.in');

        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find('gallery_photo_thumb', 'hamburg_ride_deleted.jpg');
    }

    public function testDisabledPhotoIsNotLoadableForAnonymousVisitors(): void
    {
        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find('gallery_photo_thumb', 'berlin_ride_disabled.jpg');
    }

    public function testDisabledPhotoIsNotLoadableForOtherUsers(): void
    {
        $this->actAs('testuser@criticalmass.in');

        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find('gallery_photo_thumb', 'berlin_ride_disabled.jpg');
    }

    /**
     * Auch nicht fuer Eigentuemer und Administratoren: Liip legte die Fassung
     * unter public/media/cache ab, und nginx lieferte sie danach jedem aus
     * (F16). Ihre Vorschau kommt ueber die private Bildroute.
     */
    public function testDisabledPhotoIsNotLoadableEvenForOwnerAndAdmin(): void
    {
        foreach (['cyclist@criticalmass.in', 'admin@criticalmass.in'] as $email) {
            $this->actAs($email);

            try {
                $this->dataManager()->find('gallery_photo_thumb', 'berlin_ride_disabled.jpg');
                self::fail(sprintf('Disabled photo was loadable for %s', $email));
            } catch (NotLoadableException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[DataProvider('galleryFilterProvider')]
    public function testResolveRouteAnswersBackupWith404(string $filter): void
    {
        $this->renderedCacheFiles[] = $this->cacheFile($filter, $this->backupName);
        $this->client->request('GET', sprintf('/media/cache/resolve/%s/%s', $filter, $this->backupName));

        self::assertResponseStatusCodeSame(404);
        self::assertFileDoesNotExist($this->cacheFile($filter, $this->backupName));
    }

    public function testResolveRouteAnswersOrphanWith404(): void
    {
        $this->renderedCacheFiles[] = $this->cacheFile('gallery_photo_large', 'f2-orphan.jpg');
        $this->client->request('GET', '/media/cache/resolve/gallery_photo_large/f2-orphan.jpg');

        self::assertResponseStatusCodeSame(404);
        self::assertFileDoesNotExist($this->cacheFile('gallery_photo_large', 'f2-orphan.jpg'));
    }

    /**
     * Gegenprobe: Das aktuelle Bild eines aktiven Fotos muss ueber die Route
     * weiter gerendert werden, sonst lieferte jedes noch nicht gecachte
     * Vorschaubild auf Galerie, Startseite und Profil eine 404.
     *
     * Nur Filter ohne Wasserzeichen: public/images/ ist nicht versioniert, in
     * Tests und CI fehlt criticalmass.png. Dass auch standard/large ueber den
     * pruefenden Loader das aktuelle Bild finden, zeigt
     * testCurrentImageOfAnActivePhotoIsLoadable ueber den DataManager.
     */
    #[DataProvider('unwatermarkedGalleryFilterProvider')]
    public function testResolveRouteRendersTheCurrentImageOfAnActivePhoto(string $filter): void
    {
        if ('gallery_photo_blurred' === $filter) {
            // Die verschleierte Fassung zeigt die Seite nur bei dieser Einstellung.
            $this->blurGalleriesOfThePhotographer(true);
        }

        $cacheFile = $this->cacheFile($filter, 'hamburg_ride_001.jpg');
        self::assertFileDoesNotExist($cacheFile, 'Eine Fassung aus einem frueheren Lauf verfaelscht den Test');
        $this->renderedCacheFiles[] = $cacheFile;

        $this->client->request('GET', sprintf('/media/cache/resolve/%s/hamburg_ride_001.jpg', $filter));

        self::assertResponseRedirects();
        self::assertStringEndsWith(sprintf('/media/cache/%s/hamburg_ride_001.jpg', $filter), (string) $this->client->getResponse()->headers->get('Location'));
        self::assertFileExists($cacheFile);
    }

    /** Was keine Seite verlinkt, berechnet die Route nicht; vorhandene Fassungen liefert sie weiter. */
    public function testResolveRouteOnlyRendersLinkedRenditions(): void
    {
        foreach (['gallery_photo_large', 'gallery_photo_blurred'] as $filter) {
            $cacheFile = $this->cacheFile($filter, 'hamburg_ride_001.jpg');
            self::assertFileDoesNotExist($cacheFile, 'Eine Fassung aus einem frueheren Lauf verfaelscht den Test');
            $this->renderedCacheFiles[] = $cacheFile;

            $this->client->request('GET', sprintf('/media/cache/resolve/%s/hamburg_ride_001.jpg', $filter));
            self::assertResponseStatusCodeSame(404);
            self::assertFileDoesNotExist($cacheFile);

            (new Filesystem())->dumpFile($cacheFile, 'stored');
            $this->client->request('GET', sprintf('/media/cache/resolve/%s/hamburg_ride_001.jpg', $filter));
            self::assertResponseRedirects();
            self::assertStringEqualsFile($cacheFile, 'stored');
        }
    }

    /**
     * Einwand zu #1674: Das RenditionGate merkte sich die Ablehnung durch die
     * Zugriffsregel einen Tag lang. Ein Foto, das nach einem Abruf wieder
     * eingeblendet wurde, bekam so bis zu 24 h keine Fassung.
     */
    public function testAPhotoEnabledAfterARefusedResolveIsRenderedRightAway(): void
    {
        $this->client->disableReboot();
        // Wie in Produktion ein Pool, den das Zuruecksetzen der Dienste zwischen
        // zwei Anfragen nicht leert (der Array-Pool der Testumgebung schon).
        $poolDirectory = sys_get_temp_dir() . '/cm-image-failures-' . bin2hex(random_bytes(4));
        static::getContainer()->set('cache.image_failures', new TraceableAdapter(new FilesystemAdapter('', 0, $poolDirectory)));
        $filter = 'gallery_photo_thumb';
        $name = 'berlin_ride_disabled.jpg';
        $cacheFile = $this->cacheFile($filter, $name);
        $this->renderedCacheFiles[] = $cacheFile;

        $this->client->request('GET', sprintf('/media/cache/resolve/%s/%s', $filter, $name));
        self::assertResponseStatusCodeSame(404);

        $photo = $this->photoByImageName($name);
        $photo->setEnabled(true);
        $this->entityManager->flush();

        try {
            $this->client->request('GET', sprintf('/media/cache/resolve/%s/%s', $filter, $name));

            self::assertResponseRedirects();
            self::assertFileExists($cacheFile);
        } finally {
            $photo = $this->photoByImageName($name);
            $photo->setEnabled(false);
            $this->entityManager->flush();
            (new Filesystem())->remove($poolDirectory);
        }
    }

    /**
     * Jeder Filter muss ueber einen pruefenden Loader laden. Ein neuer Filter
     * mit dem rohen *_flysystem_loader oeffnete die Luecke wieder.
     */
    public function testEveryFilterSetUsesAGuardedLoader(): void
    {
        /** @var array<string, array{data_loader?: string|null}> $filterSets */
        $filterSets = static::getContainer()->getParameter('liip_imagine.filter_sets');

        self::assertNotEmpty($filterSets);

        foreach ($filterSets as $name => $filterSet) {
            self::assertMatchesRegularExpression('/_guarded_loader$/', (string) ($filterSet['data_loader'] ?? ''), sprintf('Filter "%s"', $name));
        }
    }

    public function testOtherStoragesOnlyServeRegisteredImages(): void
    {
        $cases = [
            'user_profile_photo_small' => 'oneup_flysystem.flysystem_user_photo_filesystem',
            'city_image_wide' => 'oneup_flysystem.flysystem_city_image_filesystem',
            'ride_image_wide' => 'oneup_flysystem.flysystem_ride_image_filesystem',
            'frontpage_teaser_large' => 'oneup_flysystem.flysystem_frontpage_teaser_filesystem',
        ];

        foreach ($cases as $filter => $filesystemId) {
            /** @var FilesystemOperator $filesystem */
            $filesystem = static::getContainer()->get($filesystemId);
            $name = sprintf('f2-unregistered-%s.jpg', bin2hex(random_bytes(6)));
            $filesystem->write($name, (string) base64_decode(self::IMAGE));

            try {
                $this->dataManager()->find($filter, $name);
                self::fail(sprintf('Filter "%s" rendered an unregistered file', $filter));
            } catch (NotLoadableException) {
                $this->addToAssertionCount(1);
            } finally {
                $filesystem->delete($name);
            }
        }
    }

    public function testRegisteredProfilePhotoIsLoadable(): void
    {
        /** @var FilesystemOperator $filesystem */
        $filesystem = static::getContainer()->get('oneup_flysystem.flysystem_user_photo_filesystem');
        $user = $this->user('cyclist@criticalmass.in');
        $previous = $user->getImageName();
        $name = sprintf('f2-profile-%s.jpg', bin2hex(random_bytes(6)));

        $filesystem->write($name, (string) base64_decode(self::IMAGE));
        $user->setImageName($name);
        $this->entityManager->flush();

        try {
            self::assertInstanceOf(BinaryInterface::class, $this->dataManager()->find('user_profile_photo_small', $name));
        } finally {
            $user->setImageName($previous);
            $this->entityManager->flush();
            $filesystem->delete($name);
        }
    }

    /**
     * Liips DataManager: Er waehlt den Loader ueber den Namen aus dem Tag
     * liip_imagine.binary.loader — ein falsch registrierter Loader fiele hier auf.
     */
    private function dataManager(): DataManager
    {
        /** @var DataManager $dataManager */
        $dataManager = static::getContainer()->get('liip_imagine.data.manager');

        return $dataManager;
    }

    /**
     * Ohne Imagick laesst sich Liips Imagine-Dienst nicht bauen, und an ihm
     * haengen DataManager (ueber den RemoteStreamLoader) und FilterManager.
     * Dann rendert GD; die Kette Route → DataManager → pruefender Loader bleibt
     * unveraendert.
     */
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

    private function blurGalleriesOfThePhotographer(bool $blur): void
    {
        $photographer = $this->editedPhoto->getUser();
        self::assertInstanceOf(User::class, $photographer);
        $photographer->setBlurGalleries($blur);
        $this->entityManager->flush();
    }

    private function cacheFile(string $filter, string $name): string
    {
        return sprintf('%s/public/media/cache/%s/%s', static::getContainer()->getParameter('kernel.project_dir'), $filter, $name);
    }

    private function actAs(string $email): void
    {
        $user = $this->user($email);

        static::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function user(string $email): User
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, sprintf('Fixture-Nutzer %s fehlt', $email));

        return $user;
    }

    private function photoByImageName(string $imageName): Photo
    {
        $photo = $this->entityManager->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);
        self::assertInstanceOf(Photo::class, $photo, sprintf('Fixture-Foto %s fehlt', $imageName));

        return $photo;
    }

    private function writeImage(string $name): void
    {
        if ($this->photoFilesystem->fileExists($name)) {
            return;
        }

        $this->photoFilesystem->write($name, (string) base64_decode(self::IMAGE));
        $this->writtenFiles[] = $name;
    }
}
