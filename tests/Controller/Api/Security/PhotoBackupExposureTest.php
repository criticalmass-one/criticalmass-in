<?php declare(strict_types=1);

namespace Tests\Controller\Api\Security;

use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\User;
use App\Repository\RideRepository;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Controller\Api\AbstractApiControllerTestCase;

/**
 * F2 der Sicherheitspruefung vom 21.12.2026: Die Foto-API gab backup_name aus,
 * den Dateinamen des unbearbeiteten (unzensierten) Originals. Jeder Weg, auf dem
 * ein Foto die API verlaesst, wird hier mit einem Foto mit Sicherung abgefragt.
 */
class PhotoBackupExposureTest extends AbstractApiControllerTestCase
{
    private const INTERNAL_PHOTO_KEYS = ['backup_name', 'backup_size', 'backup_mime_type', 'backup_file', 'image_file', 'updated_at'];

    private Photo $pastPhoto;
    private ?Photo $currentPhoto = null;
    private ?Ride $createdRide = null;
    private string $backupName;
    private ?string $previousBackupName;

    protected function setUp(): void
    {
        parent::setUp();

        $this->backupName = sprintf('f2-original-%s.jpg', bin2hex(random_bytes(6)));

        $photo = $this->entityManager->getRepository(Photo::class)->findOneBy(['imageName' => 'hamburg_ride_001.jpg']);
        self::assertInstanceOf(Photo::class, $photo);

        $this->pastPhoto = $photo;
        $this->previousBackupName = $photo->getBackupName();
        $photo->setBackupName($this->backupName);
        $photo->setBackupSize(4711);
        $photo->setBackupMimeType('image/jpeg');

        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        $photo = $this->entityManager->find(Photo::class, $this->pastPhoto->getId());
        $photo?->setBackupName($this->previousBackupName);

        if ($this->currentPhoto) {
            $current = $this->entityManager->find(Photo::class, $this->currentPhoto->getId());

            if ($current) {
                $this->entityManager->remove($current);
            }
        }

        $this->entityManager->flush();

        if ($this->createdRide) {
            $ride = $this->entityManager->find(Ride::class, $this->createdRide->getId());

            if ($ride) {
                $this->entityManager->remove($ride);
                $this->entityManager->flush();
            }
        }

        parent::tearDown();
    }

    #[TestDox('GET /api/{city}/{ride}/listPhotos gibt die Sicherung nicht aus')]
    public function testRidePhotoList(): void
    {
        $this->request(sprintf('/api/hamburg/%s/listPhotos', $this->pastRideDate()));

        $this->assertPhotoItemsArePublicOnly($this->json(), expectedId: $this->pastPhoto->getId());
    }

    #[TestDox('GET /api/photo gibt die Sicherung nicht aus')]
    public function testPhotoList(): void
    {
        $this->request('/api/photo?citySlug=hamburg&size=100');

        $this->assertPhotoItemsArePublicOnly($this->json(), expectedId: $this->pastPhoto->getId());
    }

    #[TestDox('GET /api/photo/{id} gibt die Sicherung nicht aus')]
    public function testPhotoShow(): void
    {
        $this->request(sprintf('/api/photo/%d', $this->pastPhoto->getId()));

        $this->assertPhotoItemsArePublicOnly([$this->json()], expectedId: $this->pastPhoto->getId());
    }

    #[TestDox('GET /api/{city}/{ride} gibt die Sicherung der Tourfotos nicht aus')]
    public function testRideShow(): void
    {
        $this->request(sprintf('/api/hamburg/%s', $this->pastRideDate()));

        $this->assertPhotoItemsArePublicOnly($this->json()['photos'] ?? [], expectedId: $this->pastPhoto->getId());
    }

    #[TestDox('GET /api/ride?extended=true gibt die Sicherung der Tourfotos nicht aus')]
    public function testExtendedRideList(): void
    {
        $ride = $this->pastPhoto->getRide();
        self::assertInstanceOf(Ride::class, $ride);
        $date = $ride->getDateTime();

        $this->request(sprintf(
            '/api/ride?citySlug=hamburg&extended=true&size=100&year=%s&month=%s&day=%s',
            $date->format('Y'),
            $date->format('n'),
            $date->format('j'),
        ));

        $rides = array_values(array_filter($this->json(), static fn (mixed $item): bool => is_array($item) && ($item['id'] ?? null) === $ride->getId()));
        self::assertCount(1, $rides, 'Die Tour des Fotos muss in der Liste stehen');

        // Die Gruppe extended-ride-list gibt je Foto nur den Ort aus, keine
        // ID. Geprueft wird deshalb, dass die Fotos der Tour (darunter das mit
        // Sicherung) ausgegeben werden und keines interne Felder traegt.
        $photos = $rides[0]['photos'] ?? null;
        self::assertIsArray($photos);
        self::assertCount(count($ride->getVisiblePhotos()), $photos);
        self::assertContains($this->pastPhoto, $ride->getVisiblePhotos());

        foreach ($photos as $item) {
            self::assertIsArray($item);

            foreach (self::INTERNAL_PHOTO_KEYS as $key) {
                self::assertArrayNotHasKey($key, $item);
            }
        }
    }

    /**
     * /api/{city}/current serialisiert die Tour ohne Gruppen, also mit jedem
     * Getter der Fotos. Nur #[Ignore] am Foto haelt die Sicherung dort heraus.
     */
    #[TestDox('GET /api/{city}/current gibt die Sicherung der Tourfotos nicht aus')]
    public function testCurrentRide(): void
    {
        $city = $this->pastPhoto->getCity();
        self::assertInstanceOf(City::class, $city);

        /** @var RideRepository $rideRepository */
        $rideRepository = $this->entityManager->getRepository(Ride::class);
        $ride = $rideRepository->findCurrentRideForCity($city);

        if (!$ride) {
            // Nicht ueberspringen: Ohne aktuelle Tour in den Fixtures fiele
            // der einzige Weg ohne Gruppen sonst still aus der Pruefung.
            $ride = new Ride();
            $ride->setCity($city);
            $ride->setTitle('F2 aktuelle Tour');
            $ride->setDateTime(new \DateTime('+1 day', new \DateTimeZone('UTC')));
            $this->entityManager->persist($ride);
            $this->entityManager->flush();
            $this->createdRide = $ride;

            self::assertSame($ride->getId(), $rideRepository->findCurrentRideForCity($city)?->getId());
        }

        $user = $this->entityManager->getRepository(User::class)->findOneBy([]);

        $photo = new Photo();
        $photo->setRide($ride);
        $photo->setCity($city);
        $photo->setUser($user);
        $photo->setImageName(sprintf('f2-current-%s.jpg', bin2hex(random_bytes(6))));
        $photo->setBackupName($this->backupName);
        $ride->addPhoto($photo);
        $this->entityManager->persist($photo);
        $this->entityManager->flush();
        $this->currentPhoto = $photo;

        $this->request('/api/hamburg/current');

        $ids = array_column($this->json()['photos'] ?? [], 'id');
        self::assertContains($photo->getId(), $ids, 'Die aktuelle Tour soll das Foto ausgeben');
    }

    private function request(string $uri): void
    {
        $this->client->request('GET', $uri);
        $this->assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();

        self::assertStringNotContainsString($this->backupName, $content, $uri);
        self::assertStringNotContainsString('backup_', $content, $uri);
        self::assertStringNotContainsString('backupName', $content, $uri);
    }

    /** @return array<mixed> */
    private function json(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }

    /** @param array<mixed> $items */
    private function assertPhotoItemsArePublicOnly(array $items, int $expectedId): void
    {
        self::assertContains($expectedId, array_column($items, 'id'), 'Das Foto mit Sicherung muss in der Antwort stehen');

        foreach ($items as $item) {
            foreach (self::INTERNAL_PHOTO_KEYS as $key) {
                self::assertArrayNotHasKey($key, $item);
            }
        }
    }

    private function pastRideDate(): string
    {
        $ride = $this->pastPhoto->getRide();
        self::assertInstanceOf(Ride::class, $ride);

        return $ride->getDateTime()->format('Y-m-d');
    }
}
