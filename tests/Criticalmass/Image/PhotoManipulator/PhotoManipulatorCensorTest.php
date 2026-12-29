<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator;

use App\Criticalmass\Image\PhotoManipulator\CensorAreaOutsideImageException;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulator;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use Doctrine\Persistence\ManagerRegistry;
use Imagine\Image\Box;
use Imagine\Image\BoxInterface;
use Imagine\Image\ImageInterface;
use Imagine\Image\ImagineInterface;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;
use Imagine\Image\PointInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zensierte Flaechen muessen deckend und grob genug sein, dass sich der Inhalt
 * nicht zurueckgewinnen laesst, und sie duerfen nichts ausserhalb veraendern.
 *
 * F31: Bereiche ueber den Bildrand liessen crop() scheitern (500). Sie werden
 * auf das Bild zugeschnitten.
 *
 * Jeder Test laeuft mit jedem vorhandenen Treiber: GD (lokal) und Imagick
 * (Produktion, CI).
 */
final class PhotoManipulatorCensorTest extends TestCase
{
    /** @var list<array{int, int, int, int}> */
    private array $censored = [];

    /** @return iterable<string, array{class-string<ImagineInterface>, string}> */
    public static function drivers(): iterable
    {
        yield 'gd' => [\Imagine\Gd\Imagine::class, 'gd'];
        yield 'imagick' => [\Imagine\Imagick\Imagine::class, 'imagick'];
    }

    /** @param class-string<ImagineInterface> $class */
    private function imagine(string $class, string $extension): ImagineInterface
    {
        if (!\extension_loaded($extension)) {
            self::markTestSkipped(sprintf('%s fehlt.', $extension));
        }

        return new $class();
    }

    /**
     * Jeder Bildpunkt traegt eine eigene Farbe (Rot aus x, Gruen aus y, Blau aus
     * beiden): Ein unveraenderter Punkt laesst sich so exakt wiedererkennen,
     * und eine Flaeche mit wenigen Farben ist sicher zensiert.
     */
    private function patternImage(ImagineInterface $imagine, int $width, int $height): ImageInterface
    {
        $palette = new RGB();
        $image = $imagine->create(new Box($width, $height), $palette->color('#ffffff'));

        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $image->draw()->dot(new Point($x, $y), $palette->color(self::patternColor($x, $y)));
            }
        }

        return $image;
    }

    /** @return array{int, int, int} */
    private static function patternColor(int $x, int $y): array
    {
        return [($x * 7) % 256, ($y * 11) % 256, ($x * 3 + $y * 5) % 256];
    }

    /**
     * @param list<array{x: int|float, y: int|float, width: int|float, height: int|float}> $areas
     */
    private function censor(ImageInterface $image, array $areas, int $displayWidth, bool $paint = true): ImageInterface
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

        // Merkt sich jede zensierte Flaeche in Bildpunkten des Originals.
        $manipulator = new class($this->createStub(ManagerRegistry::class), $storage) extends PhotoManipulator {
            /** @var list<array{int, int, int, int}> */
            public array $censored = [];

            /** Ohne Malen laesst sich die Umrechnung an beliebig grossen Bildern pruefen. */
            public bool $paint = true;

            protected function mosaicTiles(PointInterface $topLeftPoint, BoxInterface $dimension): array
            {
                return $this->paint ? parent::mosaicTiles($topLeftPoint, $dimension) : [];
            }

            protected function applyMosaicArea(PointInterface $topLeftPoint, BoxInterface $dimension, array $tiles): void
            {
                $this->censored[] = [$topLeftPoint->getX(), $topLeftPoint->getY(), $dimension->getWidth(), $dimension->getHeight()];

                parent::applyMosaicArea($topLeftPoint, $dimension, $tiles);
            }
        };
        $manipulator->paint = $paint;
        $this->censored = &$manipulator->censored;
        $manipulator->open($this->createStub(ManipulateablePhotoInterface::class));
        $manipulator->censor($areas, $displayWidth);

        return $image;
    }

    /** @return array{int, int, int} */
    private function colorAt(ImageInterface $image, int $x, int $y): array
    {
        $color = $image->getColorAt(new Point($x, $y));

        return [$color->getValue('red'), $color->getValue('green'), $color->getValue('blue')];
    }

    private function isUntouched(ImageInterface $image, int $x, int $y): bool
    {
        return self::patternColor($x, $y) === $this->colorAt($image, $x, $y);
    }

    /**
     * Die verschiedenen Farben aller Bildpunkte einer Flaeche.
     *
     * @return array<string, true>
     */
    private function colorsIn(ImageInterface $image, int $left, int $top, int $width, int $height): array
    {
        $colors = [];

        for ($y = $top; $y < $top + $height; ++$y) {
            for ($x = $left; $x < $left + $width; ++$x) {
                $colors[implode(',', $this->colorAt($image, $x, $y))] = true;
            }
        }

        return $colors;
    }

    /**
     * Jeder Punkt unmittelbar um die Flaeche herum ist unveraendert.
     */
    private function assertBorderUntouched(ImageInterface $image, int $left, int $top, int $width, int $height): void
    {
        $size = $image->getSize();

        for ($x = $left - 1; $x <= $left + $width; ++$x) {
            foreach ([$top - 1, $top + $height] as $y) {
                if ($x >= 0 && $y >= 0 && $x < $size->getWidth() && $y < $size->getHeight()) {
                    self::assertTrue($this->isUntouched($image, $x, $y), sprintf('Punkt %d/%d ausserhalb der Flaeche wurde veraendert.', $x, $y));
                }
            }
        }

        for ($y = $top; $y < $top + $height; ++$y) {
            foreach ([$left - 1, $left + $width] as $x) {
                if ($x >= 0 && $x < $size->getWidth()) {
                    self::assertTrue($this->isUntouched($image, $x, $y), sprintf('Punkt %d/%d ausserhalb der Flaeche wurde veraendert.', $x, $y));
                }
            }
        }
    }

    /** @param class-string<ImagineInterface> $class */
    #[DataProvider('drivers')]
    public function testEveryPixelOfTheAreaCarriesOneOfAFewColours(string $class, string $extension): void
    {
        $image = $this->censor($this->patternImage($this->imagine($class, $extension), 120, 90), [['x' => 20, 'y' => 10, 'width' => 60, 'height' => 40]], 120);

        self::assertSame([[20, 10, 60, 40]], $this->censored);

        // 60 x 40 Punkte, Kachel 12: 5 x 4 Kacheln.
        $colors = $this->colorsIn($image, 20, 10, 60, 40);
        self::assertLessThanOrEqual(20, \count($colors));
        self::assertGreaterThan(1, \count($colors));

        // Kein Punkt der Flaeche zeigt noch den Inhalt von vorher als Muster:
        // Jede Kachel ist in sich einfarbig.
        for ($row = 0; $row < 4; ++$row) {
            for ($column = 0; $column < 5; ++$column) {
                self::assertCount(1, $this->colorsIn($image, 20 + $column * 12, 10 + $row * 12, 12, $row < 3 ? 12 : 4), sprintf('Kachel %d/%d ist nicht einfarbig.', $column, $row));
            }
        }

        $this->assertBorderUntouched($image, 20, 10, 60, 40);
        self::assertTrue($this->isUntouched($image, 0, 0));
        self::assertTrue($this->isUntouched($image, 119, 89));
    }

    /**
     * Der fruehere Weichzeichner liess grosse Flaechen erkennbar: Die Zahl der
     * Stuetzstellen wuchs mit der Flaeche. Jetzt bleibt es bei hoechstens 25.
     *
     * @param class-string<ImagineInterface> $class
     */
    #[DataProvider('drivers')]
    public function testALargeAreaStillCarriesAtMostTwentyFiveColours(string $class, string $extension): void
    {
        $image = $this->censor($this->patternImage($this->imagine($class, $extension), 420, 420), [['x' => 10, 'y' => 10, 'width' => 400, 'height' => 400]], 420);

        self::assertSame([[10, 10, 400, 400]], $this->censored);
        self::assertLessThanOrEqual(25, \count($this->colorsIn($image, 10, 10, 400, 400)));
        $this->assertBorderUntouched($image, 10, 10, 400, 400);
    }

    /**
     * Eine kleine Flaeche darf nicht in Kacheln von einem Bildpunkt zerfallen
     * — das gaebe das Original unveraendert wieder.
     *
     * @param class-string<ImagineInterface> $class
     */
    #[DataProvider('drivers')]
    public function testASmallAreaBecomesOneColour(string $class, string $extension): void
    {
        $image = $this->censor($this->patternImage($this->imagine($class, $extension), 40, 40), [['x' => 10, 'y' => 10, 'width' => 5, 'height' => 5]], 40);

        self::assertCount(1, $this->colorsIn($image, 10, 10, 5, 5));
        $this->assertBorderUntouched($image, 10, 10, 5, 5);
    }

    /** @param class-string<ImagineInterface> $class */
    #[DataProvider('drivers')]
    public function testAreaBeyondRightAndBottomEdgeIsClipped(string $class, string $extension): void
    {
        $image = $this->censor($this->patternImage($this->imagine($class, $extension), 100, 100), [['x' => 80, 'y' => 80, 'width' => 60, 'height' => 60]], 100);

        self::assertSame([[80, 80, 20, 20]], $this->censored, 'Der Bereich endet am Bildrand.');
        self::assertSame(100, $image->getSize()->getWidth());
        self::assertSame(100, $image->getSize()->getHeight());
        self::assertLessThanOrEqual(9, \count($this->colorsIn($image, 80, 80, 20, 20)));
        self::assertFalse($this->isUntouched($image, 99, 99));
        $this->assertBorderUntouched($image, 80, 80, 20, 20);
    }

    /**
     * Die Flaechen kommen im Mass der angezeigten Fassung und werden auf das
     * groessere Original umgerechnet. Gerundet wird nach aussen, damit am
     * rechten und unteren Rand kein Streifen stehen bleibt.
     *
     * @param class-string<ImagineInterface> $class
     */
    #[DataProvider('drivers')]
    public function testScaledAreasAreRoundedOutwards(string $class, string $extension): void
    {
        // Original 150 breit, Fassung 40 breit: Faktor 3,75.
        $image = $this->censor($this->patternImage($this->imagine($class, $extension), 150, 120), [['x' => 3, 'y' => 5, 'width' => 7, 'height' => 9]], 40);

        // 3 * 3,75 = 11,25 -> 11; 10 * 3,75 = 37,5 -> 38; 5 * 3,75 = 18,75 -> 18; 14 * 3,75 = 52,5 -> 53.
        self::assertSame([[11, 18, 27, 35]], $this->censored);
        self::assertFalse($this->isUntouched($image, 37, 52), 'Der letzte angeschnittene Punkt gehoert zur Flaeche.');
        self::assertLessThanOrEqual(25, \count($this->colorsIn($image, 11, 18, 27, 35)));
        $this->assertBorderUntouched($image, 11, 18, 27, 35);
    }

    /**
     * Der Umrechnungsfaktor stammt aus der Breite, die Hoehe der gezeigten
     * Fassung ist gerundet. Eine Flaeche bis an deren unteren Rand muss im
     * Original trotzdem bis zur letzten Zeile reichen.
     *
     * @param class-string<ImagineInterface> $class
     */
    #[DataProvider('drivers')]
    public function testAreaDownToTheBottomOfTheRenditionReachesTheLastRowOfTheOriginal(string $class, string $extension): void
    {
        // Original 400 x 600, Fassung 107 x 160: 160 * 400 / 107 = 598,1 -> 599 statt 600.
        $image = $this->censor($this->patternImage($this->imagine($class, $extension), 400, 600), [['x' => 53, 'y' => 106, 'width' => 54, 'height' => 54]], 107);

        self::assertSame([[198, 396, 202, 204]], $this->censored);

        for ($x = 198; $x < 400; ++$x) {
            self::assertFalse($this->isUntouched($image, $x, 599), sprintf('Punkt %d/599 in der letzten Zeile ist unzensiert.', $x));
        }

        // Eine Flaeche, die eine Anzeigezeile hoeher endet, wird nicht bis zum Rand gezogen.
        $this->censor($this->patternImage($this->imagine($class, $extension), 400, 600), [['x' => 53, 'y' => 106, 'width' => 54, 'height' => 52]], 107);
        self::assertSame([[198, 396, 202, 195]], $this->censored);
    }

    /**
     * Die Faelle aus der Pruefung in voller Groesse, nur gerechnet.
     *
     * @param array{int, int} $original
     * @param array{int, int} $rendition
     */
    #[DataProvider('renditionSizes')]
    public function testBottomEdgeOfRealPhotoSizes(array $original, array $rendition): void
    {
        $image = $this->createStub(ImageInterface::class);
        $image->method('getSize')->willReturn(new Box($original[0], $original[1]));

        $half = intdiv($rendition[0], 2);
        $top = (int) floor($rendition[1] * 0.66);

        $this->censor($image, [['x' => $half, 'y' => $top, 'width' => $rendition[0] - $half, 'height' => $rendition[1] - $top]], $rendition[0], false);

        self::assertCount(1, $this->censored);
        [$left, $areaTop, $width, $height] = $this->censored[0];
        self::assertSame($original[0], $left + $width, 'Die Flaeche reicht bis zur letzten Spalte.');
        self::assertSame($original[1], $areaTop + $height, 'Die Flaeche reicht bis zur letzten Zeile.');
    }

    /** @return iterable<string, array{array{int, int}, array{int, int}}> */
    public static function renditionSizes(): iterable
    {
        yield '4000x6000' => [[4000, 6000], [1067, 1600]];
        yield '6000x3999' => [[6000, 3999], [1600, 1066]];
        yield '3024x4032' => [[3024, 4032], [1200, 1600]];
        yield '5184x3457' => [[5184, 3457], [1600, 1067]];
        yield '3000x4003' => [[3000, 4003], [1199, 1600]];
        yield '1200x800 unverkleinert' => [[1200, 800], [1200, 800]];
    }

    /**
     * Beide Flaechen lesen ihre Farben aus dem unveraenderten Bild.
     *
     * @param class-string<ImagineInterface> $class
     */
    #[DataProvider('drivers')]
    public function testOverlappingAreasDoNotInfluenceEachOther(string $class, string $extension): void
    {
        $imagine = $this->imagine($class, $extension);

        $alone = $this->censor($this->patternImage($imagine, 100, 100), [['x' => 30, 'y' => 30, 'width' => 40, 'height' => 40]], 100);
        $both = $this->censor($this->patternImage($imagine, 100, 100), [
            ['x' => 10, 'y' => 10, 'width' => 40, 'height' => 40],
            ['x' => 30, 'y' => 30, 'width' => 40, 'height' => 40],
        ], 100);

        self::assertCount(2, $this->censored);

        // Die zweite Flaeche liegt zuoberst und sieht aus, als gaebe es die erste nicht.
        for ($y = 30; $y < 70; $y += 3) {
            for ($x = 30; $x < 70; $x += 3) {
                self::assertSame($this->colorAt($alone, $x, $y), $this->colorAt($both, $x, $y));
            }
        }
    }

    /** @param class-string<ImagineInterface> $class */
    #[DataProvider('drivers')]
    public function testAreasOutsideTheImageAreRefused(string $class, string $extension): void
    {
        $image = $this->patternImage($this->imagine($class, $extension), 100, 50);

        try {
            // x liegt in der Breite, y unterhalb des Bildes.
            $this->censor($image, [['x' => 10, 'y' => 60, 'width' => 20, 'height' => 20]], 100);
            self::fail('Eine Flaeche ausserhalb des Bildes darf nicht als Erfolg gelten.');
        } catch (CensorAreaOutsideImageException) {
        }

        self::assertSame([], $this->censored);
        self::assertTrue($this->isUntouched($image, 15, 49));
    }

    /** @param class-string<ImagineInterface> $class */
    #[DataProvider('drivers')]
    public function testAnAreaOutsideIsSkippedWhileAnotherIsApplied(string $class, string $extension): void
    {
        $this->censor($this->patternImage($this->imagine($class, $extension), 100, 50), [
            ['x' => 10, 'y' => 60, 'width' => 20, 'height' => 20],
            ['x' => 10, 'y' => 10, 'width' => 20, 'height' => 20],
        ], 100);

        self::assertSame([[10, 10, 20, 20]], $this->censored);
    }
}
