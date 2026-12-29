<?php declare(strict_types=1);

namespace Tests\Criticalmass\PhotoImport\Normalizer;

use App\Criticalmass\PhotoImport\Normalizer\ImagickPhotoNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fund F1: Die HEIC-Umwandlung liess ImageMagick das Format selbst erkennen.
 * Eine MVG-, SVG- oder Textdatei unter dem Namen .heic las so Serverdateien
 * (etwa .env.local) ins Vorschaubild. Jetzt muss die Datei eine HEIF-Signatur
 * haben, bevor ImageMagick sie ueberhaupt sieht — und gelesen wird sie nur
 * noch mit erzwungenem HEIC-Decoder.
 */
final class ImagickPhotoNormalizerTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function file(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'heic_');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function getarnteDateien(): array
    {
        return [
            'MVG liest .env.local' => ["push graphic-context\nviewbox 0 0 640 480\nimage over 0,0 0,0 'text:/app/.env.local'\npop graphic-context\n"],
            'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><image href="text:/etc/passwd" width="10" height="10"/></svg>'],
            'MSL' => ['<?xml version="1.0"?><image><read filename="/etc/passwd"/></image>'],
            'Text' => ["APP_SECRET=geheim\n"],
            'MP4 statt HEIF' => [pack('N', 20) . 'ftypisom' . "\x00\x00\x02\x00" . 'mp41'],
        ];
    }

    #[DataProvider('getarnteDateien')]
    public function testAFileWithoutHeifSignatureNeverReachesImageMagick(string $content): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('keine gültige HEIC/HEIF-Datei');

        (new ImagickPhotoNormalizer())->normalize($this->file($content), 'urlaub.heic');
    }

    public function testTheSameAppliesToHeif(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('keine gültige HEIC/HEIF-Datei');

        (new ImagickPhotoNormalizer())->normalize($this->file("push graphic-context\n"), 'urlaub.HEIF');
    }
}
