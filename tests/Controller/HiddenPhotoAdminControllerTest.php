<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\HiddenPhoto\PhotoFilePurger;
use App\Entity\Photo;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;

class HiddenPhotoAdminControllerTest extends AbstractControllerTestCase
{
    private const string ADMIN = 'admin@criticalmass.in';
    private const string DELETED_IMAGE_NAME = 'hamburg_ride_deleted.jpg';
    private const string DISABLED_IMAGE_NAME = 'berlin_ride_disabled.jpg';
    private const string VISIBLE_IMAGE_NAME = 'hamburg_ride_001.jpg';

    /** @var list<string> */
    private array $createdFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function photo(string $imageName): Photo
    {
        $manager = static::getContainer()->get(ManagerRegistry::class)->getManager();
        $manager->clear();
        $photo = $manager->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);
        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    /**
     * Legt Original (privat) und eine Cache-Fassung (öffentlich) für ein Foto an.
     *
     * @return list<string>
     */
    private function placeFiles(string $imageName): array
    {
        $container = static::getContainer();
        $files = [
            $container->getParameter('photo.hidden_directory') . '/photos/' . $imageName,
            $container->getParameter('kernel.project_dir') . '/public/media/cache/gallery_photo_thumb/' . $imageName,
        ];

        foreach ($files as $file) {
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0775, true);
            }

            file_put_contents($file, 'image-bytes');
            $this->createdFiles[] = $file;
        }

        return $files;
    }

    private function restore(string $imageName, bool $enabled, bool $deleted): void
    {
        $photo = $this->photo($imageName);
        $photo->setEnabled($enabled)->setDeleted($deleted);
        static::getContainer()->get(ManagerRegistry::class)->getManager()->flush();
    }

    public function testOnlyAdminsSeeTheList(): void
    {
        $client = static::createClient();

        $client->request('GET', '/moderation/fotos');
        self::assertResponseRedirects();

        $this->loginAs($client, 'testuser@criticalmass.in');
        $client->request('GET', '/moderation/fotos');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheListShowsDisabledAndDeletedPhotosOnly(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);

        $client->request('GET', '/moderation/fotos');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf('#hidden-photo-%d', $this->photo(self::DELETED_IMAGE_NAME)->getId()));
        self::assertSelectorExists(sprintf('#hidden-photo-%d', $this->photo(self::DISABLED_IMAGE_NAME)->getId()));
        self::assertSelectorNotExists(sprintf('#hidden-photo-%d', $this->photo(self::VISIBLE_IMAGE_NAME)->getId()));
    }

    public function testTheStatusFilterNarrowsTheList(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);

        $client->request('GET', '/moderation/fotos?status=geloescht');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf('#hidden-photo-%d', $this->photo(self::DELETED_IMAGE_NAME)->getId()));
        self::assertSelectorNotExists(sprintf('#hidden-photo-%d', $this->photo(self::DISABLED_IMAGE_NAME)->getId()));
    }

    public function testPurgingRemovesAllFilesButKeepsTheRow(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);
        $photoId = $this->photo(self::DELETED_IMAGE_NAME)->getId();
        $files = $this->placeFiles(self::DELETED_IMAGE_NAME);

        try {
            $crawler = $client->request('GET', '/moderation/fotos?status=geloescht');
            self::assertSelectorExists(sprintf('#hidden-photo-%d img', $photoId));

            $client->submit($crawler->filter(sprintf('#hidden-photo-%d form', $photoId))->form());

            self::assertResponseRedirects('/moderation/fotos?status=geloescht');
            foreach ($files as $file) {
                self::assertFileDoesNotExist($file);
            }

            $photo = $this->photo(self::DELETED_IMAGE_NAME);
            self::assertTrue($photo->isDeleted());
            self::assertFalse($photo->isEnabled());

            $client->followRedirect();
            self::assertSelectorTextContains('.alert-success', '2 Dateien endgültig gelöscht');
            self::assertSelectorTextContains(sprintf('#hidden-photo-%d', $photoId), 'ohne Dateien');
            self::assertSelectorNotExists(sprintf('#hidden-photo-%d form', $photoId));
        } finally {
            $this->restore(self::DELETED_IMAGE_NAME, true, true);
        }
    }

    public function testAPurgeWithoutTokenDeletesNothing(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);
        $photoId = $this->photo(self::DELETED_IMAGE_NAME)->getId();
        $files = $this->placeFiles(self::DELETED_IMAGE_NAME);

        $client->request('POST', sprintf('/moderation/fotos/%d/endgueltig-loeschen', $photoId), [
            sprintf('photo_purge_%d', $photoId) => ['purge' => ''],
        ]);

        self::assertResponseRedirects('/moderation/fotos');
        foreach ($files as $file) {
            self::assertFileExists($file);
        }
    }

    public function testAVisiblePhotoIsNeverPurged(): void
    {
        static::bootKernel();
        $photo = $this->photo(self::VISIBLE_IMAGE_NAME);
        $administrator = static::getContainer()->get(ManagerRegistry::class)->getRepository(User::class)->findOneBy(['email' => self::ADMIN]);

        $this->expectException(\LogicException::class);

        static::getContainer()->get(PhotoFilePurger::class)->purge($photo, $administrator);
    }

    public function testTheAccountMenuLinksTheModerationForAdmins(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);

        $client->request('GET', '/');

        self::assertSelectorExists('a[href="/moderation/reports"]');
    }
}
