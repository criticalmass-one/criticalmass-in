<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulator;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use Doctrine\Persistence\ManagerRegistry;
use Imagine\Gd\Imagine;
use Imagine\Image\Box;
use Imagine\Image\BoxInterface;
use Imagine\Image\ImageInterface;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;
use Imagine\Image\PointInterface;
use PHPUnit\Framework\TestCase;

/**
 * F31: Bereiche ueber den Bildrand liessen crop() scheitern (500). Sie werden jetzt
 * auf das Bild zugeschnitten. Mit GD statt Imagick, damit der Test ueberall laeuft.
 */
final class PhotoManipulatorCensorTest extends TestCase
{
    private const int SIZE = 100;

    /** @var list<array{int, int, int, int}> */
    private array $blurred = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('gd')) {
            self::markTestSkipped('GD fehlt.');
        }
    }

    /**
     * Senkrechte Streifen, ein Pixel breit, abwechselnd schwarz und weiss: Jede
     * Verpixelung ergibt dort Grau, ausserhalb bleibt Schwarz oder Weiss.
     */
    private function stripedImage(): ImageInterface
    {
        $palette = new RGB();
        $image = (new Imagine())->create(new Box(self::SIZE, self::SIZE), $palette->color('#ffffff'));
        $black = $palette->color('#000000');

        for ($x = 0; $x < self::SIZE; $x += 2) {
            $image->draw()->line(new Point($x, 0), new Point($x, self::SIZE - 1), $black);
        }

        return $image;
    }

    /**
     * @param list<array{x: int, y: int, width: int, height: int}> $areas
     */
    private function censor(ImageInterface $image, array $areas): ImageInterface
    {
        $storage = new class($image) implements PhotoStorageInterface {
            public function __construct(private readonly ImageInterface $image)
            {
            }

            public function exists(ManipulateablePhotoInterface $photo): bool
            {
                return true;
            }

            public function open(ManipulateablePhotoInterface $photo): ImageInterface
            {
                return $this->image;
            }

            public function save(ManipulateablePhotoInterface $photo, ImageInterface $image): string
            {
                return 'censored.jpg';
            }
        };

        // Merkt sich jeden verpixelten Bereich. Mit GD scheitert crop() ueber den
        // Rand nicht wie mit Imagick, deshalb prueft der Test die Bereiche selbst.
        $manipulator = new class($this->createStub(ManagerRegistry::class), $storage) extends PhotoManipulator {
            /** @var list<array{int, int, int, int}> */
            public array $blurred = [];

            protected function applyBlurArea(PointInterface $topLeftPoint, BoxInterface $dimension): void
            {
                $this->blurred[] = [$topLeftPoint->getX(), $topLeftPoint->getY(), $dimension->getWidth(), $dimension->getHeight()];

                parent::applyBlurArea($topLeftPoint, $dimension);
            }
        };
        $this->blurred = &$manipulator->blurred;
        $manipulator->open($this->createStub(ManipulateablePhotoInterface::class));
        $manipulator->censor($areas, self::SIZE);

        return $image;
    }

    private function isPureBlackOrWhite(ImageInterface $image, int $x, int $y): bool
    {
        $color = $image->getColorAt(new Point($x, $y));
        $red = $color->getValue('red');

        return \in_array($red, [0, 255], true);
    }

    public function testAreaBeyondRightAndBottomEdgeIsClippedAndBlurred(): void
    {
        $image = $this->censor($this->stripedImage(), [['x' => 80, 'y' => 80, 'width' => 60, 'height' => 60]]);

        self::assertSame([[80, 80, 20, 20]], $this->blurred, 'Der Bereich endet am Bildrand.');
        self::assertSame(self::SIZE, $image->getSize()->getWidth());
        self::assertSame(self::SIZE, $image->getSize()->getHeight());

        // Innerhalb des Bereichs verpixelt, ausserhalb unberuehrt.
        self::assertFalse($this->isPureBlackOrWhite($image, 90, 90));
        self::assertFalse($this->isPureBlackOrWhite($image, 99, 99));
        self::assertTrue($this->isPureBlackOrWhite($image, 50, 50));
        self::assertTrue($this->isPureBlackOrWhite($image, 79, 90));
        self::assertTrue($this->isPureBlackOrWhite($image, 90, 79));
    }

    /**
     * Ein Bereich ganz im Bild bleibt, wie er ist.
     */
    public function testAreaInsideTheImageIsBlurredUnchanged(): void
    {
        $image = $this->censor($this->stripedImage(), [['x' => 10, 'y' => 10, 'width' => 10, 'height' => 10]]);

        self::assertSame([[10, 10, 10, 10]], $this->blurred);
        self::assertFalse($this->isPureBlackOrWhite($image, 15, 15));
        self::assertTrue($this->isPureBlackOrWhite($image, 50, 50));
    }
}
