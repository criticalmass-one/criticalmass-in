<?php declare(strict_types=1);

namespace Tests\Criticalmass\SeoPage;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\SeoPage\PageMetadata;
use App\Criticalmass\SeoPage\SeoPage;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\User;
use App\EntityInterface\PhotoInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Yaml\Yaml;
use Vich\UploaderBundle\Storage\StorageInterface;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

final class SeoPageTest extends TestCase
{
    private PageMetadata $page;
    private MockObject&StorageInterface $storage;
    private MockObject&CacheManager $cacheManager;
    private MockObject&ObjectRouterInterface $objectRouter;
    private SeoPage $seoPage;

    protected function setUp(): void
    {
        $this->page = new PageMetadata('criticalmass.in');
        $this->storage = $this->createMock(StorageInterface::class);
        $this->cacheManager = $this->createMock(CacheManager::class);
        $this->objectRouter = $this->createMock(ObjectRouterInterface::class);

        $this->seoPage = new SeoPage($this->page, new UploaderHelper($this->storage), $this->cacheManager, $this->objectRouter);
    }

    #[Test]
    public function titleIsMirroredIntoOpenGraph(): void
    {
        $this->seoPage->setTitle('Critical Mass Hamburg');

        self::assertSame('Critical Mass Hamburg', $this->page->getTitle());
        self::assertSame('Critical Mass Hamburg', $this->page->getMetas()['property']['og:title']);
    }

    #[Test]
    public function descriptionFeedsBothMetaAndOpenGraph(): void
    {
        $this->seoPage->setDescription('Monthly ride');

        $metas = $this->page->getMetas();
        self::assertSame('Monthly ride', $metas['name']['description']);
        self::assertSame('Monthly ride', $metas['property']['og:description']);
    }

    #[Test]
    public function canonicalLinkAlsoSetsOgUrl(): void
    {
        $this->seoPage->setCanonicalLink('https://criticalmass.in/hamburg');

        self::assertSame('https://criticalmass.in/hamburg', $this->page->getLinkCanonical());
        self::assertSame('https://criticalmass.in/hamburg', $this->page->getMetas()['property']['og:url']);
    }

    #[Test]
    public function canonicalForObjectUsesAbsoluteObjectUrl(): void
    {
        $city = new City();
        $this->objectRouter->expects(self::once())
            ->method('generate')
            ->with($city, null, [], UrlGeneratorInterface::ABSOLUTE_URL)
            ->willReturn('https://criticalmass.in/hamburg');

        $this->seoPage->setCanonicalForObject($city);

        self::assertSame('https://criticalmass.in/hamburg', $this->page->getLinkCanonical());
    }

    /**
     * Jede Quelle braucht Filter, deren Loader in ihrem eigenen Speicher sucht.
     * Vorher liefen Fotos und Staedte ueber die Tour-Filter und bekamen 404.
     *
     * @return iterable<string, array{PhotoInterface, string, string}>
     */
    public static function previewSources(): iterable
    {
        yield 'ride' => [(new Ride())->setImageName('ride.jpg'), 'facebook_preview_image', 'twitter_summary_large_image'];
        yield 'city' => [(new City())->setImageName('city.jpg'), 'city_facebook_preview_image', 'city_twitter_summary_large_image'];
        yield 'photo' => [(new Photo())->setImageName('photo.jpg'), 'gallery_photo_standard', 'gallery_photo_standard'];
        yield 'photo blurred for guests' => [
            (new Photo())->setUser((new User())->setBlurGalleries(true))->setImageName('photo.jpg'),
            'gallery_photo_blurred',
            'gallery_photo_blurred',
        ];
    }

    #[Test]
    #[DataProvider('previewSources')]
    public function previewPhotoUsesTheFiltersOfItsSource(PhotoInterface $object, string $facebookFilter, string $twitterFilter): void
    {
        $this->storage->method('resolveUri')->with($object, 'imageFile')->willReturn('/' . $object->getImageName());
        $this->cacheManager->method('getBrowserPath')->willReturnCallback(
            static fn (string $path, string $filter): string => sprintf('https://cdn/%s%s', $filter, $path)
        );

        $this->seoPage->setPreviewPhoto($object);

        $metas = $this->page->getMetas();
        self::assertSame(sprintf('https://cdn/%s/%s', $facebookFilter, $object->getImageName()), $metas['property']['og:image']);
        self::assertSame(sprintf('https://cdn/%s/%s', $twitterFilter, $object->getImageName()), $metas['name']['twitter:image']);
        self::assertSame('summary_large_image', $metas['name']['twitter:card']);
    }

    /**
     * Die Filter muessen den Loader ihrer Quelle nutzen — sonst findet der
     * GuardedImageLoader die Datei nicht.
     */
    #[Test]
    public function previewFiltersUseTheLoaderOfTheirSource(): void
    {
        $config = Yaml::parseFile(__DIR__ . '/../../../config/packages/liip_imagine.yaml');
        $filterSets = $config['liip_imagine']['filter_sets'];

        $expected = [
            'facebook_preview_image' => 'ride_image_guarded_loader',
            'twitter_summary_large_image' => 'ride_image_guarded_loader',
            'city_facebook_preview_image' => 'city_image_guarded_loader',
            'city_twitter_summary_large_image' => 'city_image_guarded_loader',
            'gallery_photo_standard' => 'photo_guarded_loader',
        ];

        foreach ($expected as $filter => $loader) {
            self::assertSame($loader, $filterSets[$filter]['data_loader'] ?? null, $filter);
        }
    }

    #[Test]
    public function hiddenPhotoGetsNoPreview(): void
    {
        $this->cacheManager->expects(self::never())->method('getBrowserPath');

        $photo = new Photo();
        $photo->setImageName('hidden.jpg');
        $photo->setEnabled(false);

        $this->seoPage->setPreviewPhoto($photo);

        self::assertArrayNotHasKey('og:image', $this->page->getMetas()['property'] ?? []);
    }

    #[Test]
    public function previewPhotoWithoutImageIsIgnored(): void
    {
        $this->cacheManager->expects(self::never())->method('getBrowserPath');

        $this->seoPage->setPreviewPhoto(new Photo());

        self::assertArrayNotHasKey('og:image', $this->page->getMetas()['property'] ?? []);
    }

    #[Test]
    public function settersAreFluent(): void
    {
        self::assertSame($this->seoPage, $this->seoPage->setTitle('t'));
        self::assertSame($this->seoPage, $this->seoPage->setDescription('d'));
        self::assertSame($this->seoPage, $this->seoPage->setCanonicalLink('l'));
    }
}
