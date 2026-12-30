<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\MassTrackImport\Review\TrackCandidateRemover;
use App\Criticalmass\Upload\Quota\UploadQuota;
use App\Entity\City;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Repository\TrackImportCandidateRepository;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Tagesgrenzen, Drossel der Bildformulare und getrennte Ablage je Konto.
 */
class UploadQuotaControllerTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';
    private const string OTHER_USER = 'admin@criticalmass.in';

    private KernelBrowser $client;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetLimiters();
        $this->loginAs($this->client, self::USER);
    }

    protected function tearDown(): void
    {
        $this->resetLimiters();

        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testTheBulkUploadStopsAtTheDailyLimit(): void
    {
        $token = $this->bulkToken();
        $this->exhaust('upload_daily_files');

        $this->client->request('POST', '/upload/file', ['_token' => $token], ['file' => $this->jpeg()]);

        self::assertResponseStatusCodeSame(429);
        self::assertSame(UploadQuota::MESSAGE_EXHAUSTED, json_decode((string) $this->client->getResponse()->getContent(), true)['message']);
    }

    public function testOnlyStoredFilesCount(): void
    {
        $token = $this->bulkToken();
        $jpeg = $this->jpeg();
        $copy = $this->jpeg((string) file_get_contents($jpeg->getPathname()));

        $this->client->request('POST', '/upload/file', ['_token' => $token], ['file' => $jpeg]);
        self::assertSame('staged', json_decode((string) $this->client->getResponse()->getContent(), true)['status']);
        $remaining = $this->remaining('upload_daily_files');

        $this->client->request('POST', '/upload/file', ['_token' => $token], ['file' => $copy]);
        self::assertSame('duplicate', json_decode((string) $this->client->getResponse()->getContent(), true)['status']);

        self::assertSame(4999, $remaining);
        self::assertSame($remaining, $this->remaining('upload_daily_files'));
    }

    public function testALongFilenameIsShortenedAndCountsOnce(): void
    {
        $token = $this->bulkToken();
        $jpeg = $this->jpeg();
        $hash = (string) sha1_file($jpeg->getPathname());

        $this->client->request('POST', '/upload/file', ['_token' => $token], ['file' => new UploadedFile($jpeg->getPathname(), "Bild\x07" . str_repeat('ä', 300) . '.jpg', 'image/jpeg', null, true)]);

        self::assertResponseIsSuccessful();
        $candidate = $this->manager()->getRepository(PhotoImportCandidate::class)->findOneBy(['fileHash' => $hash]);
        self::assertSame('Bild' . str_repeat('ä', 247) . '.jpg', $candidate?->getOriginalName());
        self::assertSame(4999, $this->remaining('upload_daily_files'));
    }

    public function testTwoAccountsKeepTheirOwnCopyOfTheSameFile(): void
    {
        $content = (string) file_get_contents($this->jpeg()->getPathname());

        $first = $this->stage($content, self::USER);
        $this->loginAs($this->client, self::OTHER_USER);
        $second = $this->stage($content, self::OTHER_USER);

        self::assertSame($first->getFileHash(), $second->getFileHash());
        self::assertNotSame($first->getStagedFilename(), $second->getStagedFilename());

        $this->rejectUndatedPhotos();

        $filesystem = $this->filesystem();
        self::assertFalse($filesystem->fileExists((string) $second->getStagedFilename()));
        self::assertTrue($filesystem->fileExists((string) $first->getStagedFilename()));
    }

    public function testAnOlderSharedFileStaysUntilItsLastCandidateIsGone(): void
    {
        $manager = $this->manager();
        $path = 'shared-' . uniqid() . '.jpg';
        $trackPath = 'candidates/shared-' . uniqid() . '.gpx';
        $tracks = [];

        foreach ([self::USER, self::OTHER_USER] as $email) {
            $photo = (new PhotoImportCandidate())
                ->setUser($this->getUser($email))
                ->setFileHash(sha1($path))
                ->setOriginalName('bild.jpg')
                ->setStagedFilename($path);
            $tracks[] = $track = (new TrackImportCandidate())
                ->setUser($this->getUser($email))
                ->setSource(TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
                ->setType('Ride')
                ->setName('shared-test')
                ->setTrackFilename($trackPath)
                ->setStartDateTime(new \DateTime('2020-01-01'))
                ->setStartCoord(new Coord(53.55, 9.99))
                ->setEndCoord(new Coord(53.56, 9.98))
                ->setDistance(1000.0)
                ->setElapsedTime(600)
                ->setPolyline('}_~iHnkxh@');
            $manager->persist($photo);
            $manager->persist($track);
        }

        $manager->flush();

        $trackFilesystem = static::getContainer()->get('oneup_flysystem.flysystem_track_track_filesystem');
        $trackFilesystem->write($trackPath, '<gpx/>');
        $remover = new TrackCandidateRemover($trackFilesystem, static::getContainer()->get('doctrine'));

        $remover->remove($tracks[0]);
        self::assertTrue($trackFilesystem->fileExists($trackPath));
        $remover->remove($tracks[1]);
        self::assertFalse($trackFilesystem->fileExists($trackPath));

        $this->filesystem()->write($path, 'bild');
        $this->rejectUndatedPhotos();
        self::assertTrue($this->filesystem()->fileExists($path));

        $this->loginAs($this->client, self::OTHER_USER);
        $this->rejectUndatedPhotos();
        self::assertFalse($this->filesystem()->fileExists($path));
    }

    /** @return iterable<string, array{string}> */
    public static function limiters(): iterable
    {
        yield 'Drossel' => ['upload'];
        yield 'Tagesmenge' => ['upload_daily_volume'];
    }

    #[DataProvider('limiters')]
    public function testTheCityImageIsLimited(string $limiter): void
    {
        $this->client->request('GET', '/hamburg/edit');
        $form = $this->client->getCrawler()->filter('form[name="city"]')->form();
        $this->exhaust($limiter);

        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), ['city' => ['imageFile' => ['file' => $this->jpeg()]]]);

        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('form[name="city"]', 'upload' === $limiter ? 'Zu viele Uploads' : UploadQuota::MESSAGE_EXHAUSTED);
        self::assertNull($this->manager()->getRepository(City::class)->findOneBy(['city' => 'Hamburg'])?->getImageName());

        // Ohne Bild bleibt die Stadt bearbeitbar.
        $this->client->request('POST', $form->getUri(), $form->getPhpValues());
        self::assertResponseRedirects();
    }

    #[DataProvider('limiters')]
    public function testTheRideImageIsLimited(string $limiter): void
    {
        $url = $this->rideUrl() . '/socialpreview';
        $this->client->request('GET', $url);
        $form = $this->client->getCrawler()->filter('form[name="ride_social_preview"]')->form();
        $this->exhaust($limiter);

        $this->client->request('POST', $url, $form->getPhpValues(), ['ride_social_preview' => ['imageFile' => ['file' => $this->jpeg()]]]);

        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('form[name="ride_social_preview"]', 'upload' === $limiter ? 'Zu viele Uploads' : UploadQuota::MESSAGE_EXHAUSTED);

        $this->client->request('POST', $url, $form->getPhpValues());
        self::assertResponseIsSuccessful();
    }

    public function testAStoredRideImageCountsOnce(): void
    {
        $url = $this->rideUrl() . '/socialpreview';
        $values = $this->client->request('GET', $url)->filter('form[name="ride_social_preview"]')->form()->getPhpValues();

        $this->client->request('POST', $url, $values, ['ride_social_preview' => ['imageFile' => ['file' => $this->jpeg()]]]);

        self::assertResponseIsSuccessful();
        self::assertSame(4999, $this->remaining('upload_daily_files'));

        $ride = $this->ride();
        self::assertNotNull($ride->getImageName());
        static::getContainer()->get('oneup_flysystem.flysystem_ride_image_filesystem')->delete((string) $ride->getImageName());
        $ride->setImageName(null);
        $this->manager()->flush();
    }

    public function testTheRidePagePhotoUploadStopsAtTheDailyLimit(): void
    {
        $photos = $this->rideUrl() . '/addphoto';
        $this->client->request('GET', $photos);
        $session = $this->client->getRequest()->getSession();
        $session->set('_csrf/photo_upload', 'test_token');
        $session->save();
        $this->exhaust('upload_daily_files');

        $this->client->request('POST', $photos, ['_token' => 'test_token'], ['file' => $this->jpeg()]);
        self::assertResponseStatusCodeSame(429);
        self::assertSame(UploadQuota::MESSAGE_EXHAUSTED, $this->client->getResponse()->getContent());
    }

    public function testAConvertedTrackLeavesNoTemporaryFile(): void
    {
        $pattern = sys_get_temp_dir() . '/track2gpx*';
        $before = glob($pattern);
        $fixture = __DIR__ . '/../Criticalmass/Geo/FitService/fixtures/road-cycling.fit';

        $this->uploadTrack($fixture);
        self::assertResponseRedirects();
        self::assertSame($before, glob($pattern));

        $tracks = $this->manager()->getRepository(Track::class)->count([]);
        $this->exhaust('upload_daily_files');

        $this->uploadTrack($fixture);
        self::assertResponseStatusCodeSame(429);
        self::assertSame($before, glob($pattern));
        self::assertSame($tracks, $this->manager()->getRepository(Track::class)->count([]));
    }

    public function testRemovingStravaCandidatesKeepsUploads(): void
    {
        /** @var TrackImportCandidateRepository $repository */
        $repository = $this->manager()->getRepository(TrackImportCandidate::class);
        $before = $repository->countStravaCandidates();

        foreach ([TrackImportCandidate::CANDIDATE_SOURCE_STRAVA, TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD] as $source) {
            $candidate = (new TrackImportCandidate())
                ->setUser($this->getUser(self::USER))
                ->setSource($source)
                ->setType('Ride')
                ->setName('purge-test')
                ->setStartDateTime(new \DateTime('2020-01-01'))
                ->setStartCoord(new Coord(53.55, 9.99))
                ->setEndCoord(new Coord(53.56, 9.98))
                ->setDistance(1000.0)
                ->setElapsedTime(600)
                ->setPolyline('}_~iHnkxh@');
            $this->manager()->persist($candidate);
        }

        $this->manager()->flush();
        $uploads = $repository->count(['source' => TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD]);

        self::assertSame($before + 1, $repository->removeStravaCandidates());
        self::assertSame(0, $repository->countStravaCandidates());
        self::assertSame($uploads, $repository->count(['source' => TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD]));
    }

    private function rejectUndatedPhotos(): void
    {
        $this->client->request('GET', '/upload/review');
        $token = $this->client->getCrawler()->filter('form[action$="/upload/review/photos/undated/reject"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/upload/review/photos/undated/reject', ['_token' => $token]);
        self::assertResponseRedirects();
    }

    private function uploadTrack(string $path): void
    {
        $form = $this->client->request('GET', $this->rideUrl() . '/addtrack')->filter('form[name="form"]')->form();

        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), ['form' => ['trackFile' => ['file' => new UploadedFile($path, 'ride.fit', null, null, true)]]]);
    }

    private function stage(string $content, string $email): PhotoImportCandidate
    {
        $this->client->request('POST', '/upload/file', ['_token' => $this->bulkToken()], ['file' => $this->jpeg($content)]);
        self::assertResponseIsSuccessful();

        $candidate = $this->manager()->getRepository(PhotoImportCandidate::class)->findOneBy(['user' => $this->getUser($email), 'fileHash' => sha1($content)]);
        self::assertInstanceOf(PhotoImportCandidate::class, $candidate);
        self::assertTrue($this->filesystem()->fileExists((string) $candidate->getStagedFilename()));

        return $candidate;
    }

    private function bulkToken(): string
    {
        return (string) $this->client->request('GET', '/upload')->filter('[data-unified-upload-csrf-token-value]')->attr('data-unified-upload-csrf-token-value');
    }

    private function jpeg(?string $content = null): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'quota_');
        $this->files[] = $path;

        if (null === $content) {
            imagejpeg(imagecreatetruecolor(20, 10), $path);
            $content = file_get_contents($path) . uniqid('', true);
        }

        file_put_contents($path, $content);

        return new UploadedFile($path, 'bild.jpg', 'image/jpeg', null, true);
    }

    private function ride(): Ride
    {
        $ride = $this->manager()->createQueryBuilder()
            ->select('r')->from(Ride::class, 'r')->join('r.city', 'c')
            ->where('c.city = :city')->andWhere('r.dateTime < :now')
            ->setParameter('city', 'Hamburg')->setParameter('now', new \DateTime())
            ->orderBy('r.dateTime', 'DESC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
        self::assertInstanceOf(Ride::class, $ride);

        return $ride;
    }

    private function rideUrl(): string
    {
        $ride = $this->ride();

        return sprintf('/%s/%s', $ride->getCity()->getMainSlugString(), $ride->getDateTime()->format('Y-m-d'));
    }

    private function exhaust(string $name): void
    {
        $limiter = static::getContainer()->get('limiter.' . $name)->create('user-' . $this->getUser(self::USER)->getId());
        $limiter->consume($limiter->consume(0)->getRemainingTokens());
    }

    private function remaining(string $name): int
    {
        return static::getContainer()->get('limiter.' . $name)->create('user-' . $this->getUser(self::USER)->getId())->consume(0)->getRemainingTokens();
    }

    private function resetLimiters(): void
    {
        foreach ([self::USER, self::OTHER_USER] as $email) {
            foreach (['upload', 'upload_daily_files', 'upload_daily_volume'] as $limiter) {
                static::getContainer()->get('limiter.' . $limiter)->create('user-' . $this->getUser($email)->getId())->reset();
            }
        }
    }

    private function filesystem(): FilesystemOperator
    {
        return static::getContainer()->get('oneup_flysystem.flysystem_photo_candidate_filesystem');
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
