<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Design\DesignChoice;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Tests\Controller\AbstractControllerTestCase;
use Tests\Criticalmass\Image\Guard\ImageBombGuardTest;

/**
 * Hochladen und Pruefen in der neuen Ansicht.
 */
class UploadReviewTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['FEATURE_DESIGN_V2'] = 'true';
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();

        foreach ([TrackImportCandidate::class => 'fileHash', PhotoImportCandidate::class => 'fileHash'] as $class => $field) {
            $em->createQuery(sprintf("DELETE FROM %s c WHERE c.%s LIKE 'v2review%%'", $class, $field))->execute();
        }

        unset($_ENV['FEATURE_DESIGN_V2']);

        parent::tearDown();
    }

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, DesignChoice::V2));
        $this->loginAs($client, self::USER);

        return $client;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function parkTrack(string $name, ?Ride $ride = null): TrackImportCandidate
    {
        $em = $this->em();
        $user = $em->getRepository(User::class)->findOneBy(['email' => self::USER]);
        self::assertInstanceOf(User::class, $user);

        $candidate = (new TrackImportCandidate())
            ->setUser($user)
            ->setRide($ride)
            ->setSource(TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->setType('Ride')
            ->setName($name)
            ->setOriginalName($name . '.gpx')
            ->setFileHash('v2review' . uniqid())
            // Weit weg von jeder Tour der Fixtures, damit der Track ungeklaert bleibt.
            ->setStartDateTime(new \DateTime('2009-03-04 05:06:00'))
            ->setStartCoord(new Coord(53.55, 9.99))
            ->setEndCoord(new Coord(53.56, 9.98))
            ->setDistance(12.34)
            ->setElapsedTime(600)
            ->setPolyline('}_~iHnkxh@');
        $em->persist($candidate);
        $em->flush();

        return $candidate;
    }

    /** @return iterable<string, array{string}> */
    public static function privatePages(): iterable
    {
        yield 'Hochladen' => ['/upload'];
        yield 'Pruefen' => ['/upload/review'];
        yield 'Deine Fotos' => ['/photos/list'];
    }

    /** Seiten mit privaten Inhalten laden keine Besuchsstatistik. */
    #[DataProvider('privatePages')]
    public function testPrivatePagesLoadNoAnalytics(string $path): void
    {
        $client = $this->client();

        $client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');

        $source = static::getContainer()->get('twig')->getLoader()->getSourceContext(match ($path) {
            '/upload' => 'v2/Upload/unified-upload.html.twig',
            '/upload/review' => 'v2/Upload/unified-review.html.twig',
            default => 'v2/PhotoManagement/user_list.html.twig',
        });
        self::assertMatchesRegularExpression('/\{% block analytics %\}\s*\{% endblock %\}/', $source->getCode());
    }

    public function testTheUploadPageWarnsThatTracksArePublic(): void
    {
        $client = $this->client();

        $client->request('GET', '/upload');

        self::assertSelectorExists('[data-controller~="unified-upload"]');
        self::assertSelectorTextContains('[data-track-privacy-hint]', 'öffentlich sichtbar');
    }

    public function testManyTracksAreSpreadOverPages(): void
    {
        $client = $this->client();

        for ($i = 0; $i < 60; ++$i) {
            $this->parkTrack('Seite ' . $i);
        }

        $crawler = $client->request('GET', '/upload/review');
        self::assertCount(50, $crawler->filter('form[name^="track_"]:not([name="track_review_bulk"])'));

        $crawler = $client->request('GET', '/upload/review?page=2');
        $forms = $crawler->filter('form[name^="track_"]:not([name="track_review_bulk"])');
        self::assertGreaterThanOrEqual(10, $forms->count());
        self::assertLessThan(50, $forms->count());

        $client->submit($forms->last()->selectButton('Verwerfen')->form());
        self::assertResponseRedirects('/upload/review?page=2');

        $client->request('GET', '/upload/review?page=900');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.cm-pager');

        $client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, DesignChoice::V1));
        $client->request('GET', '/upload/review?page=2');
        self::assertSelectorNotExists('body.cm-v2');
        self::assertSelectorExists('.pagination');
    }

    public function testAParkedTrackIsShownAndRejected(): void
    {
        $client = $this->client();
        $id = $this->parkTrack('Erster <b>Track</b>')->getId();

        $crawler = $client->request('GET', '/upload/review');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorExists('[data-track-privacy-hint]');
        self::assertStringNotContainsString('<b>Track</b>', (string) $client->getResponse()->getContent());

        $form = $crawler->filter(sprintf('form[name="track_%d"]', $id));
        self::assertCount(1, $form);
        $client->submit($form->selectButton(sprintf('track_%d[reject]', $id))->form());
        self::assertResponseRedirects();

        $client->followRedirect();
        self::assertSelectorNotExists(sprintf('form[name="track_%d"]', $id));
    }

    /** Die Strecke liegt in Kilometern vor, die Uhrzeit gilt am Ort der Tour. */
    public function testAMatchedTrackShowsKilometersAndLocalTime(): void
    {
        $client = $this->client();
        $ride = $this->em()->getRepository(Ride::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(Ride::class, $ride);
        $city = $ride->getCity();
        self::assertNotNull($city);
        $cityId = $city->getId();
        $timezone = $city->getTimezone();
        $city->setTimezone('America/New_York');
        $id = $this->parkTrack('New York', $ride)->getId();

        try {
            $crawler = $client->request('GET', '/upload/review');
            self::assertResponseIsSuccessful();

            $text = str_replace("\u{a0}", ' ', $crawler->filter(sprintf('form[name="track_%d"]', $id))->closest('.cm-acc-cand')?->text() ?? '');
            self::assertStringContainsString('04.03.2009 00:06 Uhr', $text);
            self::assertStringContainsString('12,3 km', $text);
        } finally {
            $this->em()->clear();
            $this->em()->find(City::class, $cityId)?->setTimezone($timezone);
            $this->em()->flush();
        }
    }

    public function testAGalleryIsAssignedAndAnotherOneRejected(): void
    {
        $client = $this->client();
        $ride = $this->em()->getRepository(Ride::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(Ride::class, $ride);
        $rideId = $ride->getId();
        $dated = sprintf('img[alt="%s"]', $this->stagePhoto($ride->getDateTime()));
        $undated = sprintf('img[alt="%s"]', $this->stagePhoto(null));
        $known = $this->photoIds($rideId);

        $crawler = $client->request('GET', '/upload/review');
        self::assertResponseIsSuccessful();

        $client->submit($crawler->filter($dated)->closest('.cm-acc-gallery')?->filter('form[action$="/confirm"]')->form(['rideId' => (string) $rideId]));
        self::assertResponseRedirects('/upload/review');
        $new = array_diff($this->photoIds($rideId), $known);

        try {
            self::assertNotEmpty($new);

            $crawler = $client->followRedirect();
            self::assertSelectorNotExists($dated);
            $client->submit($crawler->filter($undated)->closest('.cm-acc-gallery')?->filter('form[action$="/reject"]')->form());
            self::assertResponseRedirects('/upload/review');

            $client->followRedirect();
            self::assertSelectorNotExists($undated);
        } finally {
            foreach ($new as $id) {
                $photo = $this->em()->find(Photo::class, $id);
                self::assertInstanceOf(Photo::class, $photo);
                $this->em()->remove($photo);
            }
            $this->em()->flush();
        }
    }

    private function stagePhoto(?\DateTimeInterface $taken): string
    {
        $em = $this->em();
        $hash = 'v2review' . uniqid();
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($image);
        static::getContainer()->get('oneup_flysystem.flysystem_photo_candidate_filesystem')->write($hash . '.jpg', (string) ob_get_clean());

        $em->persist((new PhotoImportCandidate())
            ->setUser($em->getRepository(User::class)->findOneBy(['email' => self::USER]))
            ->setFileHash($hash)
            ->setStagedFilename($hash . '.jpg')
            ->setOriginalName($hash . '.jpg')
            ->setMimeType('image/jpeg')
            ->setExifCreationDate(null !== $taken ? \DateTime::createFromInterface($taken) : null));
        $em->flush();

        return $hash . '.jpg';
    }

    /** @return list<int> */
    private function photoIds(?int $rideId): array
    {
        return array_map(intval(...), $this->em()->createQuery(sprintf('SELECT p.id FROM %s p WHERE p.ride = :ride', Photo::class))
            ->setParameter('ride', $rideId)
            ->getSingleColumnResult());
    }

    public function testAllUnresolvedTracksAreRejectedAtOnce(): void
    {
        $client = $this->client();
        $ids = [$this->parkTrack('eins')->getId(), $this->parkTrack('zwei')->getId()];

        $crawler = $client->request('GET', '/upload/review');
        $client->submit($crawler->filter('button[name$="[rejectUnresolved]"]')->form());
        self::assertResponseRedirects();

        $client->followRedirect();
        foreach ($ids as $id) {
            self::assertSelectorNotExists(sprintf('form[name="track_%d"]', $id));
        }
    }

    public function testTheLegacyUploaderShowsWhyAFileWasRefused(): void
    {
        $client = $this->client();
        $photo = $this->em()->getRepository(Photo::class)->findOneBy(['imageName' => 'hamburg_ride_001.jpg']);
        self::assertInstanceOf(Photo::class, $photo);
        $ride = $photo->getRide();
        self::assertInstanceOf(Ride::class, $ride);
        $user = $this->getUser(self::USER);
        static::getContainer()->get('limiter.upload')->create('user-' . $user->getId())->reset();

        $crawler = $client->request('GET', static::getContainer()->get(ObjectRouterInterface::class)
            ->generate($ride, 'caldera_criticalmass_gallery_legacy_photos_upload_ride'));
        self::assertResponseIsSuccessful();

        $file = (string) tempnam(sys_get_temp_dir(), 'v2_');
        file_put_contents($file, ImageBombGuardTest::png(100_000, 100_000));

        try {
            $form = $crawler->selectButton('Datei hochladen')->form();
            $field = $form[(string) $crawler->filter('input[type=file]')->attr('name')];
            self::assertInstanceOf(FileFormField::class, $field);
            $field->upload($file);
            $client->submit($form);

            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('body.cm-v2');
            self::assertSelectorTextContains('main', 'zu groß');
        } finally {
            @unlink($file);
        }
    }
}
