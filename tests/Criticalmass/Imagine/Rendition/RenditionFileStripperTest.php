<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Image\Metadata\MetadataStripper;
use App\Criticalmass\Image\Metadata\StrippedImage;
use App\Criticalmass\Imagine\Rendition\RenditionFileStatus;
use App\Criticalmass\Imagine\Rendition\RenditionFileStripper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Tests\Criticalmass\Image\Metadata\ImageWithMetadata;

#[RequiresPhpExtension('gd')]
final class RenditionFileStripperTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sprintf('%s/cm-strip-%s', sys_get_temp_dir(), bin2hex(random_bytes(6)));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        chmod($this->directory, 0755);
        (new Filesystem())->remove($this->directory);
    }

    public function testFileIsReplacedWithItsPermissionsKept(): void
    {
        $file = $this->write(ImageWithMetadata::jpeg(6));
        chmod($file, 0640);
        $size = filesize($file);

        $result = $this->stripper()->strip($file);

        clearstatcache();
        self::assertSame(RenditionFileStatus::Stripped, $result->status);
        self::assertTrue($result->hadLocation);
        self::assertSame($size - filesize($file), $result->savedBytes);
        self::assertSame(0640, fileperms($file) & 07777);
        self::assertStringEqualsFile($file, (new MetadataStripper())->strip(ImageWithMetadata::jpeg(6))->content);
        $this->assertNothingElseLeft();
    }

    public function testSecondRunFindsNothingAndLeavesTheFileAlone(): void
    {
        $file = $this->write(ImageWithMetadata::jpeg());
        $this->stripper()->strip($file);
        touch($file, 1_700_000_000);
        clearstatcache();
        $inode = fileinode($file);

        self::assertSame(RenditionFileStatus::Clean, $this->stripper()->strip($file)->status);
        clearstatcache();
        self::assertSame($inode, fileinode($file));
        self::assertSame(1_700_000_000, filemtime($file));
    }

    public function testDryRunWritesNothing(): void
    {
        $file = $this->write(ImageWithMetadata::jpeg());

        $result = $this->stripper()->strip($file, true);

        self::assertSame(RenditionFileStatus::Stripped, $result->status);
        self::assertGreaterThan(0, $result->savedBytes);
        self::assertStringEqualsFile($file, ImageWithMetadata::jpeg());
        $this->assertNothingElseLeft();
    }

    /** @return iterable<string, array{string}> */
    public static function damagedFiles(): iterable
    {
        yield 'abgeschnitten' => [substr(ImageWithMetadata::jpeg(), 0, -300)];
        yield 'im Kopf abgeschnitten' => [substr(ImageWithMetadata::jpeg(), 0, 100)];
        yield 'leer' => [''];
        yield 'kein Bild' => ['<html></html>'];
    }

    #[DataProvider('damagedFiles')]
    public function testDamagedFileStaysAsItIs(string $content): void
    {
        $file = $this->write($content);

        $result = $this->stripper()->strip($file);

        self::assertSame(RenditionFileStatus::Failed, $result->status);
        self::assertNotSame('', $result->reason);
        self::assertStringEqualsFile($file, $content);
        $this->assertNothingElseLeft();
    }

    public function testFileStaysAsItIsWhenTheDirectoryIsNotWritable(): void
    {
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            self::markTestSkipped('root darf ueberall schreiben.');
        }

        $file = $this->write(ImageWithMetadata::jpeg());
        chmod($this->directory, 0555);

        self::assertSame(RenditionFileStatus::Failed, $this->stripper()->strip($file)->status);
        self::assertStringEqualsFile($file, ImageWithMetadata::jpeg());
    }

    /** Ein Ergebnis mit anderen Massen darf die einzige Kopie nie ersetzen. */
    public function testResultThatIsNotTheSameImageIsDiscarded(): void
    {
        $file = $this->write(ImageWithMetadata::jpeg());
        $broken = new class extends MetadataStripper {
            public function strip(string $bytes): StrippedImage
            {
                return new StrippedImage(ImageWithMetadata::plainJpeg(60, 40), false);
            }
        };

        self::assertSame(RenditionFileStatus::Failed, (new RenditionFileStripper($broken))->strip($file)->status);
        self::assertStringEqualsFile($file, ImageWithMetadata::jpeg());
    }

    /** Ein Foto wird waehrend der Arbeit ausgeblendet: Seine Fassung darf nicht zurueckkommen. */
    public function testFileRemovedMeanwhileDoesNotComeBack(): void
    {
        $file = $this->write(ImageWithMetadata::jpeg());
        $stripper = $this->stripperThat(static fn (): bool => !is_file($file) || unlink($file));

        self::assertSame(RenditionFileStatus::Changed, (new RenditionFileStripper($stripper))->strip($file)->status);
        self::assertSame([], glob($this->directory . '/{,.}[!.]*', \GLOB_BRACE));
    }

    public function testFileReplacedMeanwhileIsKept(): void
    {
        $file = $this->write(ImageWithMetadata::jpeg());
        $stripper = $this->stripperThat(static function () use ($file): void {
            file_put_contents($file . '.new', 'new rendition');
            rename($file . '.new', $file);
        });

        self::assertSame(RenditionFileStatus::Changed, (new RenditionFileStripper($stripper))->strip($file)->status);
        self::assertStringEqualsFile($file, 'new rendition');
        $this->assertNothingElseLeft();
    }

    public function testLinksAreNotFollowed(): void
    {
        $file = $this->write(ImageWithMetadata::jpeg());
        symlink($file, $this->directory . '/link.jpg');

        self::assertSame(RenditionFileStatus::Failed, $this->stripper()->strip($this->directory . '/link.jpg')->status);
        self::assertStringEqualsFile($file, ImageWithMetadata::jpeg());
    }

    private function stripper(): RenditionFileStripper
    {
        return new RenditionFileStripper(new MetadataStripper());
    }

    /**
     * @param \Closure(): mixed $meanwhile laeuft zwischen Lesen und Schreiben
     */
    private function stripperThat(\Closure $meanwhile): MetadataStripper
    {
        return new class($meanwhile) extends MetadataStripper {
            /** @param \Closure(): mixed $meanwhile */
            public function __construct(private readonly \Closure $meanwhile)
            {
            }

            public function strip(string $bytes): StrippedImage
            {
                ($this->meanwhile)();

                return parent::strip($bytes);
            }
        };
    }

    private function write(string $content): string
    {
        $file = $this->directory . '/photo.jpg';
        file_put_contents($file, $content);

        return $file;
    }

    private function assertNothingElseLeft(): void
    {
        self::assertSame(['.', '..', 'photo.jpg'], scandir($this->directory));
    }
}
