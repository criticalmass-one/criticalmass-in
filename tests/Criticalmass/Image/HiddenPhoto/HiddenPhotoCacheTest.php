<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\HiddenPhoto;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Image\HiddenPhoto\PublicPhotoImages;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\User;
use App\Repository\PhotoRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * F16: nginx liefert public/media/cache direkt aus. Die Fassungen eines nicht
 * oeffentlichen Fotos muessen dort weg — aber nie geloescht werden, weil fuer
 * rund 1.000 Fotos die Liip-Fassung die einzige Kopie ist.
 */
class HiddenPhotoCacheTest extends TestCase
{
    private string $root;

    /** @var list<Photo> */
    private array $photosInDatabase = [];

    private bool $publicInDatabase = true;

    /** @var list<string> */
    private array $purgedNames = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/hidden-photo-cache-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/project/public', 0777, true);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->root);
    }

    public function testConcealMovesEveryPublicRenditionOfImageAndBackupWithoutLosingContent(): void
    {
        $photo = $this->photo('current.jpg', 'backup.jpg', enabled: false);
        $this->publicFile('gallery_photo_thumb', 'current.jpg', 'thumb');
        $this->publicFile('gallery_photo_large', 'current.jpg', 'large');
        $this->publicFile('gallery_photo_standard', 'backup.jpg', 'uncensored');

        self::assertSame(3, $this->cache()->conceal($photo));

        self::assertFileDoesNotExist($this->publicPath('gallery_photo_thumb', 'current.jpg'));
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_large', 'current.jpg'));
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_standard', 'backup.jpg'));
        self::assertStringEqualsFile($this->hiddenPath('gallery_photo_thumb', 'current.jpg'), 'thumb');
        self::assertStringEqualsFile($this->hiddenPath('gallery_photo_large', 'current.jpg'), 'large');
        self::assertStringEqualsFile($this->hiddenPath('gallery_photo_standard', 'backup.jpg'), 'uncensored');
    }

    public function testRevealMovesTheCurrentImageBackButNeverTheBackup(): void
    {
        $photo = $this->photo('current.jpg', 'backup.jpg', enabled: false);
        $this->publicFile('gallery_photo_thumb', 'current.jpg', 'thumb');
        $this->publicFile('gallery_photo_thumb', 'backup.jpg', 'uncensored');
        $this->cache()->conceal($photo);

        $photo->setEnabled(true);

        self::assertSame(1, $this->cache()->reveal($photo));
        self::assertStringEqualsFile($this->publicPath('gallery_photo_thumb', 'current.jpg'), 'thumb');
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_thumb', 'backup.jpg'));
        self::assertFileExists($this->hiddenPath('gallery_photo_thumb', 'backup.jpg'));
    }

    /**
     * Altbestand: imageName == backupName. Fuer Fotos ohne Original ist die
     * Fassung die einzige Kopie — nach dem Wieder-Einblenden muss sie zurueck.
     */
    public function testRevealMovesTheRenditionsBackWhenImageAndBackupNameAreEqual(): void
    {
        $photo = $this->photo('same.jpg', 'same.jpg', enabled: false);
        $this->publicFile('gallery_photo_standard', 'same.jpg', 'only-copy');
        self::assertSame(1, $this->cache()->conceal($photo));
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_standard', 'same.jpg'));

        $photo->setEnabled(true);

        self::assertSame(1, $this->cache()->reveal($photo));
        self::assertStringEqualsFile($this->publicPath('gallery_photo_standard', 'same.jpg'), 'only-copy');
        self::assertFileDoesNotExist($this->hiddenPath('gallery_photo_standard', 'same.jpg'));
    }

    public function testRevealKeepsThePrivateCopyIfAPublicOneExistsAgain(): void
    {
        $photo = $this->photo('current.jpg', null, enabled: false);
        $this->publicFile('gallery_photo_thumb', 'current.jpg', 'old');
        $this->cache()->conceal($photo);
        $this->publicFile('gallery_photo_thumb', 'current.jpg', 'new');

        $photo->setEnabled(true);

        self::assertSame(0, $this->cache()->reveal($photo));
        self::assertStringEqualsFile($this->publicPath('gallery_photo_thumb', 'current.jpg'), 'new');
        self::assertStringEqualsFile($this->hiddenPath('gallery_photo_thumb', 'current.jpg'), 'old');
    }

    public function testRevealDoesNothingWhileThePhotoIsNotPublic(): void
    {
        $ride = new Ride();
        $ride->setRestrictedPhotoAccess(true);
        $photo = $this->photo('current.jpg', null, enabled: true);
        $photo->setRide($ride);
        $this->hiddenFile('gallery_photo_thumb', 'current.jpg', 'thumb');

        self::assertSame(0, $this->cache()->reveal($photo));
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_thumb', 'current.jpg'));
    }

    public function testConcealLeavesTheImageOfAnotherPublicPhotoAlone(): void
    {
        $this->photosInDatabase[] = $this->photo('shared.jpg', null, enabled: true, id: 2);
        $hidden = $this->photo('other.jpg', 'shared.jpg', enabled: false, id: 1);
        $this->publicFile('gallery_photo_thumb', 'shared.jpg', 'public photo');

        self::assertSame(0, $this->cache()->conceal($hidden));
        self::assertFileExists($this->publicPath('gallery_photo_thumb', 'shared.jpg'));
    }

    /** Verschwimmt ein Foto vor Gaesten, liegt nur seine verschwommene Fassung oeffentlich. */
    public function testClearRenditionsOfABlurredPhotoArePrivate(): void
    {
        $photo = $this->photo('current.jpg', null, enabled: true);
        $photo->setUser((new User())->setBlurGalleries(true));
        $this->photosInDatabase[] = $photo;
        $this->publicFile('gallery_photo_standard', 'current.jpg', 'clear');
        $this->publicFile('gallery_photo_blurred', 'current.jpg', 'blurred');

        self::assertSame(1, $this->cache()->conceal($photo));
        self::assertSame(0, $this->cache()->reveal($photo));
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_standard', 'current.jpg'));
        self::assertStringEqualsFile($this->hiddenPath('gallery_photo_standard', 'current.jpg'), 'clear');
        self::assertFileExists($this->publicPath('gallery_photo_blurred', 'current.jpg'));
        self::assertSame($this->hiddenPath('gallery_photo_standard', 'current.jpg'), $this->cache()->largestRendition('current.jpg'));

        $photo->getUser()?->setBlurGalleries(false);
        self::assertSame(1, $this->cache()->reveal($photo));
        self::assertStringEqualsFile($this->publicPath('gallery_photo_standard', 'current.jpg'), 'clear');
    }

    public function testPathLikeNamesAreIgnored(): void
    {
        $photo = $this->photo('../escape.jpg', '*', enabled: false);
        $this->publicFile('gallery_photo_thumb', 'escape.jpg', 'x');

        self::assertSame(0, $this->cache()->conceal($photo));
        self::assertFileExists($this->publicPath('gallery_photo_thumb', 'escape.jpg'));
    }

    public function testDiscardRemovesOnlyPrivateRenditionsOfTheCurrentImage(): void
    {
        $photo = $this->photo('current.jpg', 'backup.jpg', enabled: true);
        $this->hiddenFile('gallery_photo_thumb', 'current.jpg', 'before rotation');
        $this->hiddenFile('gallery_photo_thumb', 'backup.jpg', 'backup');
        $this->publicFile('gallery_photo_thumb', 'current.jpg', 'public');

        self::assertSame(1, $this->cache()->discardPrivateRenditions($photo));
        self::assertFileDoesNotExist($this->hiddenPath('gallery_photo_thumb', 'current.jpg'));
        self::assertFileExists($this->hiddenPath('gallery_photo_thumb', 'backup.jpg'));
        self::assertFileExists($this->publicPath('gallery_photo_thumb', 'current.jpg'));
    }

    public function testDiscardByNameRemovesThePrivateRenditionsOfASupersededFile(): void
    {
        $this->hiddenFile('gallery_photo_thumb', 'superseded.jpg', 'before');
        $this->hiddenFile('gallery_photo_standard', 'superseded.jpg', 'before');
        $this->hiddenFile('gallery_photo_thumb', 'backup.jpg', 'backup');
        $this->publicFile('gallery_photo_thumb', 'superseded.jpg', 'public');

        self::assertSame(2, $this->cache()->discardPrivateRenditionsOfName('superseded.jpg'));
        self::assertFileDoesNotExist($this->hiddenPath('gallery_photo_thumb', 'superseded.jpg'));
        self::assertFileDoesNotExist($this->hiddenPath('gallery_photo_standard', 'superseded.jpg'));
        self::assertFileExists($this->hiddenPath('gallery_photo_thumb', 'backup.jpg'));
        self::assertFileExists($this->publicPath('gallery_photo_thumb', 'superseded.jpg'));
        self::assertSame(0, $this->cache()->discardPrivateRenditionsOfName('../backup.jpg'));
        self::assertSame(0, $this->cache()->discardPrivateRenditionsOfName('*'));
        self::assertFileExists($this->hiddenPath('gallery_photo_thumb', 'backup.jpg'));
    }

    /**
     * Nach dem Bearbeiten traegt kein Datensatz den alten Namen mehr. Was von
     * ihm noch oeffentlich liegt, zeigt den Stand davor und muss weg.
     */
    public function testStaleNameIsMovedOutOfThePublicCacheInEveryFilter(): void
    {
        $this->publicFile('gallery_photo_thumb', 'former.jpg', 'thumb');
        $this->publicFile('gallery_photo_standard', 'former.jpg', 'standard');
        $this->publicFile('gallery_photo_large', 'former.jpg', 'large');
        $this->publicFile('gallery_photo_blurred', 'former.jpg', 'blurred');
        $this->publicFile('gallery_photo_thumb', 'other.jpg', 'other');

        self::assertSame([], $this->cache()->concealStaleName('former.jpg'));

        foreach (['thumb', 'standard', 'large', 'blurred'] as $filter) {
            self::assertFileDoesNotExist($this->publicPath('gallery_photo_' . $filter, 'former.jpg'));
            self::assertStringEqualsFile($this->hiddenPath('gallery_photo_' . $filter, 'former.jpg'), $filter);
        }

        self::assertFileExists($this->publicPath('gallery_photo_thumb', 'other.jpg'));
    }

    public function testStaleNameThatAnotherPublicPhotoCarriesStaysPublic(): void
    {
        $this->photosInDatabase[] = $this->photo('shared.jpg', null, enabled: true, id: 2);
        $this->publicFile('gallery_photo_thumb', 'shared.jpg', 'public photo');

        self::assertSame([], $this->cache()->concealStaleName('shared.jpg'));
        self::assertFileExists($this->publicPath('gallery_photo_thumb', 'shared.jpg'));
        self::assertSame([], $this->cache()->concealStaleName('../shared.jpg'));
    }

    public function testStaleRenditionThatCannotBeMovedIsReported(): void
    {
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            self::markTestSkipped('root ignores directory permissions.');
        }

        $this->publicFile('gallery_photo_thumb', 'former.jpg', 'thumb');
        $this->publicFile('gallery_photo_standard', 'former.jpg', 'standard');
        $locked = \dirname($this->publicPath('gallery_photo_thumb', 'former.jpg'));
        chmod($locked, 0555);

        try {
            $left = $this->cache()->concealStaleName('former.jpg');
        } finally {
            chmod($locked, 0777);
        }

        self::assertSame([$this->publicPath('gallery_photo_thumb', 'former.jpg')], $left);
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_standard', 'former.jpg'), 'Die uebrigen Fassungen sind trotzdem weg.');
        self::assertStringEqualsFile($this->hiddenPath('gallery_photo_standard', 'former.jpg'), 'standard');
    }

    public function testStorePrivateRenditionWritesBelowTheHiddenDirectory(): void
    {
        $path = $this->cache()->storePrivateRendition('gallery_photo_thumb', 'current.jpg', 'content');

        self::assertSame($this->hiddenPath('gallery_photo_thumb', 'current.jpg'), $path);
        self::assertStringEqualsFile($path, 'content');
        self::assertNull($this->cache()->storePrivateRendition('gallery_photo_thumb', '../x.jpg', 'content'));
    }

    /** Das geladene Foto ist sichtbar, eine andere Anfrage hat es inzwischen ausgeblendet. */
    public function testRevealFollowsTheDatabaseNotTheLoadedPhoto(): void
    {
        $photo = $this->photo('current.jpg', null, enabled: false);
        $this->publicFile('gallery_photo_thumb', 'current.jpg', 'thumb');
        $this->cache()->conceal($photo);
        $photo->setEnabled(true);
        $this->publicInDatabase = false;

        self::assertSame(0, $this->cache()->reveal($photo));
        self::assertFileDoesNotExist($this->publicPath('gallery_photo_thumb', 'current.jpg'));
        self::assertStringEqualsFile($this->hiddenPath('gallery_photo_thumb', 'current.jpg'), 'thumb');
    }

    public function testNoRenditionOfAPurgedPhotoIsKept(): void
    {
        $this->purgedNames = ['purged.jpg'];
        $this->publicFile('gallery_photo_standard', 'purged.jpg', 'late');

        self::assertNull($this->cache()->storePrivateRendition('gallery_photo_thumb', 'purged.jpg', 'late'));
        self::assertFalse($this->cache()->concealRendition('gallery_photo_standard', 'purged.jpg'));
        self::assertSame([], glob($this->root . '/{hidden,project/public}/media/cache/*/purged.jpg', GLOB_BRACE));
    }

    private function cache(): HiddenPhotoCache
    {
        $repository = $this->createStub(PhotoRepository::class);
        $repository->method('findBy')->willReturnCallback(fn (array $criteria): array => array_values(array_filter(
            $this->photosInDatabase,
            static fn (Photo $photo): bool => $photo->getImageName() === $criteria['imageName'],
        )));

        $images = $this->createStub(PublicPhotoImages::class);
        $images->method('contains')->willReturnCallback(fn (): bool => $this->publicInDatabase);
        $images->method('isPurged')->willReturnCallback(fn (string $name): bool => \in_array($name, $this->purgedNames, true));

        return new HiddenPhotoCache($this->root . '/hidden', $this->root . '/project', $repository, new NullLogger(), $images);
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

    private function publicFile(string $filter, string $name, string $content): void
    {
        $this->write($this->publicPath($filter, $name), $content);
    }

    private function hiddenFile(string $filter, string $name, string $content): void
    {
        $this->write($this->hiddenPath($filter, $name), $content);
    }

    private function write(string $path, string $content): void
    {
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0777, true);
        }

        file_put_contents($path, $content);
    }

    private function publicPath(string $filter, string $name): string
    {
        return sprintf('%s/project/public/media/cache/%s/%s', $this->root, $filter, $name);
    }

    private function hiddenPath(string $filter, string $name): string
    {
        return sprintf('%s/hidden/media/cache/%s/%s', $this->root, $filter, $name);
    }
}
