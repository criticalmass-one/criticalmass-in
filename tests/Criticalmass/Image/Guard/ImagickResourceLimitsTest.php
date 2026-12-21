<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\Guard;

use App\Criticalmass\Image\Guard\ImageLimits;
use App\Criticalmass\Image\Guard\ImagickResourceLimits;
use PHPUnit\Framework\TestCase;

final class ImagickResourceLimitsTest extends TestCase
{
    /**
     * Einwand zu #1674: Die Zeitgrenze von ImageMagick zaehlt ab dem ersten
     * Bild des Prozesses, nicht je Bild, und beendet ihn danach fatal. In einem
     * langlebigen FPM-Prozess traefe das die naechste berechtigte Fassung.
     */
    public function testNoProcessWideTimeLimitIsSet(): void
    {
        self::assertArrayNotHasKey('RESOURCETYPE_TIME', ImagickResourceLimits::limits());
        self::assertArrayNotHasKey('RESOURCETYPE_THROTTLE', ImagickResourceLimits::limits());
    }

    public function testTheSideLimitMatchesWhatTheGuardLetsThrough(): void
    {
        $limits = ImagickResourceLimits::limits();

        self::assertSame(ImageLimits::rendering()->maxWidth, $limits['RESOURCETYPE_WIDTH']);
        self::assertSame(ImageLimits::upload()->maxWidth, $limits['RESOURCETYPE_WIDTH'], 'Ein angenommener Upload muss sich auch berechnen lassen.');
        self::assertSame(ImageLimits::rendering()->maxFrames, $limits['RESOURCETYPE_LISTLENGTH']);
    }
}
