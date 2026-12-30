<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator\Storage;

use App\Criticalmass\Image\PhotoManipulator\Cache\PhotoCacheInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoChangedException;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorage;
use App\Criticalmass\Image\PhotoUpdate\LockedPhotoUpdater;
use App\Entity\Photo;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Imagine\Image\ImageInterface;
use Imagine\Image\ImagineInterface;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Vich\UploaderBundle\Storage\StorageInterface;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

/**
 * Drehen und Zensieren schreiben das Bild unter einem neuen Namen. Die
 * Liip-Fassungen unter dem bisherigen Namen zeigen den Stand davor und liegen
 * oeffentlich unter media/cache — sie muessen dabei weg (F2). Was aus der
 * abgeloesten Datei wird, haengt an der Sicherung des Originals.
 */
class PhotoStorageTest extends TestCase
{
    private string $directory;

    /** @var list<string> */
    private array $events = [];

    /** @var array<string, bool> */
    private array $cached = [];

    /** @var list<string> Dateinamen, die ein anderer Datensatz traegt */
    private array $referencedElsewhere = [];

    private ?\Closure $onFlush = null;

    private ?\Closure $onReload = null;

    private ?\Closure $onClearPath = null;

    protected function setUp(): void
    {
        $this->directory = sprintf('%s/cm-photo-storage-%s', sys_get_temp_dir(), bin2hex(random_bytes(6)));
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        (new SymfonyFilesystem())->remove($this->directory);
    }

    public function testFirstManipulationKeepsTheFormerImageAsBackupUnderANewName(): void
    {
        $this->put('original.jpg', 'original');
        $photo = $this->photo('original.jpg', null);
        $updatedBefore = $photo->getUpdatedAt();

        $newName = $this->createStorage()->save($photo, $this->image());

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $newName);
        self::assertSame($newName, $photo->getImageName());
        $backupName = (string) $photo->getBackupName();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $backupName);
        self::assertNotSame($updatedBefore, $photo->getUpdatedAt());
        self::assertSame('original', $this->get($backupName), 'Die Sicherung ist das unveraenderte Original.');
        self::assertFileDoesNotExist($this->directory . '/original.jpg', 'Der Name stand in oeffentlichen Adressen.');
        self::assertSame('jpeg-bytes', $this->get($newName));
        self::assertSame([
            'write:' . $newName,
            'copy:original.jpg',
            // Vor dem Flush, damit ein Fehler dabei nichts Halbes hinterlaesst.
            'clearPath:/original.jpg',
            'flush',
            // Nach dem Flush lehnt die Zugriffspruefung den alten Namen ab;
            // zwei weitere Durchgaenge raeumen Fassungen weg, die ein
            // laufender Resolve-Aufruf inzwischen abgelegt hat.
            'stale:/original.jpg',
            'recache:' . $newName,
            'stale:/original.jpg',
            'clearPrivate:/original.jpg',
        ], $this->events);
    }

    /**
     * Beim Eintragen zaehlt der Stand der Datenbank: Ist das Foto seit dem Oeffnen
     * geloescht oder sein Bild ersetzt, bleibt vom neuen Bild keine Datei uebrig.
     *
     * @param \Closure(Photo): mixed $change
     */
    #[DataProvider('changesDuringAnEdit')]
    public function testNothingIsStoredWhenThePhotoChangedDuringTheEdit(\Closure $change): void
    {
        $this->put('original.jpg', 'original');
        $photo = $this->photo('original.jpg', null);
        $this->onReload = $change;

        try {
            $this->createStorage()->save($photo, $this->image());
            self::fail('Das Foto hat sich geaendert.');
        } catch (PhotoChangedException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }

        self::assertSame([$this->directory . '/original.jpg'], glob($this->directory . '/*'));
        self::assertNotContains('flush', $this->events);
        self::assertNotContains('clearPath:/original.jpg', $this->events);
    }

    /**
     * @return iterable<string, array{\Closure(Photo): mixed}>
     */
    public static function changesDuringAnEdit(): iterable
    {
        yield 'geloescht' => [static fn (Photo $photo) => $photo->setDeleted(true)];
        yield 'endgueltig entfernt' => [static fn (Photo $photo) => $photo->clearCaptureData()];
        yield 'Bild ersetzt' => [static function (Photo $photo): void { $photo->setImageName('other.jpg'); }];
    }

    /**
     * Die Sicherung ist eingetragen, ihre Datei fehlt aber: Dann ist das
     * bisherige Bild das einzige Original und wird selbst zur Sicherung.
     */
    public function testMissingBackupFileMakesTheFormerImageTheBackup(): void
    {
        $this->put('current.jpg', 'current');
        $photo = $this->photo('current.jpg', 'lost.jpg');

        $newName = $this->createStorage()->save($photo, $this->image());

        self::assertSame($newName, $photo->getImageName());
        self::assertNotContains($photo->getBackupName(), ['current.jpg', 'lost.jpg', $newName]);
        self::assertSame('current', $this->get((string) $photo->getBackupName()));
        self::assertFileDoesNotExist($this->directory . '/current.jpg');
    }

    /**
     * Altbestand: Bild und Sicherung tragen denselben Namen. Der Inhalt bleibt
     * als Sicherung unveraendert, der Name nicht.
     */
    public function testImageThatIsItsOwnBackupIsKeptUnderANewName(): void
    {
        $this->put('same.jpg', 'original');
        $photo = $this->photo('same.jpg', 'same.jpg');

        $newName = $this->createStorage()->save($photo, $this->image());

        self::assertNotSame('same.jpg', $newName);
        self::assertSame($newName, $photo->getImageName());
        self::assertNotContains($photo->getBackupName(), ['same.jpg', $newName]);
        self::assertSame('original', $this->get((string) $photo->getBackupName()), 'Die Sicherung wird nicht ueberschrieben.');
        self::assertFileDoesNotExist($this->directory . '/same.jpg');
    }

    /**
     * Regelfall: Es gibt eine Sicherung unter anderem Namen. Die abgeloeste
     * Datei kennt danach kein Datensatz mehr — sie wird samt Fassungen entfernt.
     */
    public function testSupersededImageIsRemovedWhenABackupExists(): void
    {
        $this->put('edited.jpg', 'edited');
        $this->put('original.jpg', 'original');
        $photo = $this->photo('edited.jpg', 'original.jpg');

        $newName = $this->createStorage()->save($photo, $this->image());

        self::assertSame($newName, $photo->getImageName());
        self::assertSame('original.jpg', $photo->getBackupName());
        self::assertFileDoesNotExist($this->directory . '/edited.jpg');
        self::assertSame('original', $this->get('original.jpg'));
        self::assertSame('jpeg-bytes', $this->get($newName));
        self::assertSame([
            'write:' . $newName,
            'clearPath:/edited.jpg',
            'flush',
            'stale:/edited.jpg',
            'recache:' . $newName,
            'stale:/edited.jpg',
            'clearPrivate:/edited.jpg',
        ], $this->events);
        self::assertSame([$newName, 'original.jpg'], $this->files());
    }

    public function testSupersededImageIsKeptWhileAnotherRecordCarriesItsName(): void
    {
        $this->put('shared.jpg', 'shared');
        $this->put('original.jpg', 'original');
        $this->referencedElsewhere = ['shared.jpg'];
        $photo = $this->photo('shared.jpg', 'original.jpg');

        $newName = $this->createStorage()->save($photo, $this->image());

        self::assertSame($newName, $photo->getImageName());
        self::assertSame('shared', $this->get('shared.jpg'));
        self::assertNotContains('clearPrivate:/shared.jpg', $this->events);
    }

    /**
     * Nachgestellt: Ein Resolve-Aufruf auf den alten Namen hat die Pruefung
     * vor dem Flush bestanden und legt seine Fassung erst nach dem ersten
     * Loeschen ab. Nach save() darf sie nicht mehr da sein.
     */
    public function testRenditionStoredAfterTheFirstClearIsRemoved(): void
    {
        $this->put('original.jpg', 'original');
        $photo = $this->photo('original.jpg', null);

        $storage = $this->createStorage(onRecache: function (): void {
            $this->cached['/original.jpg'] = true;
        });
        $this->cached['/original.jpg'] = true;

        $storage->save($photo, $this->image());

        self::assertArrayNotHasKey('/original.jpg', $this->cached);
    }

    public function testAFailedFlushAlsoRemovesTheNewBackup(): void
    {
        $this->put('original.jpg', 'original');
        $photo = $this->photo('original.jpg', null);

        $this->onFlush = static function (): void {
            throw new \RuntimeException('database gone');
        };

        try {
            $this->createStorage()->save($photo, $this->image());
            self::fail('Der Datenbankfehler muss durchschlagen.');
        } catch (\RuntimeException) {
        }

        self::assertSame('original.jpg', $photo->getImageName());
        self::assertNull($photo->getBackupName());
        self::assertSame(['original.jpg'], $this->files());
    }

    public function testFailedWriteLeavesThePhotoUntouched(): void
    {
        $photo = $this->photo('original.jpg', null);

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('write')->willThrowException(UnableToWriteFile::atLocation('x.jpg', 'disk full'));

        try {
            $this->createStorage(filesystem: $filesystem)->save($photo, $this->image());
            self::fail('Der Schreibfehler muss durchschlagen.');
        } catch (UnableToWriteFile) {
        }

        self::assertSame('original.jpg', $photo->getImageName());
        self::assertNull($photo->getBackupName());
        self::assertSame([], $this->events, 'Kein Flush, keine Fassung entfernt.');
    }

    public function testFailedFlushRestoresTheNamesAndRemovesTheNewFile(): void
    {
        $this->put('edited.jpg', 'edited');
        $this->put('original.jpg', 'original');
        $photo = $this->photo('edited.jpg', 'original.jpg');
        $updatedBefore = $photo->getUpdatedAt();

        $this->onFlush = static function (): void {
            throw new \RuntimeException('database gone');
        };

        try {
            $this->createStorage()->save($photo, $this->image());
            self::fail('Der Datenbankfehler muss durchschlagen.');
        } catch (\RuntimeException $exception) {
            self::assertSame('database gone', $exception->getMessage());
        }

        self::assertSame('edited.jpg', $photo->getImageName());
        self::assertSame('original.jpg', $photo->getBackupName());
        self::assertSame($updatedBefore, $photo->getUpdatedAt());
        self::assertSame(['edited.jpg', 'original.jpg'], $this->files());
        self::assertNotContains('stale:/edited.jpg', $this->events);
        self::assertNotContains('clearPrivate:/edited.jpg', $this->events);
    }

    /**
     * Eine alte Fassung laesst sich nicht loeschen (etwa fremder Besitzer):
     * Dann wird nichts gespeichert. Nach dem Flush kennte kein Datensatz den
     * alten Namen mehr, die unbearbeiteten Fassungen blieben oeffentlich
     * liegen, und ein neuer Versuch faende sie nicht.
     */
    public function testRenditionThatCannotBeRemovedLeavesThePhotoUntouched(): void
    {
        $this->put('edited.jpg', 'edited');
        $this->put('original.jpg', 'original');
        $photo = $this->photo('edited.jpg', 'original.jpg');
        $updatedBefore = $photo->getUpdatedAt();

        $this->onClearPath = static function (): void {
            throw new \RuntimeException('Failed to remove file');
        };

        try {
            $this->createStorage()->save($photo, $this->image());
            self::fail('Der Fehler muss durchschlagen.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Failed to remove file', $exception->getMessage());
        }

        self::assertSame('edited.jpg', $photo->getImageName());
        self::assertSame('original.jpg', $photo->getBackupName());
        self::assertSame($updatedBefore, $photo->getUpdatedAt());
        self::assertSame(['edited.jpg', 'original.jpg'], $this->files(), 'Die neue Datei ist wieder weg.');
        self::assertNotContains('flush', $this->events);
        self::assertNotContains('recache:edited.jpg', $this->events);
    }

    /**
     * Nach dem Flush darf ein Fehler beim Wegraeumen das Speichern nicht mehr
     * abbrechen: Sonst bliebe die abgeloeste Datei ohne Datensatz liegen.
     */
    public function testEveryCleanupStepRunsAfterTheFlush(): void
    {
        $this->put('edited.jpg', 'edited');
        $this->put('original.jpg', 'original');
        $photo = $this->photo('edited.jpg', 'original.jpg');

        $newName = $this->createStorage()->save($photo, $this->image());

        self::assertSame(['stale:/edited.jpg', 'recache:' . $newName, 'stale:/edited.jpg', 'clearPrivate:/edited.jpg'], \array_slice($this->events, 3));
        self::assertSame([$newName, 'original.jpg'], $this->files());
    }

    public function testExistsTellsWhetherTheImageFileIsThere(): void
    {
        $this->put('there.jpg', 'x');
        $storage = $this->createStorage();

        self::assertTrue($storage->exists($this->photo('there.jpg', null)));
        self::assertFalse($storage->exists($this->photo('missing.jpg', null)));
        self::assertFalse($storage->exists(new Photo()));
    }

    private function photo(string $imageName, ?string $backupName): Photo
    {
        $photo = new Photo();
        $photo->setImageName($imageName);
        $photo->setBackupName($backupName);

        return $photo;
    }

    private function put(string $name, string $content): void
    {
        file_put_contents($this->directory . '/' . $name, $content);
    }

    private function get(string $name): string
    {
        return (string) file_get_contents($this->directory . '/' . $name);
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = array_map('basename', glob($this->directory . '/*') ?: []);
        sort($files);

        return $files;
    }

    private function createStorage(?FilesystemOperator $filesystem = null, ?\Closure $onRecache = null): PhotoStorage
    {
        $vichStorage = $this->createMock(StorageInterface::class);
        $vichStorage->method('resolveUri')->willReturnCallback(
            static fn (ManipulateablePhotoInterface $photo): string => '/' . $photo->getImageName()
        );

        $cache = $this->createMock(PhotoCacheInterface::class);
        $cache->method('clearCachedPath')->willReturnCallback(function (string $path) use ($cache) {
            if (null !== $this->onClearPath) {
                ($this->onClearPath)();
            }

            $this->events[] = 'clearPath:' . $path;
            unset($this->cached[$path]);

            return $cache;
        });
        $cache->method('removeStaleRenditions')->willReturnCallback(function (string $path) use ($cache) {
            $this->events[] = 'stale:' . $path;
            unset($this->cached[$path]);

            return $cache;
        });
        $cache->method('clearPrivateRenditions')->willReturnCallback(function (string $path) use ($cache) {
            $this->events[] = 'clearPrivate:' . $path;

            return $cache;
        });
        $cache->method('recachePhoto')->willReturnCallback(function (ManipulateablePhotoInterface $photo) use ($cache, $onRecache) {
            $this->events[] = 'recache:' . $photo->getImageName();

            if (null !== $onRecache) {
                $onRecache();
            }

            return $cache;
        });

        if (null === $filesystem) {
            $inner = new Filesystem(new LocalFilesystemAdapter($this->directory));
            $filesystem = $this->createMock(FilesystemOperator::class);
            $filesystem->method('write')->willReturnCallback(function (string $path, string $content) use ($inner): void {
                $this->events[] = 'write:' . ltrim($path, '/');
                $inner->write($path, $content);
            });
            $filesystem->method('copy')->willReturnCallback(function (string $source, string $target) use ($inner): void {
                $this->events[] = 'copy:' . $source;
                $inner->copy($source, $target);
            });
            $filesystem->method('fileExists')->willReturnCallback(static fn (string $path): bool => $inner->fileExists($path));
            $filesystem->method('delete')->willReturnCallback(static function (string $path) use ($inner): void {
                $inner->delete($path);
            });
        }

        $repository = $this->createMock(ObjectRepository::class);
        $repository->method('findOneBy')->willReturnCallback(function (array $criteria): ?Photo {
            $name = $criteria['imageName'] ?? $criteria['backupName'] ?? null;

            return \in_array($name, $this->referencedElsewhere, true) ? new Photo() : null;
        });

        $manager = $this->createMock(ObjectManager::class);
        $manager->method('flush')->willReturnCallback(function (): void {
            if (null !== $this->onFlush) {
                ($this->onFlush)();
            }

            $this->events[] = 'flush';
        });
        $manager->method('getRepository')->willReturn($repository);

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);

        $photoUpdater = $this->createStub(LockedPhotoUpdater::class);
        $photoUpdater->method('update')->willReturnCallback(function (Photo $photo, callable $change) use ($manager): mixed {
            if (null !== $this->onReload) {
                ($this->onReload)($photo);
            }

            $result = $change($photo);
            $manager->flush();

            return $result;
        });

        return new PhotoStorage(new UploaderHelper($vichStorage), $cache, $registry, $filesystem, $this->createStub(ImagineInterface::class), $photoUpdater);
    }

    private function image(): ImageInterface
    {
        $image = $this->createMock(ImageInterface::class);
        $image->method('get')->willReturn('jpeg-bytes');

        return $image;
    }
}
