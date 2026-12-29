<?php declare(strict_types=1);

namespace Tests\Criticalmass\PhotoImport\Review;

use App\Criticalmass\PhotoImport\Review\CandidatePreviewThumbnailer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Tests\Criticalmass\Image\Guard\ImageBombGuardTest;

class CandidatePreviewThumbnailerTest extends TestCase
{
    /**
     * Invalid input yields null in every environment: without ImageMagick the guard
     * returns null, and with it the decode fails and is caught — so the caller can
     * always rely on the null fallback.
     */
    public function testInvalidImageYieldsNull(): void
    {
        self::assertNull((new CandidatePreviewThumbnailer())->thumbnail('this is not an image'));
    }

    public function testEmptyInputYieldsNull(): void
    {
        self::assertNull((new CandidatePreviewThumbnailer())->thumbnail(''));
    }

    /**
     * Fund G10: Jeder GET auf die Vorschau dekodierte das volle Bild neu. Jetzt
     * entsteht das Vorschaubild einmal je Kandidat — auch ein Fehlschlag.
     */
    public function testThePreviewIsComputedOncePerCandidate(): void
    {
        $thumbnailer = new CandidatePreviewThumbnailer(cache: new ArrayAdapter());
        $reads = 0;
        $load = static function () use (&$reads): string {
            ++$reads;

            return 'kein Bild';
        };

        for ($i = 0; $i < 5; ++$i) {
            self::assertNull($thumbnailer->cachedThumbnail('2026/12/abc.jpg', $load));
        }

        self::assertSame(1, $reads);

        $thumbnailer->cachedThumbnail('2026/12/def.jpg', $load);
        self::assertSame(2, $reads, 'Ein anderer Kandidat ist ein eigener Eintrag.');
    }

    /**
     * Bildbomben werden gar nicht erst dekodiert (Fund G2/G10), egal ob
     * ImageMagick installiert ist.
     */
    public function testABombIsNotDecoded(): void
    {
        $start = microtime(true);

        self::assertNull((new CandidatePreviewThumbnailer())->thumbnail(ImageBombGuardTest::png(100_000, 100_000)));
        self::assertNull((new CandidatePreviewThumbnailer())->thumbnail(ImageBombGuardTest::gif(500)));

        self::assertLessThan(3.0, microtime(true) - $start);
    }

    public function testAnSvgDisguisedAsJpegIsNotRendered(): void
    {
        self::assertNull((new CandidatePreviewThumbnailer())->thumbnail('<svg xmlns="http://www.w3.org/2000/svg"><image href="text:/etc/passwd"/></svg>'));
    }

    public function testARealPhotoGetsAThumbnailWhereImageMagickExists(): void
    {
        if (!\extension_loaded('imagick')) {
            self::markTestSkipped('Ohne Imagick gibt es kein Vorschaubild.');
        }

        $image = imagecreatetruecolor(1200, 900);
        ob_start();
        imagejpeg($image);
        $thumbnail = (new CandidatePreviewThumbnailer())->thumbnail((string) ob_get_clean());

        self::assertNotNull($thumbnail);
        $size = getimagesizefromstring($thumbnail);
        self::assertNotFalse($size);
        self::assertLessThanOrEqual(320, max($size[0], $size[1]));
    }
}
