<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Photo;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Umschalten, Loeschen, Hauptbild und Drehen laufen nur per POST mit
 * CSRF-Token (`photo_<aktion>_<Foto-ID>`), die Formulare stehen auf der Seite
 * "Fotos bearbeiten" einer Tour.
 */
class PhotoManagementControllerTest extends AbstractControllerTestCase
{
    private const IMAGE_NAME = 'hamburg_ride_001.jpg';
    private const OWNER = 'testuser@criticalmass.in';

    /** Immer frisch aus der Datenbank — der Client bootet den Kernel je Anfrage neu. */
    private function photo(): Photo
    {
        /** @var ManagerRegistry $doctrine */
        $doctrine = static::getContainer()->get('doctrine');
        $doctrine->getManager()->clear();

        $photo = $doctrine->getRepository(Photo::class)->findOneBy(['imageName' => self::IMAGE_NAME]);

        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    private function path(Photo $photo, string $route): string
    {
        return static::getContainer()->get(ObjectRouterInterface::class)->generate($photo, $route);
    }

    /** Liest das Token aus dem Formular der Seite "Fotos bearbeiten". */
    private function tokenFromManagePage(KernelBrowser $client, Photo $photo, string $route): string
    {
        $managePath = static::getContainer()->get(ObjectRouterInterface::class)
            ->generate($photo->getRide(), 'caldera_criticalmass_photo_manage');

        $crawler = $client->request('GET', $managePath);
        self::assertResponseIsSuccessful();

        $field = $crawler->filter(sprintf('form[method="post"][action="%s"] input[name="_token"]', $this->path($photo, $route)));
        self::assertGreaterThan(0, $field->count(), sprintf('Kein Formular fuer %s auf %s', $route, $managePath));

        return (string) $field->first()->attr('value');
    }

    private function resetPhoto(): void
    {
        $connection = static::getContainer()->get('doctrine')->getConnection();
        $connection->executeStatement('UPDATE photo SET enabled = true, deleted = false WHERE imagename = :name', ['name' => self::IMAGE_NAME]);
    }

    public function testTheOwnerTogglesThePhotoOutOfAndBackIntoTheGallery(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $photo = $this->photo();
        self::assertTrue($photo->isEnabled());

        $router = static::getContainer()->get(ObjectRouterInterface::class);
        $photoPath = $router->generate($photo);
        $galleryPath = $router->generate($photo->getRide(), 'caldera_criticalmass_photo_ride_list');
        $togglePath = $this->path($photo, 'caldera_criticalmass_photo_toggle');

        try {
            $token = $this->tokenFromManagePage($client, $photo, 'caldera_criticalmass_photo_toggle');
            $client->request('POST', $togglePath, ['_token' => $token], server: ['HTTP_REFERER' => $galleryPath]);

            self::assertResponseRedirects($galleryPath);
            self::assertFalse($this->photo()->isEnabled());

            $client->request('GET', $galleryPath);

            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists(sprintf('a[href="%s"]', $photoPath));

            $token = $this->tokenFromManagePage($client, $photo, 'caldera_criticalmass_photo_toggle');
            $client->request('POST', $togglePath, ['_token' => $token], server: ['HTTP_REFERER' => $galleryPath]);

            self::assertResponseRedirects($galleryPath);
            self::assertTrue($this->photo()->isEnabled());

            $client->request('GET', $galleryPath);

            self::assertResponseIsSuccessful();
            self::assertSelectorExists(sprintf('a[href="%s"]', $photoPath));
        } finally {
            $this->resetPhoto();
        }
    }

    public function testSomeoneElseMayNotToggleThePhoto(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'cyclist@criticalmass.in');

        $photo = $this->photo();

        $client->request('POST', $this->path($photo, 'caldera_criticalmass_photo_toggle'), ['_token' => 'egal']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->photo()->isEnabled());
    }

    /** @return iterable<string, array{string}> */
    public static function actions(): iterable
    {
        yield 'umschalten' => ['caldera_criticalmass_photo_toggle'];
        yield 'loeschen' => ['caldera_criticalmass_photo_delete'];
        yield 'Hauptbild' => ['caldera_criticalmass_photo_featured'];
        yield 'drehen' => ['caldera_criticalmass_photo_rotate'];
    }

    #[DataProvider('actions')]
    public function testGetNoLongerChangesThePhoto(string $route): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $photo = $this->photo();
        $featuredBefore = $photo->getRide()->getFeaturedPhoto()?->getId();

        $client->request('GET', $this->path($photo, $route));

        self::assertResponseStatusCodeSame(405);

        $photo = $this->photo();
        self::assertTrue($photo->isEnabled());
        self::assertFalse($photo->isDeleted());
        self::assertSame($featuredBefore, $photo->getRide()->getFeaturedPhoto()?->getId());
    }

    #[DataProvider('actions')]
    public function testPostWithoutValidTokenIsRejected(string $route): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $photo = $this->photo();
        $featuredBefore = $photo->getRide()->getFeaturedPhoto()?->getId();

        $client->request('POST', $this->path($photo, $route), ['_token' => 'geraten', 'direction' => 'left']);

        self::assertResponseStatusCodeSame(403);

        $photo = $this->photo();
        self::assertTrue($photo->isEnabled());
        self::assertFalse($photo->isDeleted());
        self::assertSame($featuredBefore, $photo->getRide()->getFeaturedPhoto()?->getId());
    }

    public function testTokenOfAnotherPhotoIsRejected(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $photo = $this->photo();
        $token = $this->tokenFromManagePage($client, $photo, 'caldera_criticalmass_photo_toggle');

        // Gleiches Token, aber an die Loeschen-Aktion: anderer Intent, muss scheitern.
        $client->request('POST', $this->path($photo, 'caldera_criticalmass_photo_delete'), ['_token' => $token]);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->photo()->isDeleted());
    }

    public function testTheOwnerDeletesThePhoto(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $photo = $this->photo();

        try {
            $token = $this->tokenFromManagePage($client, $photo, 'caldera_criticalmass_photo_delete');
            $client->request('POST', $this->path($photo, 'caldera_criticalmass_photo_delete'), ['_token' => $token]);

            self::assertResponseRedirects();
            self::assertTrue($this->photo()->isDeleted());
        } finally {
            $this->resetPhoto();
        }
    }

    public function testTheOwnerSetsAndReleasesTheFeaturedPhoto(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER);

        $photo = $this->photo();
        $rideId = $photo->getRide()->getId();
        $featuredBefore = $photo->getRide()->getFeaturedPhoto()?->getId();
        $featuredPath = $this->path($photo, 'caldera_criticalmass_photo_featured');
        $connection = static::getContainer()->get('doctrine')->getConnection();

        try {
            $connection->executeStatement('UPDATE ride SET featured_photo = NULL WHERE id = :id', ['id' => $rideId]);

            $token = $this->tokenFromManagePage($client, $this->photo(), 'caldera_criticalmass_photo_featured');
            $client->request('POST', $featuredPath, ['_token' => $token]);

            self::assertResponseRedirects();
            self::assertSame($photo->getId(), $this->photo()->getRide()->getFeaturedPhoto()?->getId());

            $token = $this->tokenFromManagePage($client, $this->photo(), 'caldera_criticalmass_photo_featured');
            self::assertSelectorTextContains(sprintf('form[action="%s"] button', $featuredPath), 'Hauptbild lösen');
            $client->request('POST', $featuredPath, ['_token' => $token]);

            self::assertResponseRedirects();
            self::assertNull($this->photo()->getRide()->getFeaturedPhoto());
        } finally {
            static::getContainer()->get('doctrine')->getConnection()
                ->executeStatement('UPDATE ride SET featured_photo = :photo WHERE id = :id', ['photo' => $featuredBefore, 'id' => $rideId]);
        }
    }
}
