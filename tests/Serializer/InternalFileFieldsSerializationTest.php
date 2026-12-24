<?php declare(strict_types=1);

namespace Tests\Serializer;

use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\FrontpageTeaser;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use App\Serializer\CriticalSerializer;
use App\Serializer\CriticalSerializerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Interne Dateifelder gehen nie hinaus, gleich mit welchen Gruppen serialisiert
 * wird (F2 der Sicherheitspruefung vom 21.12.2026): Vor allem der backupName
 * eines Fotos fuehrte ueber /media/cache/resolve/... zum unzensierten Original.
 */
class InternalFileFieldsSerializationTest extends TestCase
{
    private const PHOTO_INTERNAL_FIELDS = [
        'backup_name', 'backup_size', 'backup_mime_type', 'backup_file', 'image_file', 'updated_at',
    ];

    /**
     * Nur 'ohne Gruppen' war vor dem Fix rot: Die Sicherungsfelder trugen keine
     * Gruppe und fehlten in gruppierten Kontexten schon immer. Die uebrigen
     * Faelle sichern gegen eine kuenftige Gruppe an diesen Feldern ab.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function contextProvider(): array
    {
        return [
            // Ohne Gruppen verweigert der Serializer Entities seit F3; die
            // Entities selbst muessen trotzdem dicht sein.
            'ohne Gruppen' => [[CriticalSerializerInterface::ALLOW_UNGROUPED => true]],
            'photo-details' => [['groups' => ['photo-details']]],
            'ride-details' => [['groups' => ['ride-details']]],
            'ride-list' => [['groups' => ['ride-list']]],
            'extended-ride-list' => [['groups' => ['extended-ride-list']]],
        ];
    }

    /** @param array<string, mixed> $context */
    #[DataProvider('contextProvider')]
    #[TestDox('Photo serialisiert mit $_dataName weder Sicherung noch interne Dateifelder')]
    public function testPhotoNeverExposesBackupOrInternalFileFields(array $context): void
    {
        $json = (new CriticalSerializer())->serialize($this->createEditedPhoto(), 'json', $context);
        $data = json_decode($json, true);

        foreach (self::PHOTO_INTERNAL_FIELDS as $field) {
            self::assertArrayNotHasKey($field, $data, $json);
        }

        self::assertStringNotContainsString('unzensiert-original', $json);
    }

    public function testPhotoDetailsKeepThePublicFields(): void
    {
        $data = json_decode((new CriticalSerializer())->serialize($this->createEditedPhoto(), 'json', ['groups' => ['photo-details']]), true);

        self::assertSame('zensiert.jpg', $data['image_name']);
        self::assertSame(53.55, $data['latitude']);
        self::assertSame(9.99, $data['longitude']);
        self::assertSame('Jungfernstieg', $data['location']);
    }

    /** @param array<string, mixed> $context */
    #[DataProvider('contextProvider')]
    #[TestDox('Eine Tour gibt mit $_dataName die Sicherung ihrer Fotos nicht aus')]
    public function testRideWithPhotosNeverExposesBackups(array $context): void
    {
        $ride = new Ride();
        $ride->setDateTime(new \DateTime('2026-09-25 17:00:00'));
        $ride->addPhoto($this->createEditedPhoto());

        $json = (new CriticalSerializer())->serialize($ride, 'json', $context);

        self::assertStringNotContainsString('backup', $json);
        self::assertStringNotContainsString('unzensiert-original', $json);
    }

    /**
     * Ein gesetztes Upload-Objekt (File) haette Pfad und echten Pfad auf dem
     * Server verraten.
     */
    public function testUploadedFileObjectsAreNeverSerialized(): void
    {
        $file = new File(__FILE__);
        $serializer = new CriticalSerializer();

        $user = (new User())->setUsername('tester');
        $user->setImageFile($file);
        $city = new City();
        $city->setMainSlug(new CitySlug('hamburg'));
        $city->setImageFile($file);
        $ride = new Ride();
        $ride->setImageFile($file);
        $teaser = new FrontpageTeaser();
        $teaser->setImageFile($file);
        $teaser->setImageName('teaser.jpg');
        $track = new Track();
        $track->setTrackFile($file);

        foreach ([$user, $city, $ride, $teaser, $track] as $entity) {
            $json = $serializer->serialize($entity, 'json', [CriticalSerializerInterface::ALLOW_UNGROUPED => true]);

            self::assertStringNotContainsString(basename(__FILE__), $json, $entity::class);
            self::assertStringNotContainsString('pathname', $json, $entity::class);
        }

        $teaserData = json_decode($serializer->serialize($teaser, 'json', [CriticalSerializerInterface::ALLOW_UNGROUPED => true]), true);
        self::assertArrayNotHasKey('image_size', $teaserData);
        self::assertArrayNotHasKey('image_mime_type', $teaserData);
        self::assertArrayNotHasKey('updated_at', $teaserData);
        self::assertArrayNotHasKey('user', $teaserData);
    }

    /**
     * Vich liest die Datei eines Feldes ueber dessen Getter. Gab
     * getBackupFile() die imageFile zurueck, legte jeder Upload das Foto ein
     * zweites Mal als "Sicherung" ab.
     */
    public function testBackupFileGetterDoesNotReturnTheImageFile(): void
    {
        $photo = new Photo();
        $photo->setImageFile(new File(__FILE__));

        self::assertNull($photo->getBackupFile());

        $backup = new File(__FILE__);
        $photo->setBackupFile($backup);

        self::assertSame($backup, $photo->getBackupFile());
    }

    private function createEditedPhoto(): Photo
    {
        $photo = new Photo();
        $photo
            ->setImageName('zensiert.jpg')
            ->setImageSize(1234)
            ->setImageMimeType('image/jpeg');
        $photo->setBackupName('unzensiert-original.jpg');
        $photo->setBackupSize(98765);
        $photo->setBackupMimeType('image/jpeg');
        $photo->setLatitude(53.55);
        $photo->setLongitude(9.99);
        $photo->setLocation('Jungfernstieg');
        $photo->setImageFile(new File(__FILE__));

        return $photo;
    }
}
