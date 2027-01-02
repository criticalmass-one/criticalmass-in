<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Imagine\CacheResolver\ReplacedImageCacheResolver;
use App\Criticalmass\Imagine\DataLoader\AccessPolicy\RegisteredImageAccessPolicy;
use App\Criticalmass\Imagine\Rendition\ClosedPlaceImages;
use App\Entity\City;
use App\Entity\Ride;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\Resolver\ResolverInterface;
use Liip\ImagineBundle\Model\Binary;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Titelbild einer Stadt und Bilder ihrer Touren, wenn die Stadt ab- und wieder
 * angeschaltet wird. Transaktions-isoliert.
 */
final class ClosedPlaceImagesTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private City $city;
    private Ride $ride;
    private string $cityImage;
    private string $rideImage;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        $city = $this->em->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);
        $ride = $this->em->getRepository(Ride::class)->findOneBy(['city' => $city]);
        self::assertInstanceOf(Ride::class, $ride);
        $this->city = $city;
        $this->ride = $ride;
        $suffix = bin2hex(random_bytes(6));
        $city->setEnabled(true)->setImageName($this->cityImage = 'stadt-' . $suffix . '.jpg');
        $ride->setImageName($this->rideImage = 'tour-' . $suffix . '.jpg');
        $this->em->flush();
        $this->terminate();

        foreach ([$this->path('city_image_wide', $this->cityImage), $this->path('facebook_preview_image', $this->rideImage)] as $file) {
            (new Filesystem())->dumpFile($file, basename($file));
        }
    }

    protected function tearDown(): void
    {
        foreach ([false, true] as $private) {
            (new Filesystem())->remove([
                $this->path('city_image_wide', $this->cityImage, $private),
                $this->path('facebook_preview_image', $this->rideImage, $private),
            ]);
        }

        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    private function path(string $filter, string $name, bool $private = false): string
    {
        $container = static::getContainer();
        $root = $private ? $container->getParameter('photo.hidden_directory') : $container->getParameter('kernel.project_dir') . '/public';

        return sprintf('%s/media/cache/%s/%s', $root, $filter, $name);
    }

    private function terminate(): void
    {
        self::assertNotNull(self::$kernel);
        static::getContainer()->get('event_dispatcher')->dispatch(new TerminateEvent(self::$kernel, new Request(), new Response()), KernelEvents::TERMINATE);
    }

    private function assertRenditions(bool $public): void
    {
        foreach (['city_image_wide' => $this->cityImage, 'facebook_preview_image' => $this->rideImage] as $filter => $name) {
            self::assertStringEqualsFile($this->path($filter, $name, !$public), $name);
            self::assertFileDoesNotExist($this->path($filter, $name, $public));
        }
    }

    private function isLoadable(): bool
    {
        $registry = static::getContainer()->get('doctrine');
        $city = (new RegisteredImageAccessPolicy($registry, City::class))->isLoadable($this->cityImage);
        self::assertSame($city, (new RegisteredImageAccessPolicy($registry, Ride::class))->isLoadable($this->rideImage));

        return $city;
    }

    public function testRenditionsFollowTheCity(): void
    {
        self::assertTrue($this->isLoadable());

        $this->city->setEnabled(false);
        $this->em->flush();
        $this->terminate();
        $this->assertRenditions(public: false);
        self::assertFalse($this->isLoadable());

        $this->city->setEnabled(true);
        $this->em->flush();
        $this->terminate();
        $this->assertRenditions(public: true);
        self::assertTrue($this->isLoadable());
    }

    public function testACancelledRideKeepsItsImage(): void
    {
        $this->ride->setEnabled(false);
        $this->em->flush();
        $this->terminate();

        $this->assertRenditions(public: true);
        self::assertTrue($this->isLoadable());
    }

    public function testARideMovedToAClosedCityTakesItsImageAlong(): void
    {
        $other = $this->em->getRepository(City::class)->findOneBy(['city' => 'Berlin']);
        self::assertInstanceOf(City::class, $other);
        $other->setEnabled(false);
        $this->em->flush();
        $this->ride->setCity($other);
        $this->em->flush();
        $this->terminate();

        self::assertFileDoesNotExist($this->path('facebook_preview_image', $this->rideImage));
        self::assertFileExists($this->path('facebook_preview_image', $this->rideImage, true));
        self::assertFileExists($this->path('city_image_wide', $this->cityImage));
    }

    /** Eine per SQL umgeschaltete Stadt raeumt der Befehl nach. */
    public function testTheCommandCatchesUp(): void
    {
        self::assertNotNull(self::$kernel);
        $this->em->getConnection()->executeStatement('UPDATE city SET enabled = false WHERE id = ?', [$this->city->getId()]);
        $tester = new CommandTester((new Application(self::$kernel))->find('criticalmass:photos:conceal-renditions'));

        $tester->execute(['--dry-run' => true]);
        self::assertStringContainsString('City and ride images to move: 2', $tester->getDisplay());
        $this->assertRenditions(public: true);

        $tester->execute([]);
        self::assertStringContainsString('City and ride images moved: 2', $tester->getDisplay());
        $this->assertRenditions(public: false);
    }

    /** Die Fassung war schon in Arbeit, als die Stadt abgeschaltet wurde. */
    public function testARenditionStoredAfterClosingIsMovedToo(): void
    {
        $this->em->getConnection()->executeStatement('UPDATE city SET enabled = false WHERE id = ?', [$this->city->getId()]);
        $container = static::getContainer();
        $resolver = new ReplacedImageCacheResolver(
            $this->createStub(ResolverInterface::class),
            $container->get(Connection::class),
            $container->get('liip_imagine.filter.configuration'),
            new NullLogger(),
            $container->get(ClosedPlaceImages::class),
        );

        $resolver->store(new Binary('', 'image/jpeg', 'jpeg'), $this->cityImage, 'city_image_wide');
        $resolver->store(new Binary('', 'image/jpeg', 'jpeg'), $this->rideImage, 'facebook_preview_image');

        $this->assertRenditions(public: false);
    }
}
