<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Photo;

/**
 * Gelöschte und deaktivierte Fotos bleiben für alle anderen gesperrt, Administratoren
 * sehen sie mit einem Hinweis. Das Bild kommt dann aus dem privaten Verzeichnis.
 */
class HiddenPhotoAdminViewTest extends AbstractControllerTestCase
{
    private const string DELETED_IMAGE_NAME = 'hamburg_ride_deleted.jpg';
    private const string DISABLED_IMAGE_NAME = 'berlin_ride_disabled.jpg';
    private const string ADMIN = 'admin@criticalmass.in';
    private const string REGULAR_USER = 'testuser@criticalmass.in';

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
        $photo = static::getContainer()->get('doctrine')->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);

        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    private function photoPath(Photo $photo): string
    {
        return static::getContainer()->get(ObjectRouterInterface::class)->generate($photo);
    }

    private function placeHiddenFile(string $imageName): string
    {
        $directory = static::getContainer()->getParameter('photo.hidden_directory') . '/photos';

        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $file = $directory . '/' . $imageName;
        file_put_contents($file, 'hidden-image-bytes');
        $this->createdFiles[] = $file;

        return $file;
    }

    public function testARegularUserIsRefusedTheDeletedPhoto(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::REGULAR_USER);

        $client->request('GET', $this->photoPath($this->photo(self::DELETED_IMAGE_NAME)));

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheAdminSeesTheDeletedPhotoWithANotice(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);
        $photo = $this->photo(self::DELETED_IMAGE_NAME);

        $client->request('GET', $this->photoPath($photo));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-danger', 'Dieses Foto wurde gelöscht.');
        self::assertSelectorExists(sprintf('img#photo[src="/photo/%d/hidden-image"]', $photo->getId()));
        self::assertSelectorNotExists('a[href$="/download"]');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
    }

    public function testTheAdminSeesTheDisabledPhotoWithANotice(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);

        $client->request('GET', $this->photoPath($this->photo(self::DISABLED_IMAGE_NAME)));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-danger', 'Dieses Foto ist deaktiviert.');
    }

    public function testAVisiblePhotoShowsNoNotice(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);

        $client->request('GET', $this->photoPath($this->photo('hamburg_ride_001.jpg')));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.alert-danger');
    }

    public function testTheHiddenImageIsRefusedToARegularUser(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::REGULAR_USER);
        $photo = $this->photo(self::DELETED_IMAGE_NAME);
        $this->placeHiddenFile(self::DELETED_IMAGE_NAME);

        $client->request('GET', sprintf('/photo/%d/hidden-image', $photo->getId()));

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheHiddenImageIsDeliveredToTheAdmin(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);
        $photo = $this->photo(self::DELETED_IMAGE_NAME);
        $this->placeHiddenFile(self::DELETED_IMAGE_NAME);

        $client->request('GET', sprintf('/photo/%d/hidden-image', $photo->getId()));

        self::assertResponseIsSuccessful();
        self::assertSame('hidden-image-bytes', $client->getInternalResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAMissingHiddenImageIsNotFound(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::ADMIN);
        $photo = $this->photo(self::DELETED_IMAGE_NAME);

        $client->request('GET', sprintf('/photo/%d/hidden-image', $photo->getId()));

        self::assertResponseStatusCodeSame(404);
    }
}
