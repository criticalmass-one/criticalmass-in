<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\PostProcessor;

use App\Criticalmass\Image\Metadata\MetadataStripper;
use App\Criticalmass\Imagine\DataLoader\ImageRejectedException;
use App\Criticalmass\Imagine\PostProcessor\StripMetadataPostProcessor;
use Liip\ImagineBundle\Imagine\Filter\FilterConfiguration;
use Liip\ImagineBundle\Imagine\Filter\FilterManager;
use Liip\ImagineBundle\Model\Binary;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Criticalmass\Image\Metadata\ImageWithMetadata;

/**
 * Kein Filter gibt eine Fassung mit Metadaten der Quelle heraus, gleich wie
 * gross die Quelle ist.
 */
final class StripMetadataPostProcessorTest extends KernelTestCase
{
    public function testEveryFilterStripsMetadata(): void
    {
        $filters = $this->filters();
        self::assertNotEmpty($filters);

        foreach ($filters as $name => $config) {
            self::assertArrayHasKey(StripMetadataPostProcessor::class, $config['post_processors'] ?? [], sprintf('Filter %s laesst Metadaten stehen.', $name));
        }
    }

    /** Mit GD nicht aussagekraeftig: Es schreibt nie Metadaten. */
    #[RequiresPhpExtension('imagick')]
    #[RequiresPhpExtension('gd')]
    #[RequiresPhpExtension('exif')]
    public function testSmallPhotoLeavesEveryFilterWithoutMetadata(): void
    {
        $manager = self::getContainer()->get('liip_imagine.filter.manager');
        self::assertInstanceOf(FilterManager::class, $manager);

        foreach ($this->filters() as $filter => $config) {
            // public/images ist nicht versioniert und fehlt in der CI.
            $overrides = isset($config['filters']['watermark_image'])
                ? ['filters' => ['watermark_image' => ['image' => './assets/images/watermark/criticalmass.png']]]
                : [];

            // Kleiner als jede Zielgroesse, und groesser als die meisten.
            foreach ([[40, 30], [1000, 700]] as [$width, $height]) {
                $source = ImageWithMetadata::jpeg(6, false, $width, $height);
                $content = $manager->applyFilter(new Binary($source, 'image/jpeg', 'jpeg'), $filter, $overrides)->getContent();
                $exif = exif_read_data('data://image/jpeg;base64,' . base64_encode($content), null, true);
                $sections = array_diff_key(\is_array($exif) ? $exif : [], ['FILE' => true, 'COMPUTED' => true]);

                self::assertContains($sections, [[], ['IFD0' => ['Orientation' => 1]], ['IFD0' => ['Orientation' => 6]]], sprintf('%s bei %d × %d', $filter, $width, $height));
                self::assertStringNotContainsString(ImageWithMetadata::SECRET, $content, $filter);
                self::assertStringNotContainsString('GPSLatitude', $content, $filter);

                if (\array_key_exists('upright', $config['filters'] ?? [])) {
                    self::assertNotSame(6, $sections['IFD0']['Orientation'] ?? null, sprintf('%s: Schon aufgerichtet, die Kennung drehte das Bild ein zweites Mal.', $filter));
                } elseif (40 === $width) {
                    self::assertSame(['IFD0' => ['Orientation' => 6]], $sections, sprintf('%s: Unverkleinert braucht das Bild seine Drehkennung.', $filter));
                }
            }
        }
    }

    public function testRenditionThatCannotBeCheckedIsNotPublished(): void
    {
        $this->expectException(ImageRejectedException::class);
        (new StripMetadataPostProcessor(new MetadataStripper()))->process(new Binary('no image', 'image/jpeg', 'jpeg'));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function filters(): array
    {
        $configuration = self::getContainer()->get('liip_imagine.filter.configuration');
        self::assertInstanceOf(FilterConfiguration::class, $configuration);

        return $configuration->all();
    }
}
