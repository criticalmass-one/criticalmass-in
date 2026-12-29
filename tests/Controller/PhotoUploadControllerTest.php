<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Photo;
use App\Entity\Ride;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class PhotoUploadControllerTest extends AbstractControllerTestCase
{
    private int $lastPhotoId = 0;

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->lastPhotoId = (int) static::getContainer()->get('doctrine')->getManager()
            ->createQuery('SELECT MAX(p.id) FROM App\\Entity\\Photo p')
            ->getSingleScalarResult();

        static::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        // Die Suite teilt sich eine Datenbank. remove() nimmt ueber Vich auch die Datei
        // aus public/photos mit; angefasst wird nur, was dieser Test hochgeladen hat.
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        foreach ($em->createQuery('SELECT p FROM App\\Entity\\Photo p WHERE p.id > :id')->setParameter('id', $this->lastPhotoId)->getResult() as $photo) {
            $em->remove($photo);
        }

        $em->flush();

        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function getPastRideForCity(string $citySlug): ?Ride
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em->getRepository(Ride::class)
            ->createQueryBuilder('r')
            ->join('r.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :citySlug')
            ->andWhere('r.dateTime < :now')
            ->setParameter('citySlug', $citySlug)
            ->setParameter('now', new \DateTime())
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function buildRideUrl(Ride $ride): string
    {
        return sprintf('/%s/%s', $ride->getCity()->getMainSlugString(), $ride->getDateTime()->format('Y-m-d'));
    }

    private function generateTestImage(): string
    {
        $image = imagecreatetruecolor(200, 150);
        $bgColor = imagecolorallocate($image, 100, 150, 200);
        imagefill($image, 0, 0, $bgColor);

        $tmpFile = tempnam(sys_get_temp_dir(), 'photo_test_');
        imagejpeg($image, $tmpFile, 90);
        $this->temporaryFiles[] = $tmpFile;

        return $tmpFile;
    }

    private function countPhotosForRide(int $rideId): int
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        return (int) $em->getRepository(Photo::class)->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.ride = :rideId')
            ->andWhere('p.deleted = :deleted')
            ->setParameter('rideId', $rideId)
            ->setParameter('deleted', false)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function getNewestPhotoForRide(int $rideId): ?Photo
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em->getRepository(Photo::class)->createQueryBuilder('p')
            ->where('p.ride = :rideId')
            ->setParameter('rideId', $rideId)
            ->orderBy('p.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function uploadPhoto(KernelBrowser $client, Ride $ride): void
    {
        $tmpFile = $this->generateTestImage();
        $uploadedFile = new UploadedFile($tmpFile, 'test_photo.jpg', 'image/jpeg', null, true);

        // Set CSRF token in session
        $client->request('GET', $this->buildRideUrl($ride) . '/addphoto');
        $session = $client->getRequest()->getSession();
        $session->set('_csrf/photo_upload', 'test_token');
        $session->save();

        $client->request('POST', $this->buildRideUrl($ride) . '/addphoto', ['_token' => 'test_token'], ['file' => $uploadedFile]);
    }

    public function testPhotoUploadPageAccessibleWhenLoggedIn(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $client->request('GET', $this->buildRideUrl($ride) . '/addphoto');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testPhotoUploadRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $client->request('GET', $this->buildRideUrl($ride) . '/addphoto');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testPhotoUploadReturnsSuccessResponse(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $tmpFile = $this->generateTestImage();

        try {
            $uploadedFile = new UploadedFile($tmpFile, 'test_photo.jpg', 'image/jpeg', null, true);

            // Set CSRF token in session
            $client->request('GET', $this->buildRideUrl($ride) . '/addphoto');
            $session = $client->getRequest()->getSession();
            $session->set('_csrf/photo_upload', 'test_token');
            $session->save();

            $client->request('POST', $this->buildRideUrl($ride) . '/addphoto', ['_token' => 'test_token'], ['file' => $uploadedFile]);

            $this->assertEquals(200, $client->getResponse()->getStatusCode());
            $this->assertEquals('Success', $client->getResponse()->getContent());
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testPhotoUploadWithoutLoginRedirects(): void
    {
        $client = static::createClient();

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $tmpFile = $this->generateTestImage();

        try {
            $uploadedFile = new UploadedFile($tmpFile, 'test_photo.jpg', 'image/jpeg', null, true);
            $client->request('POST', $this->buildRideUrl($ride) . '/addphoto', [], ['file' => $uploadedFile]);

            $this->assertEquals(302, $client->getResponse()->getStatusCode());
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testPhotoExistsInDatabaseAfterUpload(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('berlin');
        $this->assertNotNull($ride, 'Past Berlin ride fixture should exist');

        $photoCountBefore = $this->countPhotosForRide($ride->getId());

        $this->uploadPhoto($client, $ride);

        $this->assertEquals(200, $client->getResponse()->getStatusCode());

        $photoCountAfter = $this->countPhotosForRide($ride->getId());
        $this->assertEquals($photoCountBefore + 1, $photoCountAfter, 'One new photo should exist after upload');
    }

    public function testPhotoAssociatedWithCorrectRideAndUser(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');
        $rideId = $ride->getId();

        $this->uploadPhoto($client, $ride);

        $this->assertEquals(200, $client->getResponse()->getStatusCode());

        $photo = $this->getNewestPhotoForRide($rideId);

        $this->assertNotNull($photo, 'Photo should exist in database');
        $this->assertNotNull($photo->getUser(), 'Photo should be associated with a user');
        $this->assertEquals('testuser@criticalmass.in', $photo->getUser()->getEmail());
        $this->assertNotNull($photo->getCity(), 'Photo should be associated with a city');
        $this->assertNotNull($photo->getImageName(), 'Photo should have an image name');
    }

    public function testMultiplePhotosUpload(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('berlin');
        $this->assertNotNull($ride, 'Past Berlin ride fixture should exist');

        $photoCountBefore = $this->countPhotosForRide($ride->getId());

        $this->uploadPhoto($client, $ride);
        $this->assertEquals(200, $client->getResponse()->getStatusCode());

        $this->uploadPhoto($client, $ride);
        $this->assertEquals(200, $client->getResponse()->getStatusCode());

        $photoCountAfter = $this->countPhotosForRide($ride->getId());
        $this->assertEquals($photoCountBefore + 2, $photoCountAfter, 'Two new photos should exist after uploads');
    }

    public function testGalleryListPageAccessible(): void
    {
        $client = static::createClient();

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $client->request('GET', $this->buildRideUrl($ride) . '/listphotos');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testPhotoCountIncreasesOnRidePage(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('berlin');
        $this->assertNotNull($ride, 'Past Berlin ride fixture should exist');

        $photoCountBefore = $this->countPhotosForRide($ride->getId());

        $this->uploadPhoto($client, $ride);
        $this->assertEquals(200, $client->getResponse()->getStatusCode());

        $photoCountAfter = $this->countPhotosForRide($ride->getId());
        $this->assertEquals($photoCountBefore + 1, $photoCountAfter, 'Photo count should increase by 1 after upload');

        // Verify ride page still loads correctly after photo upload
        $client->request('GET', $this->buildRideUrl($ride));
        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testUploadPageReferencesSingleUploader(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addphoto');

        $this->assertResponseIsSuccessful();
        // Seit dem Wegfall von PhotoUpload.js laedt nichts mehr die Dropzone.
        $this->assertCount(0, $crawler->filter('#photo-dropzone'));
        $this->assertGreaterThan(0, $crawler->filter(sprintf('a[href="%s/addphoto-legacy"]', $this->buildRideUrl($ride)))->count());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function uploadLinkPageProvider(): iterable
    {
        yield 'Galerie' => ['/listphotos'];
        yield 'Fotos verwalten' => ['/managephotos'];
        yield 'Einzel-Uploader' => ['/addphoto-legacy'];
    }

    #[DataProvider('uploadLinkPageProvider')]
    public function testUploadLinksPointToSingleUploader(string $suffix): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $crawler = $client->request('GET', $this->buildRideUrl($ride) . $suffix);

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('a[href$="/addphoto"]'), 'Kein Link darf auf den toten Mehrfach-Uploader zeigen.');

        if ('/addphoto-legacy' !== $suffix) {
            $this->assertGreaterThan(0, $crawler->filter('a[href$="/addphoto-legacy"]')->count());
        }
    }

    /**
     * Fund F35: /addphoto lief am Upload-Begrenzer vorbei, den /upload/file und
     * /addtrack nutzen. Ist das Kontingent des Nutzers leer, nimmt auch die
     * Tourseite kein Foto mehr an.
     */
    public function testTheUploadLimiterAppliesToTheRidePage(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $user = $this->getUser('testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride);
        $before = $this->countPhotosForRide($ride->getId());

        $limiter = static::getContainer()->get('limiter.upload')->create('user-' . $user->getId());
        $limiter->reset();

        try {
            while ($limiter->consume()->isAccepted()) {
            }

            $this->uploadPhoto($client, $ride);

            self::assertSame(429, $client->getResponse()->getStatusCode());
            self::assertSame($before, $this->countPhotosForRide($ride->getId()));
        } finally {
            $limiter->reset();
        }
    }

    /**
     * Fund G2: Ein Bild mit 100.000 × 100.000 Pixeln im Kopf wurde gespeichert
     * und spaeter von Liip bei jeder Seitenansicht neu verarbeitet.
     */
    public function testAPixelFloodIsRefusedOnTheRidePage(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride);
        $before = $this->countPhotosForRide($ride->getId());

        $tmpFile = (string) tempnam(sys_get_temp_dir(), 'bomb_');
        file_put_contents($tmpFile, \Tests\Criticalmass\Image\Guard\ImageBombGuardTest::png(100_000, 100_000));

        try {
            $client->request('GET', $this->buildRideUrl($ride) . '/addphoto');
            $session = $client->getRequest()->getSession();
            $session->set('_csrf/photo_upload', 'test_token');
            $session->save();

            $client->request('POST', $this->buildRideUrl($ride) . '/addphoto', ['_token' => 'test_token'], ['file' => new UploadedFile($tmpFile, 'bomb.png', 'image/png', null, true)]);

            self::assertSame(422, $client->getResponse()->getStatusCode());
            self::assertSame($before, $this->countPhotosForRide($ride->getId()));
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * @return array{0: \Symfony\Component\DomCrawler\Form, 1: string}
     */
    private function legacyForm(KernelBrowser $client, Ride $ride, string $contents, string $name): array
    {
        $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addphoto-legacy');
        self::assertResponseIsSuccessful();

        $tmpFile = (string) tempnam(sys_get_temp_dir(), 'legacy_');
        file_put_contents($tmpFile, $contents);

        $form = $crawler->filter('input[type=submit][value="Datei hochladen"]')->form();
        $fileField = $crawler->filter('input[type=file]')->attr('name');
        $field = $form[$fileField];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($tmpFile);

        return [$form, $tmpFile];
    }

    /**
     * Einwand zu #1674 (Fund F35): Auch /addphoto-legacy — die Seite, auf die
     * /addphoto verlinkt — haengt am Upload-Begrenzer.
     */
    public function testTheUploadLimiterAppliesToTheLegacyUploader(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $user = $this->getUser('testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride);
        $before = $this->countPhotosForRide($ride->getId());

        $jpeg = (string) file_get_contents($image = $this->generateTestImage());
        @unlink($image);
        [$form, $tmpFile] = $this->legacyForm($client, $ride, $jpeg, 'foto.jpg');

        $limiter = static::getContainer()->get('limiter.upload')->create('user-' . $user->getId());
        $limiter->reset();

        try {
            while ($limiter->consume()->isAccepted()) {
            }

            $client->submit($form);

            self::assertSame(429, $client->getResponse()->getStatusCode());
            self::assertSame($before, $this->countPhotosForRide($ride->getId()));
        } finally {
            $limiter->reset();
            @unlink($tmpFile);
        }
    }

    /**
     * Einwand zu #1674: Ein abgelehntes Foto verschwand im Legacy-Formular
     * ohne Meldung. Jetzt kommt 422 mit dem Fehler am Feld.
     */
    public function testTheLegacyUploaderShowsWhyAFileWasRefused(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride);
        $before = $this->countPhotosForRide($ride->getId());

        [$form, $tmpFile] = $this->legacyForm($client, $ride, \Tests\Criticalmass\Image\Guard\ImageBombGuardTest::png(100_000, 100_000), 'bomb.png');

        try {
            $client->submit($form);

            self::assertSame(422, $client->getResponse()->getStatusCode());
            self::assertStringContainsString('zu groß', (string) $client->getResponse()->getContent());
            self::assertSame($before, $this->countPhotosForRide($ride->getId()));
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * Einwand zu #1674 (Fund F35): Das Profilfoto haengt am selben Begrenzer.
     */
    public function testTheUploadLimiterAppliesToTheProfilePhoto(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $user = $this->getUser('testuser@criticalmass.in');
        $imageBefore = $user->getImageName();

        $crawler = $client->request('GET', '/profile/profilephoto');
        self::assertResponseIsSuccessful();

        $tmpFile = $this->generateTestImage();
        $form = $crawler->selectButton('Speichern')->form();
        $field = $form['user_profile_photo[imageFile][file]'];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($tmpFile);

        $limiter = static::getContainer()->get('limiter.upload')->create('user-' . $user->getId());
        $limiter->reset();

        try {
            while ($limiter->consume()->isAccepted()) {
            }

            $client->submit($form);

            self::assertSame(429, $client->getResponse()->getStatusCode());
            self::assertStringContainsString('Zu viele Uploads', (string) $client->getResponse()->getContent());

            $em = static::getContainer()->get('doctrine')->getManager();
            $em->clear();
            self::assertSame($imageBefore, $this->getUser('testuser@criticalmass.in')->getImageName());
        } finally {
            $limiter->reset();
            @unlink($tmpFile);
        }
    }
}
