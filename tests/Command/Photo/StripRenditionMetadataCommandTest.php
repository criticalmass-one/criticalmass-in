<?php declare(strict_types=1);

namespace Tests\Command\Photo;

use App\Command\Photo\StripRenditionMetadataCommand;
use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Image\HiddenPhoto\PublicPhotoImages;
use App\Criticalmass\Image\Metadata\MetadataStripper;
use App\Criticalmass\Imagine\Rendition\RenditionFileStripper;
use App\Repository\PhotoRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Tests\Criticalmass\Image\Metadata\ImageWithMetadata;

/** Laeuft in einem Wegwerf-Verzeichnis, nie im Fassungs-Cache der Arbeitskopie. */
#[RequiresPhpExtension('gd')]
final class StripRenditionMetadataCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sprintf('%s/cm-strip-command-%s', sys_get_temp_dir(), bin2hex(random_bytes(6)));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testEveryRenditionIsStrippedAndASecondRunFindsNothing(): void
    {
        $files = [
            $this->write('public/media/cache/gallery_photo_standard/a.jpg', ImageWithMetadata::jpeg()),
            $this->write('public/media/cache/user_profile_photo_small/b.png', ImageWithMetadata::png()),
            $this->write('public/media/cache/no_longer_configured/c.jpg', ImageWithMetadata::jpeg()),
            $this->write('public/media/cache/city_image_wide/rc/abc/d.webp', ImageWithMetadata::webp()),
            $this->write('hidden/media/cache/gallery_photo_thumb/e.jpg', ImageWithMetadata::jpeg()),
        ];
        $this->write('public/media/cache/gallery_photo_thumb/clean.jpg', (new MetadataStripper())->strip(ImageWithMetadata::plainJpeg())->content);
        $original = $this->write('public/photos/a.jpg', ImageWithMetadata::jpeg());

        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]));
        self::assertStringContainsString('Removed the metadata of 5 of 6 files.', $tester->getDisplay());
        self::assertStringContainsString('public/city_image_wide/rc/abc/d.webp', $tester->getDisplay());
        self::assertStringNotContainsString(ImageWithMetadata::SECRET, $tester->getDisplay());
        self::assertDoesNotMatchRegularExpression('/\d+[.,]\d+/', $tester->getDisplay(), 'Keine Koordinaten in der Ausgabe.');

        foreach ($files as $file) {
            self::assertStringNotContainsString(ImageWithMetadata::SECRET, (string) file_get_contents($file));
        }

        self::assertStringEqualsFile($original, ImageWithMetadata::jpeg(), 'Das Original behaelt seine Metadaten.');

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Removed the metadata of 0 of 6 files.', $tester->getDisplay());
    }

    public function testDryRunCountsAndChangesNothing(): void
    {
        $file = $this->write('public/media/cache/gallery_photo_standard/a.jpg', ImageWithMetadata::jpeg());

        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('1 of 1 files carry metadata, nothing changed.', $tester->getDisplay());
        self::assertStringEqualsFile($file, ImageWithMetadata::jpeg());
    }

    public function testDamagedFileIsNamedAndDoesNotStopTheRun(): void
    {
        $damaged = $this->write('public/media/cache/gallery_photo_standard/a.jpg', substr(ImageWithMetadata::jpeg(), 0, 900));
        $good = $this->write('public/media/cache/gallery_photo_standard/b.jpg', ImageWithMetadata::jpeg());

        $tester = $this->tester();
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('public/gallery_photo_standard/a.jpg: truncated JPEG', $tester->getDisplay());
        self::assertStringEqualsFile($damaged, substr(ImageWithMetadata::jpeg(), 0, 900));
        self::assertStringNotContainsString(ImageWithMetadata::SECRET, (string) file_get_contents($good));
    }

    public function testOnlyTheNamedFilterIsTouched(): void
    {
        $other = $this->write('public/media/cache/gallery_photo_standard/a.jpg', ImageWithMetadata::jpeg());
        $wanted = $this->write('public/media/cache/city_image_wide/b.jpg', ImageWithMetadata::jpeg());

        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--filter' => ['city_image_wide']]));
        self::assertStringEqualsFile($other, ImageWithMetadata::jpeg());
        self::assertStringNotContainsString(ImageWithMetadata::SECRET, (string) file_get_contents($wanted));
    }

    /** Ausgeblendet, waehrend die Datei ersetzt wurde: Sie darf nicht oeffentlich liegen bleiben. */
    public function testRenditionOfAPhotoHiddenMeanwhileMovesToThePrivateDirectory(): void
    {
        $file = $this->write('public/media/cache/gallery_photo_standard/a.jpg', ImageWithMetadata::jpeg());

        $images = $this->createMock(PublicPhotoImages::class);
        $images->expects(self::exactly(2))->method('contains')->with('a.jpg')->willReturn(true, false);

        self::assertSame(Command::SUCCESS, $this->tester($images)->execute([]));
        self::assertFileDoesNotExist($file);
        self::assertFileExists($this->root . '/hidden/media/cache/gallery_photo_standard/a.jpg');
    }

    /** Verwaiste Fassungen sind Sache von criticalmass:photos:conceal-renditions. */
    public function testRenditionWithoutAPublicPhotoStaysWhereItIs(): void
    {
        $file = $this->write('public/media/cache/gallery_photo_standard/a.jpg', ImageWithMetadata::jpeg());
        $images = $this->createStub(PublicPhotoImages::class);
        $images->method('contains')->willReturn(false);

        self::assertSame(Command::SUCCESS, $this->tester($images)->execute([]));
        self::assertFileExists($file);
    }

    /** @return iterable<string, array{int}> */
    public static function insufficientPermissions(): iterable
    {
        yield 'nicht lesbar' => [0300];
        yield 'nur die Namen lesbar' => [0600];
    }

    /** Was niemand geprueft hat, darf nicht als sauber gelten. */
    #[DataProvider('insufficientPermissions')]
    public function testUnreadableDirectoryIsReportedAndDoesNotStopTheRun(int $mode): void
    {
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            self::markTestSkipped('root darf ueberall lesen.');
        }

        $locked = $this->write('public/media/cache/city_image_wide/a.jpg', ImageWithMetadata::jpeg());
        $good = $this->write('public/media/cache/gallery_photo_standard/b.jpg', ImageWithMetadata::jpeg());
        chmod(\dirname($locked), $mode);

        try {
            $tester = $this->tester();
            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertStringContainsString('1 directories could not be read', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        } finally {
            chmod(\dirname($locked), 0755);
        }

        self::assertStringEqualsFile($locked, ImageWithMetadata::jpeg());
        self::assertStringNotContainsString(ImageWithMetadata::SECRET, (string) file_get_contents($good));
    }

    public function testUnknownFilterIsNamedAndNothingIsTouched(): void
    {
        $file = $this->write('public/media/cache/gallery_photo_standard/a.jpg', ImageWithMetadata::jpeg());

        $tester = $this->tester();
        self::assertSame(Command::INVALID, $tester->execute(['--filter' => ['gallery_photo_standard', 'galery_photo_thumb']]));
        self::assertStringContainsString('galery_photo_thumb', $tester->getDisplay());
        self::assertStringEqualsFile($file, ImageWithMetadata::jpeg());
    }

    public function testMissingDirectoriesAreNoError(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));
    }

    private function tester(?PublicPhotoImages $images = null): CommandTester
    {
        if (null === $images) {
            $images = $this->createStub(PublicPhotoImages::class);
            $images->method('contains')->willReturn(true);
        }

        return new CommandTester(new StripRenditionMetadataCommand(
            new RenditionFileStripper(new MetadataStripper()),
            $images,
            new HiddenPhotoCache($this->root . '/hidden', $this->root, $this->createStub(PhotoRepository::class), new NullLogger(), $images),
            $this->root,
            $this->root . '/hidden',
        ));
    }

    private function write(string $name, string $content): string
    {
        $file = $this->root . '/' . $name;
        (new Filesystem())->dumpFile($file, $content);

        return $file;
    }
}
