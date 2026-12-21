<?php declare(strict_types=1);

namespace App\Criticalmass\PhotoImport\Normalizer;

use App\Criticalmass\Image\Guard\HeifSignature;
use App\Criticalmass\Image\Guard\ImageBombGuard;
use App\Criticalmass\Image\Guard\ImagickResourceLimits;
use App\Criticalmass\Image\Guard\UnsafeImageException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Passes JPEG/PNG/WebP/GIF through unchanged and converts HEIC/HEIF to JPEG via
 * ImageMagick (preserving the EXIF profile, so date/GPS survive for matching and
 * gallery display). HEIC support requires ImageMagick with the libheif delegate
 * (present in production via the LiipImagine imagick driver); when it is missing
 * the conversion fails closed with a clear message instead of a 500.
 *
 * HEIC is only handed to ImageMagick after its ftyp box carries a HEIF brand, and
 * then with the coder forced (`heic:`): before, ImageMagick picked the coder from
 * the file's magic bytes, so an MVG/SVG file named x.heic rendered server files
 * into the preview (finding F1, 21.12.2026). ImageMagick's own error message is
 * logged, never shown to the uploader.
 */
final class ImagickPhotoNormalizer implements PhotoNormalizerInterface
{
    private const string FAILED = 'Die HEIC-Datei konnte nicht konvertiert werden.';

    private readonly LoggerInterface $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    private const PASSTHROUGH = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    private const HEIC = ['heic', 'heif'];

    public function normalize(string $filePath, string $originalName): NormalizedImage
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (isset(self::PASSTHROUGH[$extension])) {
            $bytes = @file_get_contents($filePath);

            if ($bytes === false) {
                throw new \RuntimeException('Die Bilddatei konnte nicht gelesen werden.');
            }

            return new NormalizedImage($bytes, self::PASSTHROUGH[$extension], $extension === 'jpeg' ? 'jpg' : $extension);
        }

        if (\in_array($extension, self::HEIC, true)) {
            return $this->convertHeicToJpeg($filePath);
        }

        throw new \RuntimeException(sprintf('Das Bildformat „.%s“ wird nicht unterstützt.', $extension));
    }

    private function convertHeicToJpeg(string $filePath): NormalizedImage
    {
        if (!HeifSignature::matchesFile($filePath)) {
            throw new \RuntimeException('Die Datei ist keine gültige HEIC/HEIF-Datei.');
        }

        if (!\extension_loaded('imagick')) {
            throw new \RuntimeException('HEIC/HEIF wird auf diesem Server nicht unterstützt (ImageMagick nicht verfügbar).');
        }

        $imagick = new \Imagick();

        if ([] === $imagick->queryFormats('HEIC')) {
            throw new \RuntimeException('HEIC/HEIF wird auf diesem Server nicht unterstützt (kein HEIF-Delegate).');
        }

        ImagickResourceLimits::apply();

        // Nur das erste Bild einer HEIF-Sammlung, und immer mit festem Coder.
        $source = 'heic:' . $filePath . '[0]';

        try {
            $imagick->pingImage($source);
            ImageBombGuard::assertDimensions($imagick->getImageWidth(), $imagick->getImageHeight());
            $imagick->clear();

            $imagick->readImage($source);
            $imagick->setImageFormat('jpeg');
            $imagick->setImageCompressionQuality(90);
            // EXIF-Profil NICHT strippen → Datum/GPS bleiben erhalten.
            $bytes = $imagick->getImageBlob();
        } catch (UnsafeImageException $exception) {
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        } catch (\ImagickException $exception) {
            $this->logger->warning('HEIC conversion failed', ['exception' => $exception]);

            throw new \RuntimeException(self::FAILED, 0, $exception);
        } finally {
            $imagick->clear();
        }

        return new NormalizedImage($bytes, 'image/jpeg', 'jpg');
    }
}
