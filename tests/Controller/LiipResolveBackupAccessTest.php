<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Photo;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * F2 der Sicherheitspruefung vom 21.12.2026: Ueber die oeffentliche und
 * unsignierte Route /media/cache/resolve/{filter}/{path} rendert Liip jede
 * Datei aus dem Speicher des Filters. Fuer die Galerie-Filter war das auch die
 * Sicherung des unbearbeiteten Originals (backupName) — ein zensiertes Foto
 * liess sich so unzensiert abrufen.
 *
 * Die Tests laufen ueber den DataManager, also ueber genau den Loader, den
 * jeder Filter nutzt; ein Rendern braucht dafuer kein Imagick.
 */
class LiipResolveBackupAccessTest extends WebTestCase
{
    /** 1x1 PNG, genug fuer Liips MIME-Pruefung. */
    private const IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private const GALLERY_FILTERS = ['gallery_photo_thumb', 'gallery_photo_standard', 'gallery_photo_large', 'gallery_photo_blurred'];

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private FilesystemOperator $photoFilesystem;
    private Photo $editedPhoto;
    private string $backupName;
    private ?string $previousBackupName;

    /** @var list<string> */
    private array $writtenFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
        $this->photoFilesystem = static::getContainer()->get('oneup_flysystem.flysystem_photo_photo_filesystem');

        $this->editedPhoto = $this->photoByImageName('hamburg_ride_001.jpg');
        $this->previousBackupName = $this->editedPhoto->getBackupName();
        $this->backupName = sprintf('f2-backup-%s.jpg', bin2hex(random_bytes(6)));
        $this->editedPhoto->setBackupName($this->backupName);
        $this->entityManager->flush();

        foreach (['hamburg_ride_001.jpg', 'berlin_ride_disabled.jpg', 'hamburg_ride_deleted.jpg', $this->backupName, 'f2-orphan.jpg'] as $name) {
            $this->writeImage($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->writtenFiles as $name) {
            $this->photoFilesystem->delete($name);
        }

        $photo = $this->entityManager->find(Photo::class, $this->editedPhoto->getId());
        $photo?->setBackupName($this->previousBackupName);
        $this->entityManager->flush();

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function galleryFilterProvider(): array
    {
        return array_combine(self::GALLERY_FILTERS, array_map(static fn (string $filter): array => [$filter], self::GALLERY_FILTERS));
    }

    #[DataProvider('galleryFilterProvider')]
    public function testCurrentImageOfAnActivePhotoIsLoadable(string $filter): void
    {
        self::assertInstanceOf(BinaryInterface::class, $this->dataManager()->find($filter, 'hamburg_ride_001.jpg'));
        // So reichen PhotoCache und der Twig-Filter den Pfad weiter.
        self::assertInstanceOf(BinaryInterface::class, $this->dataManager()->find($filter, '/hamburg_ride_001.jpg'));
    }

    #[DataProvider('galleryFilterProvider')]
    public function testBackupOfTheUneditedOriginalIsNotLoadable(string $filter): void
    {
        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find($filter, $this->backupName);
    }

    public function testOrphanedFileInThePhotoStorageIsNotLoadable(): void
    {
        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find('gallery_photo_large', 'f2-orphan.jpg');
    }

    public function testDeletedPhotoIsNotLoadableEvenForAnAdmin(): void
    {
        $this->actAs('admin@criticalmass.in');

        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find('gallery_photo_thumb', 'hamburg_ride_deleted.jpg');
    }

    public function testDisabledPhotoIsNotLoadableForAnonymousVisitors(): void
    {
        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find('gallery_photo_thumb', 'berlin_ride_disabled.jpg');
    }

    public function testDisabledPhotoIsNotLoadableForOtherUsers(): void
    {
        $this->actAs('testuser@criticalmass.in');

        $this->expectException(NotLoadableException::class);
        $this->dataManager()->find('gallery_photo_thumb', 'berlin_ride_disabled.jpg');
    }

    /**
     * Die Fotoverwaltung zeigt deaktivierte Fotos ihres Eigentuemers als
     * Vorschaubild, die Moderation zeigt sie Administratoren.
     */
    public function testDisabledPhotoStaysLoadableForOwnerAndAdmin(): void
    {
        foreach (['cyclist@criticalmass.in', 'admin@criticalmass.in'] as $email) {
            $this->actAs($email);

            self::assertInstanceOf(BinaryInterface::class, $this->dataManager()->find('gallery_photo_thumb', 'berlin_ride_disabled.jpg'), $email);
        }
    }

    #[DataProvider('galleryFilterProvider')]
    public function testResolveRouteAnswersBackupWith404(string $filter): void
    {
        $this->skipWithoutImagick();
        $this->client->request('GET', sprintf('/media/cache/resolve/%s/%s', $filter, $this->backupName));

        self::assertResponseStatusCodeSame(404);
    }

    public function testResolveRouteAnswersOrphanWith404(): void
    {
        $this->skipWithoutImagick();
        $this->client->request('GET', '/media/cache/resolve/gallery_photo_large/f2-orphan.jpg');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Jeder Filter muss ueber einen pruefenden Loader laden. Ein neuer Filter
     * mit dem rohen *_flysystem_loader oeffnete die Luecke wieder.
     */
    public function testEveryFilterSetUsesAGuardedLoader(): void
    {
        /** @var array<string, array{data_loader?: string|null}> $filterSets */
        $filterSets = static::getContainer()->getParameter('liip_imagine.filter_sets');

        self::assertNotEmpty($filterSets);

        foreach ($filterSets as $name => $filterSet) {
            self::assertMatchesRegularExpression('/_guarded_loader$/', (string) ($filterSet['data_loader'] ?? ''), sprintf('Filter "%s"', $name));
        }
    }

    public function testOtherStoragesOnlyServeRegisteredImages(): void
    {
        $cases = [
            'user_profile_photo_small' => 'oneup_flysystem.flysystem_user_photo_filesystem',
            'city_image_wide' => 'oneup_flysystem.flysystem_city_image_filesystem',
            'ride_image_wide' => 'oneup_flysystem.flysystem_ride_image_filesystem',
            'frontpage_teaser_large' => 'oneup_flysystem.flysystem_frontpage_teaser_filesystem',
        ];

        foreach ($cases as $filter => $filesystemId) {
            /** @var FilesystemOperator $filesystem */
            $filesystem = static::getContainer()->get($filesystemId);
            $name = sprintf('f2-unregistered-%s.jpg', bin2hex(random_bytes(6)));
            $filesystem->write($name, (string) base64_decode(self::IMAGE));

            try {
                $this->dataManager()->find($filter, $name);
                self::fail(sprintf('Filter "%s" rendered an unregistered file', $filter));
            } catch (NotLoadableException) {
                $this->addToAssertionCount(1);
            } finally {
                $filesystem->delete($name);
            }
        }
    }

    public function testRegisteredProfilePhotoIsLoadable(): void
    {
        /** @var FilesystemOperator $filesystem */
        $filesystem = static::getContainer()->get('oneup_flysystem.flysystem_user_photo_filesystem');
        $user = $this->user('cyclist@criticalmass.in');
        $previous = $user->getImageName();
        $name = sprintf('f2-profile-%s.jpg', bin2hex(random_bytes(6)));

        $filesystem->write($name, (string) base64_decode(self::IMAGE));
        $user->setImageName($name);
        $this->entityManager->flush();

        try {
            self::assertInstanceOf(BinaryInterface::class, $this->dataManager()->find('user_profile_photo_small', $name));
        } finally {
            $user->setImageName($previous);
            $this->entityManager->flush();
            $filesystem->delete($name);
        }
    }

    /**
     * Der Loader, den Liip fuer diesen Filter nimmt — direkt aus dem Container,
     * denn Liips DataManager baut beim Start alle Loader und braucht dafuer
     * Imagick (lokal oft nicht installiert).
     */
    private function dataManager(): object
    {
        return new class(static::getContainer()) {
            public function __construct(private readonly ContainerInterface $container)
            {
            }

            public function find(string $filter, string $path): BinaryInterface
            {
                /** @var array<string, array{data_loader: string}> $filterSets */
                $filterSets = $this->container->getParameter('liip_imagine.filter_sets');
                $loaderName = $filterSets[$filter]['data_loader'];
                $serviceId = 'app.imagine.loader.' . preg_replace('/_guarded_loader$/', '', $loaderName);

                /** @var LoaderInterface $loader */
                $loader = $this->container->get($serviceId);
                $binary = $loader->find($path);

                if (!$binary instanceof BinaryInterface) {
                    throw new \UnexpectedValueException('Kein Binary');
                }

                return $binary;
            }
        };
    }

    private function skipWithoutImagick(): void
    {
        if (!extension_loaded('imagick')) {
            self::markTestSkipped('Die Liip-Route braucht Imagick, das hier fehlt.');
        }
    }

    private function actAs(string $email): void
    {
        $user = $this->user($email);

        static::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function user(string $email): User
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, sprintf('Fixture-Nutzer %s fehlt', $email));

        return $user;
    }

    private function photoByImageName(string $imageName): Photo
    {
        $photo = $this->entityManager->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);
        self::assertInstanceOf(Photo::class, $photo, sprintf('Fixture-Foto %s fehlt', $imageName));

        return $photo;
    }

    private function writeImage(string $name): void
    {
        if ($this->photoFilesystem->fileExists($name)) {
            return;
        }

        $this->photoFilesystem->write($name, (string) base64_decode(self::IMAGE));
        $this->writtenFiles[] = $name;
    }
}
