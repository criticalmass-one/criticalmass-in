<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Imagine\Rendition\ClosedPlaceImages;
use App\Criticalmass\Image\HiddenPhoto\PublicPhotoImages;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Timeline\Item\PhotoCommentItem;
use App\Criticalmass\Timeline\Item\RidePhotoItem;
use App\Command\Photo\ConcealPhotoRenditionsCommand;
use App\Design\DesignChoice;
use App\Entity\Photo;
use App\Entity\Post;
use Doctrine\DBAL\Connection;
use Imagine\Gd\Imagine as GdImagine;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Laesst jemand seine Fotos vor Gaesten verschwimmen, sehen Gaeste in jeder Ausgabe
 * nur die verschwommene Fassung, und nur sie liegt unter public/media/cache.
 */
final class BlurredPhotoRenditionTest extends AbstractControllerTestCase
{
    private const string PHOTO = 'hamburg_ride_001.jpg';
    private const string OWNER = 'testuser@criticalmass.in';
    private const string OTHER = 'cyclist@criticalmass.in';

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['FEATURE_DESIGN_V2'] = 'true';
    }

    protected function tearDown(): void
    {
        $this->connection()->executeStatement('UPDATE app_user SET blurgalleries = false');
        (new Filesystem())->remove($this->files);
        unset($_ENV['FEATURE_DESIGN_V2']);

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function pages(): iterable
    {
        foreach ([DesignChoice::V1, DesignChoice::V2] as $design) {
            foreach (['photo', 'gallery', 'ride', 'city', 'examples'] as $page) {
                yield $page . ' ' . $design => [$design, $page];
            }
        }
    }

    #[DataProvider('pages')]
    public function testGuestsGetOnlyTheBlurredRenditionOnEveryPage(string $design, string $page): void
    {
        $client = $this->client($design);
        $url = $this->url($page);

        $client->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $html = (string) $client->getResponse()->getContent();
        $id = $this->photo()->getId();

        self::assertDoesNotMatchRegularExpression('#gallery_photo_(thumb|standard|large)/' . preg_quote(self::PHOTO, '#') . '#', $html);
        self::assertStringNotContainsString(sprintf('/photo/%d/image/', $id), $html);
        $shown = str_contains($html, 'gallery_photo_blurred/' . self::PHOTO);

        $this->loginAs($client, self::OTHER);
        $client->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $html = (string) $client->getResponse()->getContent();

        self::assertDoesNotMatchRegularExpression('#gallery_photo_(thumb|standard|large)/' . preg_quote(self::PHOTO, '#') . '#', $html, 'Die oeffentliche Adresse gibt es fuer niemanden.');
        self::assertSame($shown, str_contains($html, sprintf('/photo/%d/image/', $id)), 'Angemeldete sehen das Bild an derselben Stelle unverschwommen.');

        if ('city' !== $page && 'examples' !== $page && !('ride' === $page && DesignChoice::V1 === $design)) {
            self::assertTrue($shown, 'Die Seite zeigt das Foto nicht.');
        }
    }

    /** Jede Bildadresse fragt nach der Person; ein Abruf je Foto waere zu viel. */
    public function testListsLoadTheOwnersTogetherWithTheirPhotos(): void
    {
        $this->client(DesignChoice::V1);
        $manager = static::getContainer()->get('doctrine')->getManager();
        $rideId = $this->photo()->getRide()->getId();

        foreach (['findSomePhotos', 'findPhotosByRide'] as $method) {
            $manager->clear();
            $repository = $manager->getRepository(Photo::class);
            $photos = 'findSomePhotos' === $method ? $repository->findSomePhotos() : $repository->findPhotosByRide($manager->find(\App\Entity\Ride::class, $rideId));
            self::assertNotSame([], $photos);

            foreach ($photos as $photo) {
                self::assertFalse($manager->isUninitializedObject($photo->getUser()), $method);
            }
        }
    }

    /** Das fertige HTML der Timeline sehen alle, deshalb haengt es nicht an der angemeldeten Person. */
    public function testTheTimelineShowsTheGuestVersionToEveryone(): void
    {
        $client = $this->client(DesignChoice::V1);
        $this->loginAs($client, self::OTHER);
        $photo = $this->photo();

        $ridePhoto = (new RidePhotoItem())->setRide($photo->getRide())->setCounter(1)->addPreviewPhoto($photo)->setRideEnabled(true);
        $ridePhoto->setUser($photo->getUser())->setDateTime($photo->getRide()->getDateTime());

        $post = (new Post())->setPhoto($photo)->setUser($photo->getUser())->setText('Kommentar')->setDateTime(new \DateTime());
        $comment = new PhotoCommentItem();
        $comment->addPost($post)->setRide($photo->getRide())->setUser($photo->getUser())->setDateTime(new \DateTime());

        foreach (['', 'v2/'] as $prefix) {
            foreach (['ridePhoto' => $ridePhoto, 'photoComment' => $comment] as $template => $item) {
                $html = static::getContainer()->get('twig')->render(sprintf('%sTimeline/Items/%s.html.twig', $prefix, $template), ['item' => $item]);

                self::assertStringContainsString('gallery_photo_blurred/' . self::PHOTO, $html, $prefix . $template);
                self::assertDoesNotMatchRegularExpression('#gallery_photo_(thumb|standard|large)|/image/#', $html, $prefix . $template);
            }
        }
    }

    public function testThePrivateRouteShowsTheClearRenditionToMembersOnly(): void
    {
        $client = $this->client(DesignChoice::V1);
        $id = $this->photo()->getId();
        $hidden = $this->file(static::getContainer()->getParameter('photo.hidden_directory') . '/media/cache/gallery_photo_standard/' . self::PHOTO, 'clear');

        $client->request('GET', sprintf('/photo/%d/image/gallery_photo_standard', $id));
        self::assertResponseRedirects();
        self::assertStringContainsString('gallery_photo_blurred/' . self::PHOTO, (string) $client->getResponse()->headers->get('Location'));

        $this->loginAs($client, self::OTHER);
        $client->request('GET', sprintf('/photo/%d/image/gallery_photo_standard', $id));
        self::assertResponseIsSuccessful();
        self::assertStringEqualsFile($hidden, 'clear');
        self::assertStringContainsString('private', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testTheResolveRouteDoesNotRenderTheClearRendition(): void
    {
        $client = $this->client(DesignChoice::V1);
        $this->original();

        foreach (['gallery_photo_thumb', 'gallery_photo_standard'] as $filter) {
            $client->request('GET', sprintf('/media/cache/resolve/%s/%s', $filter, self::PHOTO));
            self::assertResponseStatusCodeSame(404);
            self::assertFileDoesNotExist($this->publicPath($filter));
        }
    }

    /** Wege ohne Besucher (Konsole, Vorschaubilder nach dem Upload) legen die Fassung privat ab. */
    public function testAClearRenditionRenderedInTheBackgroundEndsUpPrivate(): void
    {
        $this->client(DesignChoice::V1);
        $this->original();
        $this->files[] = $hidden = static::getContainer()->getParameter('photo.hidden_directory') . '/media/cache/gallery_photo_thumb/' . self::PHOTO;
        $this->files[] = $this->publicPath('gallery_photo_thumb');

        static::getContainer()->get('liip_imagine.service.filter')->warmUpCache(self::PHOTO, 'gallery_photo_thumb');

        self::assertFileDoesNotExist($this->publicPath('gallery_photo_thumb'));
        self::assertFileExists($hidden);
    }

    /** Fuer rund 1.000 Fotos gibt es kein Original mehr. */
    public function testTheBlurredRenditionIsRenderedFromAStoredOneWithoutAnOriginal(): void
    {
        $client = $this->client(DesignChoice::V1);
        $this->file(static::getContainer()->getParameter('photo.hidden_directory') . '/media/cache/gallery_photo_standard/' . self::PHOTO, $this->image());
        $this->files[] = $blurred = $this->publicPath(Photo::BLURRED_FILTER);

        $client->request('GET', sprintf('/media/cache/resolve/%s/%s', Photo::BLURRED_FILTER, self::PHOTO));

        self::assertResponseRedirects();
        self::assertFileExists($blurred);
    }

    public function testTheCommandMovesClearRenditionsAndKeepsTheBlurredOne(): void
    {
        $this->client(DesignChoice::V1);
        $clear = $this->file($this->publicPath('gallery_photo_standard'), 'clear');
        $blurred = $this->file($this->publicPath(Photo::BLURRED_FILTER), 'blurred');
        $this->files[] = $hidden = static::getContainer()->getParameter('photo.hidden_directory') . '/media/cache/gallery_photo_standard/' . self::PHOTO;

        $tester = new CommandTester((new Application(self::$kernel))->find('criticalmass:photos:conceal-renditions'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        self::assertFileDoesNotExist($clear);
        self::assertStringEqualsFile($hidden, 'clear');
        self::assertFileExists($blurred);

        $this->connection()->executeStatement('UPDATE app_user SET blurgalleries = false');
        $tester->execute([]);
        self::assertStringEqualsFile($clear, 'clear');
        self::assertFileDoesNotExist($hidden);
    }

    /** Wird ein Foto waehrend des Laufs ausgeblendet, gilt die Datenbank, nicht die Liste vom Anfang. */
    #[DataProvider('hiddenDuringTheRun')]
    public function testTheCommandDoesNotRevealAPhotoHiddenDuringTheRun(int $answersBeforeHiding): void
    {
        $this->client(DesignChoice::V1);
        $container = static::getContainer();
        $hidden = $this->file($container->getParameter('photo.hidden_directory') . '/media/cache/gallery_photo_thumb/' . self::PHOTO, 'thumb');
        $this->files[] = $public = $this->publicPath('gallery_photo_thumb');
        $asked = 0;

        $images = $this->createStub(PublicPhotoImages::class);
        $images->method('names')->willReturn([self::PHOTO => true]);
        $images->method('contains')->willReturnCallback(static function () use (&$asked, $answersBeforeHiding): bool {
            return ++$asked <= $answersBeforeHiding;
        });

        (new CommandTester(new ConcealPhotoRenditionsCommand($container->get(HiddenPhotoCache::class), $images, $this->createStub(ClosedPlaceImages::class))))->execute([]);

        self::assertGreaterThan($answersBeforeHiding, $asked);
        self::assertFileDoesNotExist($public);
        self::assertStringEqualsFile($hidden, 'thumb');
    }

    /** @return iterable<string, array{int}> */
    public static function hiddenDuringTheRun(): iterable
    {
        yield 'before the move' => [0];
        yield 'during the move' => [1];
    }

    private function client(string $design): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, $design));
        $this->connection()->executeStatement('UPDATE app_user SET blurgalleries = true WHERE email = ?', [self::OWNER]);

        if (!\extension_loaded('imagick')) {
            static::getContainer()->set('liip_imagine.imagick', new GdImagine());
        }

        return $client;
    }

    private function url(string $page): string
    {
        $router = static::getContainer()->get(ObjectRouterInterface::class);
        $photo = $this->photo();

        return match ($page) {
            'photo' => $router->generate($photo),
            'gallery' => $router->generate($photo->getRide(), 'caldera_criticalmass_photo_ride_list'),
            'ride' => $router->generate($photo->getRide()),
            'city' => $router->generate($photo->getRide()->getCity()),
            default => static::getContainer()->get('router')->generate('caldera_criticalmass_photo_examplegallery'),
        };
    }

    private function photo(): Photo
    {
        $photo = static::getContainer()->get('doctrine')->getRepository(Photo::class)->findOneBy(['imageName' => self::PHOTO]);
        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function publicPath(string $filter): string
    {
        return sprintf('%s/public/media/cache/%s/%s', static::getContainer()->getParameter('kernel.project_dir'), $filter, self::PHOTO);
    }

    private function file(string $path, string $content): string
    {
        self::assertFileDoesNotExist($path, 'Rest aus einem frueheren Lauf');
        (new Filesystem())->dumpFile($path, $content);

        return $this->files[] = $path;
    }

    private function original(): void
    {
        $this->file(static::getContainer()->getParameter('upload_destination.photo') . '/' . self::PHOTO, $this->image());
    }

    private function image(): string
    {
        $image = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}
