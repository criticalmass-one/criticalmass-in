<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\DataLoader;

use App\Criticalmass\Imagine\DataLoader\PhotoOrientationLoader;
use App\Entity\Photo;
use App\Repository\PhotoRepository;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Liip\ImagineBundle\Imagine\Filter\FilterManager;
use Liip\ImagineBundle\Model\Binary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Tests\Criticalmass\Image\Orientation\OrientedJpeg;

/** Die Galerie-Fassungen mit den echten Filtern aus liip_imagine.yaml. */
#[RequiresPhpExtension('imagick')]
#[RequiresPhpExtension('exif')]
final class PhotoOrientationLoaderTest extends KernelTestCase
{
    /** Gross genug zum Verkleinern in jedem Filter, und klein genug, um unveraendert zu bleiben. */
    private const array SCALES = ['verkleinert' => 20, 'klein' => 1];

    private const string WATERMARK = '/public/images/watermark/criticalmass.png';

    private ?string $copiedWatermark = null;

    /** Das Wasserzeichen kopiert sonst erst der Frontend-Build nach public/. */
    protected function setUp(): void
    {
        $root = \dirname(__DIR__, 4);

        if (!is_file($root . self::WATERMARK)) {
            $this->copiedWatermark = $root . self::WATERMARK;
            (new Filesystem())->copy($root . '/assets/images/watermark/criticalmass.png', $this->copiedWatermark);
        }
    }

    protected function tearDown(): void
    {
        if (null !== $this->copiedWatermark) {
            (new Filesystem())->remove($this->copiedWatermark);
        }

        parent::tearDown();
    }

    #[DataProvider('renditions')]
    public function testUneditedPhotoIsTurnedUpright(string $filter, int $orientation, int $scale): void
    {
        foreach ([null, '', 'photo.jpg'] as $backupName) {
            $this->assertUpright($this->render($filter, OrientedJpeg::create($orientation, $scale), $backupName));

            if ($scale > 1) {
                break;
            }
        }
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function renditions(): iterable
    {
        foreach (['thumb', 'standard', 'large', 'blurred'] as $filter) {
            foreach (self::SCALES as $name => $scale) {
                foreach ($scale > 1 ? [6] : [1, 3, 5, 6, 8] as $orientation) {
                    yield sprintf('%s, %s, Kennung %d', $filter, $name, $orientation) => ['gallery_photo_' . $filter, $orientation, $scale];
                }
            }
        }
    }

    #[DataProvider('staleOrientations')]
    public function testEditedPhotoStaysAsItIs(int $orientation): void
    {
        $this->assertUpright($this->render('gallery_photo_thumb', OrientedJpeg::createWithStaleOrientation($orientation), 'backup.jpg'));
    }

    /** @return iterable<string, array{int}> */
    public static function staleOrientations(): iterable
    {
        yield 'auf dem Kopf' => [3];
        yield 'rechts gedreht' => [6];
        yield 'links gedreht' => [8];
    }

    private function render(string $filter, string $content, ?string $backupName): string
    {
        $photo = new Photo();
        $photo->setImageName('photo.jpg');
        $photo->setBackupName($backupName);

        $repository = $this->createStub(PhotoRepository::class);
        $repository->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?Photo => ['imageName' => 'photo.jpg'] === $criteria ? $photo : null);

        $inner = $this->createStub(LoaderInterface::class);
        $inner->method('find')->willReturn(new Binary($content, 'image/jpeg', 'jpeg'));

        $binary = (new PhotoOrientationLoader($inner, $repository))->find('/photo.jpg');
        self::assertInstanceOf(BinaryInterface::class, $binary);
        self::assertSame(['image/jpeg', 'jpeg'], [$binary->getMimeType(), $binary->getFormat()]);

        $filterManager = self::getContainer()->get('liip_imagine.filter.manager');
        self::assertInstanceOf(FilterManager::class, $filterManager);

        return $filterManager->applyFilter($binary, $filter)->getContent();
    }

    private function assertUpright(string $rendition): void
    {
        [$width, $height, $top, $left] = OrientedJpeg::describe($rendition);

        self::assertEqualsWithDelta(OrientedJpeg::HEIGHT / OrientedJpeg::WIDTH, $height / $width, 0.02, 'Hochkant.');
        // Unten rechts liegt das Wasserzeichen.
        self::assertSame(['red', 'blue'], [$top, $left]);
        self::assertSame(1, OrientedJpeg::orientationOf($rendition), 'Sonst drehte der Browser ein zweites Mal.');
    }
}
