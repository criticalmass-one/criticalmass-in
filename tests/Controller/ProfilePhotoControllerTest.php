<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\User;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ProfilePhotoControllerTest extends AbstractControllerTestCase
{
    private const string OWNER = 'testuser@criticalmass.in';

    /** 1x1 PNG */
    private const string IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /** @var list<string> */
    private array $renditions = [];

    /** @var list<string> */
    private array $originals = [];

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->renditions);

        if ([] !== $this->originals) {
            foreach ($this->originals as $name) {
                if ($this->userPhotos()->fileExists($name)) {
                    $this->userPhotos()->delete($name);
                }
            }

            static::getContainer()->get('doctrine')->getConnection()->executeStatement(
                'UPDATE app_user SET imagename = NULL, ownprofilephoto = false WHERE email = :email',
                ['email' => self::OWNER],
            );
        }

        parent::tearDown();
    }

    public function testUploadPageRendersForUserWithoutProfilePhoto(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $this->assertNull($this->getUser('testuser@criticalmass.in')->getImageName());

        // Nur dev prueft die Routen-Anforderungen streng. Dort scheiterte die Seite mit
        // einem 500er, weil der leere Bildpfad nicht auf "path: .+" von
        // liip_imagine_filter passt; in test und prod entstand ein kaputtes <img>.
        $client->getContainer()->get('router')->getGenerator()->setStrictRequirements(true);

        $crawler = $client->request('GET', '/profile/profilephoto');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $this->assertCount(0, $crawler->filter('img.img-thumbnail'));
        $this->assertCount(1, $crawler->filter('.fa-user.fa-3x'));
        $this->assertCount(1, $crawler->filter('input[type="file"]'));
    }

    public function testUploadPageRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $client->request('GET', '/profile/profilephoto');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testRemovingTheProfilePhotoDeletesFileAndRenditions(): void
    {
        $client = static::createClient();
        $name = $this->giveProfilePhoto();
        $rendition = $this->rendition('user_profile_photo_small', $name);
        $galleryRendition = $this->rendition('gallery_photo_thumb', $name);
        $this->loginAs($client, self::OWNER);

        $crawler = $client->request('GET', '/profile/profilephoto');
        $client->submit($crawler->filter('#profile-photo-remove')->form());

        self::assertResponseRedirects('/profile/profilephoto');
        self::assertFileDoesNotExist($rendition);
        self::assertFileExists($galleryRendition, 'Fassungen der Fotos bleiben unberuehrt.');
        self::assertFalse($this->userPhotos()->fileExists($name));

        $user = $this->reloadedOwner();
        self::assertNull($user->getImageName());
        self::assertFalse($user->hasOwnProfilePhoto());

        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('#profile-photo-remove'));
    }

    public function testRemovingTheProfilePhotoNeedsAPostWithAToken(): void
    {
        $client = static::createClient();
        $name = $this->giveProfilePhoto();
        $this->loginAs($client, self::OWNER);

        $client->request('GET', '/profile/profilephoto/remove');
        $client->request('POST', '/profile/profilephoto/remove', ['_token' => 'falsch']);

        self::assertResponseRedirects('/profile/profilephoto');
        self::assertSame($name, $this->reloadedOwner()->getImageName());
        self::assertTrue($this->userPhotos()->fileExists($name));
    }

    public function testReplacingTheProfilePhotoRemovesTheRenditionsOfTheFormerOne(): void
    {
        $client = static::createClient();
        $former = $this->giveProfilePhoto();
        $rendition = $this->rendition('user_profile_photo_medium', $former);
        $this->loginAs($client, self::OWNER);

        $file = tempnam(sys_get_temp_dir(), 'profile-photo');
        file_put_contents($file, base64_decode(self::IMAGE));

        $crawler = $client->request('GET', '/profile/profilephoto');
        $form = $crawler->filter('form[name="user_profile_photo"]')->form();
        $client->request('POST', '/profile/profilephoto', $form->getPhpValues(), ['user_profile_photo' => ['imageFile' => ['file' => new UploadedFile($file, 'neu.png', 'image/png', null, true)]]]);

        self::assertResponseIsSuccessful();
        $current = $this->reloadedOwner()->getImageName();
        self::assertNotNull($current);
        $this->originals[] = $current;
        self::assertNotSame($former, $current);
        self::assertFileDoesNotExist($rendition);
        self::assertFalse($this->userPhotos()->fileExists($former));
    }

    public function testTheCommandRemovesOnlyRenditionsOfFormerProfilePhotos(): void
    {
        static::createClient();
        $current = $this->rendition('user_profile_photo_small', $this->giveProfilePhoto());
        $formerName = sprintf('former-%s.png', bin2hex(random_bytes(6)));
        $former = $this->rendition('user_profile_photo_small', $formerName);
        $gallery = $this->rendition('gallery_photo_thumb', $formerName);
        $photoCopy = $this->rendition('user_profile_photo_small', 'hamburg_ride_001.jpg');

        $command = new CommandTester((new Application(static::$kernel))->find('criticalmass:profile-photo:remove-replaced-renditions'));

        $command->execute([]);
        self::assertFileExists($former, 'Ohne --force wird nichts geloescht.');

        $command->execute(['--force' => true]);
        self::assertFileDoesNotExist($former);
        self::assertFileExists($current);
        self::assertFileExists($gallery);
        self::assertFileExists($photoCopy, 'Ein Name, den ein Foto traegt, bleibt.');
    }

    private function giveProfilePhoto(): string
    {
        $name = sprintf('profile-%s.png', bin2hex(random_bytes(6)));
        $this->userPhotos()->write($name, (string) base64_decode(self::IMAGE));
        $this->originals[] = $name;

        $user = $this->getUser(self::OWNER);
        $user->setImageName($name);
        $user->setOwnProfilePhoto(true);
        static::getContainer()->get('doctrine')->getManager()->flush();

        return $name;
    }

    private function rendition(string $filter, string $name): string
    {
        $path = sprintf('%s/public/media/cache/%s/%s', static::getContainer()->getParameter('kernel.project_dir'), $filter, $name);
        (new Filesystem())->dumpFile($path, 'rendition');
        $this->renditions[] = $path;

        return $path;
    }

    private function reloadedOwner(): User
    {
        static::getContainer()->get('doctrine')->getManager()->clear();

        return $this->getUser(self::OWNER);
    }

    private function userPhotos(): FilesystemOperator
    {
        /** @var FilesystemOperator $filesystem */
        $filesystem = static::getContainer()->get('oneup_flysystem.flysystem_user_photo_filesystem');

        return $filesystem;
    }
}
