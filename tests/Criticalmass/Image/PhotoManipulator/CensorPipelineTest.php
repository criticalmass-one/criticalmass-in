<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Image\HiddenPhoto\PublicPhotoImages;
use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoFileLocator;
use App\Criticalmass\Image\PhotoManipulator\Cache\PhotoCache;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulator;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorage;
use App\Criticalmass\Image\PhotoUpdate\LockedPhotoUpdater;
use App\Entity\Photo;
use App\Repository\PhotoRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Imagine\Gd\Imagine;
use Imagine\Image\Box;
use Imagine\Image\ImagineInterface;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Vich\UploaderBundle\Storage\StorageInterface;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

/**
 * Zensieren von Anfang bis Ende mit den echten Klassen (Manipulator, Speicher,
 * Fassungs-Cache, privater Cache) in einem Wegwerf-Verzeichnis, das wie die
 * Anwendung aufgebaut ist: public/photos, public/media/cache/<filter> und das
 * private Verzeichnis. Nur LiipImagine selbst ist nachgestellt. Jeder Fall
 * laeuft mit jedem vorhandenen Bildtreiber.
 *
 * Geprueft wird, was nach dem Speichern noch wo liegt: Das Bild von vorher darf
 * unter keinem oeffentlichen Pfad mehr erreichbar sein.
 */
#[RequiresPhpExtension('gd')]
final class CensorPipelineTest extends TestCase
{
    private const array FILTERS = ['gallery_photo_thumb', 'gallery_photo_standard', 'gallery_photo_large'];

    private string $root;

    private ImagineInterface $imagine;

    /** @var list<Photo> Was die Datenbank sonst noch an Fotos kennt */
    private array $otherPhotos = [];

    protected function setUp(): void
    {
        $this->root = sprintf('%s/cm-censor-pipeline-%s', sys_get_temp_dir(), bin2hex(random_bytes(6)));

        mkdir($this->root . '/public/photos', 0777, true);
        mkdir($this->root . '/hidden', 0777, true);
    }

    protected function tearDown(): void
    {
        (new SymfonyFilesystem())->remove($this->root);
    }

    /**
     * Regelfall: Das Foto hat laengst eine Sicherung des Originals unter
     * anderem Namen.
     */
    #[DataProvider('drivers')]
    public function testPublicPhotoWithBackupLeavesNoTraceOfTheFormerImage(string $driver): void
    {
        $this->useDriver($driver);

        $original = $this->writeImage('current.jpg');
        copy($this->root . '/public/photos/current.jpg', $this->root . '/public/photos/backup.jpg');
        $this->writeRenditions('public', 'current.jpg');
        $this->writeRenditions('hidden', 'current.jpg');

        $photo = $this->photo('current.jpg', 'backup.jpg', enabled: true);

        $newName = $this->censor($photo);

        self::assertSame($newName, $photo->getImageName());
        self::assertSame('backup.jpg', $photo->getBackupName());

        // Vom abgeloesten Bild ist nichts uebrig: weder die Datei noch eine Fassung.
        self::assertSame([], $this->filesNamed('current.jpg'));

        // Die Sicherung ist das unveraenderte Original und hat keine oeffentliche Fassung.
        self::assertSame($original, file_get_contents($this->root . '/public/photos/backup.jpg'));
        self::assertSame(['public/photos/backup.jpg'], $this->filesNamed('backup.jpg'));

        // Das neue Bild liegt mit allen drei Fassungen vor.
        self::assertSame([
            'public/media/cache/gallery_photo_large/' . $newName,
            'public/media/cache/gallery_photo_standard/' . $newName,
            'public/media/cache/gallery_photo_thumb/' . $newName,
            'public/photos/' . $newName,
        ], $this->filesNamed($newName));

        $this->assertCensored($this->root . '/public/photos/' . $newName);

        // Was das endgueltige Loeschen eines Fotos findet, sind genau die verbliebenen Dateien.
        $known = array_map(fn (string $file): string => substr($file, \strlen($this->root) + 1), (new HiddenPhotoFileLocator($this->root . '/hidden', $this->root))->allFiles($photo));
        sort($known);
        self::assertSame($this->allFiles(), $known, 'Keine Datei liegt herum, die kein Datensatz kennt.');
    }

    /**
     * Erstes Bearbeiten: Das bisherige Bild wird unter einem neuen Namen zur
     * Sicherung, unter seinem alten liegt nichts mehr.
     */
    #[DataProvider('drivers')]
    public function testFirstEditTurnsTheFormerImageIntoAPrivateBackup(string $driver): void
    {
        $this->useDriver($driver);

        $original = $this->writeImage('first.jpg');
        $this->writeRenditions('public', 'first.jpg');

        $photo = $this->photo('first.jpg', null, enabled: true);

        $newName = $this->censor($photo);

        $backupName = (string) $photo->getBackupName();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $backupName);
        self::assertNotSame($newName, $backupName);
        self::assertSame($original, file_get_contents($this->root . '/public/photos/' . $backupName));
        self::assertSame(['public/photos/' . $backupName], $this->filesNamed($backupName), 'Von der Sicherung gibt es keine Fassung.');
        self::assertSame([], $this->filesNamed('first.jpg'), 'Unter dem frueher oeffentlichen Namen liegt nichts mehr.');
        self::assertCount(4, $this->filesNamed($newName));
        $this->assertCensored($this->root . '/public/photos/' . $newName);
    }

    /**
     * Ein nicht oeffentliches Foto bekommt keine Fassung unter public/media/cache.
     */
    #[DataProvider('drivers')]
    public function testHiddenPhotoGetsNoPublicRendition(string $driver): void
    {
        $this->useDriver($driver);

        $this->writeImage('hidden.jpg');
        copy($this->root . '/public/photos/hidden.jpg', $this->root . '/public/photos/backup.jpg');
        $this->writeRenditions('hidden', 'hidden.jpg');

        $photo = $this->photo('hidden.jpg', 'backup.jpg', enabled: false);

        $newName = $this->censor($photo);

        self::assertSame(['public/photos/' . $newName], $this->filesNamed($newName));
        self::assertSame([], $this->filesNamed('hidden.jpg'), 'Auch die privaten Fassungen von vorher sind weg.');
        self::assertSame([], glob($this->root . '/public/media/cache/*/*') ?: []);
    }

    /**
     * Traegt ein anderer Datensatz denselben Dateinamen, bleibt die Datei liegen.
     */
    #[DataProvider('drivers')]
    public function testFileSharedWithAnotherRecordIsKept(string $driver): void
    {
        $this->useDriver($driver);

        $this->writeImage('shared.jpg');
        copy($this->root . '/public/photos/shared.jpg', $this->root . '/public/photos/backup.jpg');
        $this->otherPhotos[] = $this->photo('shared.jpg', null, enabled: true, id: 2);

        $photo = $this->photo('shared.jpg', 'backup.jpg', enabled: true);

        $newName = $this->censor($photo);

        self::assertNotSame('shared.jpg', $newName);
        self::assertFileExists($this->root . '/public/photos/shared.jpg');
    }

    /** @return iterable<string, array{string}> */
    public static function drivers(): iterable
    {
        yield 'gd' => ['gd'];
        yield 'imagick' => ['imagick'];
    }

    /** Der Treiber, mit dem das Foto geoeffnet, zensiert und geschrieben wird. */
    private function useDriver(string $driver): void
    {
        if (!\extension_loaded($driver)) {
            self::markTestSkipped(sprintf('%s fehlt.', $driver));
        }

        $this->imagine = 'imagick' === $driver ? new \Imagine\Imagick\Imagine() : new Imagine();
    }

    private function censor(Photo $photo): string
    {
        $uploaderStorage = $this->createMock(StorageInterface::class);
        $uploaderStorage->method('resolveUri')->willReturnCallback(
            static fn (ManipulateablePhotoInterface $photo): string => '/photos/' . $photo->getImageName()
        );
        $uploaderHelper = new UploaderHelper($uploaderStorage);

        $photoRepository = $this->createMock(PhotoRepository::class);
        $photoRepository->method('findBy')->willReturnCallback(fn (array $criteria): array => $this->photosWith($criteria));
        $photoRepository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Photo => $this->photosWith($criteria)[0] ?? null);

        // LiipImagine nachgestellt: Fassungen sind Dateien unter public/media/cache/<filter>/<name>.
        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (string $path): void {
            foreach (glob(sprintf('%s/public/media/cache/*/%s', $this->root, basename($path))) ?: [] as $file) {
                unlink($file);
            }
        });

        $filterService = $this->createMock(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter): bool {
            self::assertFileExists($this->root . '/public' . $path, 'Aufgewaermt wird erst, wenn die Datei geschrieben ist.');
            $this->put(sprintf('public/media/cache/%s/%s', $filter, basename($path)), 'rendition of ' . basename($path));

            return true;
        });

        $hiddenPhotoCache = new HiddenPhotoCache($this->root . '/hidden', $this->root, $photoRepository, new NullLogger(), $this->createStub(PublicPhotoImages::class));
        $photoCache = new PhotoCache($uploaderHelper, $cacheManager, $filterService, $hiddenPhotoCache);

        $manager = $this->createMock(ObjectManager::class);
        $manager->method('getRepository')->willReturn($photoRepository);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);

        $photoUpdater = $this->createStub(LockedPhotoUpdater::class);
        $photoUpdater->method('update')->willReturnCallback(static fn (Photo $photo, callable $change): mixed => $change($photo));

        $storage = new PhotoStorage(
            $uploaderHelper,
            $photoCache,
            $registry,
            new Filesystem(new LocalFilesystemAdapter($this->root . '/public/photos')),
            $this->imagine,
            $photoUpdater,
        );

        self::assertTrue($storage->exists($photo));

        return (new PhotoManipulator($registry, $storage))
            ->open($photo)
            // Markiert auf einer 100 Punkte breiten Fassung des 400 Punkte breiten Bildes.
            ->censor([['x' => 25, 'y' => 25, 'width' => 50, 'height' => 25]], 100)
            ->save();
    }

    /**
     * @param array<string, mixed> $criteria
     *
     * @return list<Photo>
     */
    private function photosWith(array $criteria): array
    {
        return array_values(array_filter($this->otherPhotos, static function (Photo $photo) use ($criteria): bool {
            return (isset($criteria['imageName']) && $photo->getImageName() === $criteria['imageName'])
                || (isset($criteria['backupName']) && $photo->getBackupName() === $criteria['backupName']);
        }));
    }

    private function photo(string $imageName, ?string $backupName, bool $enabled, int $id = 1): Photo
    {
        $photo = new Photo();
        $photo->setImageName($imageName);
        $photo->setBackupName($backupName);
        $photo->setEnabled($enabled);

        (new \ReflectionProperty(Photo::class, 'id'))->setValue($photo, $id);

        return $photo;
    }

    /**
     * Ein 400 x 300 grosses Bild aus feinen schwarz-weissen Streifen: Jede
     * unveraenderte Stelle hat harte Kontraste, eine zensierte keine.
     */
    private function writeImage(string $name): string
    {
        $palette = new RGB();
        $image = (new Imagine())->create(new Box(400, 300), $palette->color('#ffffff'));

        for ($x = 0; $x < 400; $x += 4) {
            $image->draw()->rectangle(new Point($x, 0), new Point($x + 1, 299), $palette->color('#000000'), true);
        }

        $content = $image->get('jpeg', ['jpeg_quality' => 95]);
        $this->put('public/photos/' . $name, $content);

        return $content;
    }

    private function writeRenditions(string $root, string $name): void
    {
        foreach (self::FILTERS as $filter) {
            $this->put(sprintf('%s/media/cache/%s/%s', $root, $filter, $name), 'rendition of the former image');
        }
    }

    private function put(string $path, string $content): void
    {
        $file = $this->root . '/' . $path;

        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0777, true);
        }

        file_put_contents($file, $content);
    }

    /**
     * Alle Dateien dieses Namens unterhalb des Wegwerf-Verzeichnisses.
     *
     * @return list<string>
     */
    private function filesNamed(string $name): array
    {
        return array_values(array_filter($this->allFiles(), static fn (string $file): bool => basename($file) === $name));
    }

    /** @return list<string> */
    private function allFiles(): array
    {
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = substr($file->getPathname(), \strlen($this->root) + 1);
        }

        sort($files);

        return $files;
    }

    /**
     * Die Flaeche 100/100 bis 300/200 hat keine Streifen mehr, daneben stehen sie noch.
     */
    private function assertCensored(string $file): void
    {
        $image = (new Imagine())->open($file);

        self::assertSame([400, 300], [$image->getSize()->getWidth(), $image->getSize()->getHeight()]);

        $contrast = static function (int $y, int $from, int $to) use ($image): int {
            $values = [];

            for ($x = $from; $x < $to; ++$x) {
                $values[] = $image->getColorAt(new Point($x, $y))->getValue('red');
            }

            return max($values) - min($values);
        };

        // Innerhalb einer Kachel (40 Punkte breit) ist das Bild einfarbig, bis auf JPEG-Rauschen.
        foreach ([105, 150, 195] as $y) {
            foreach ([104, 144, 184, 224, 264] as $x) {
                self::assertLessThan(40, $contrast($y, $x, $x + 32), sprintf('Bei %d/%d sind noch Streifen zu sehen.', $x, $y));
            }
        }

        // Ausserhalb der Flaeche stehen die Streifen unveraendert.
        self::assertGreaterThan(180, $contrast(50, 104, 296));
        self::assertGreaterThan(180, $contrast(250, 104, 296));
        self::assertGreaterThan(180, $contrast(150, 20, 80));
        self::assertGreaterThan(180, $contrast(150, 320, 380));
    }
}
