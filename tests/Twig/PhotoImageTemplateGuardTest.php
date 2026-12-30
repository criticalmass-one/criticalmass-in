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

    /**
     * Grosse Fassungen brauchen in der neuen Ansicht die Entscheidung, ob Gaeste
     * nur das verpixelte Foto sehen. Sie faellt an genau zwei Stellen;
     * Zensieren ist nur fuer Leute, die das Foto bearbeiten duerfen.
     */
    public function testOnlyTheBlurringTemplatesUseLargeRenditionsInTheNewDesign(): void
    {
        $offenders = [];

        $finder = (new Finder())->files()->in(\dirname(__DIR__, 2) . '/templates/v2')->name('*.twig')
            ->notPath(['Photo/_image.html.twig', 'Photo/show.html.twig', 'PhotoManagement/censor.html.twig']);

        foreach ($finder as $file) {
            if (1 === preg_match('/gallery_photo_(standard|large)/', $file->getContents())) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $offenders, 'Grosse Fotos ueber v2/Photo/_image.html.twig einbinden.');
    }
}
