<?php declare(strict_types=1);

namespace Tests\Twig;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Fotos kommen in Templates nur ueber `photo_image_url(photo, filter)`.
 *
 * `vich_uploader_asset(photo)|imagine_filter('gallery_photo_*')` zeigt fuer nicht
 * oeffentliche Fotos (deaktiviert, geloescht, Tour mit eingeschraenktem
 * Fotozugriff) auf ein Bild, das der Liip-Loader verweigert — berechtigte
 * Personen saehen ein kaputtes Bild. Der Test faengt auch Templates, die beim
 * Mergen von main in andere Zweige (etwa die v2-Ansicht) dazukommen.
 */
final class PhotoImageTemplateGuardTest extends TestCase
{
    public function testNoTemplateRendersAGalleryFilterDirectly(): void
    {
        $offenders = [];

        $finder = (new Finder())->files()->in(\dirname(__DIR__, 2) . '/templates')->name('*.twig');

        foreach ($finder as $file) {
            foreach (explode("\n", $file->getContents()) as $number => $line) {
                if (1 === preg_match('/imagine_filter\(\s*[\'"]gallery_photo_/', $line)) {
                    $offenders[] = sprintf('%s:%d', $file->getRelativePathname(), $number + 1);
                }
            }
        }

        self::assertSame([], $offenders, 'Fotos ueber photo_image_url(photo, filter) einbinden, nicht ueber imagine_filter.');
    }
}
