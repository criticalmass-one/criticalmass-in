<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;
use App\Entity\FrontpageTeaser;
use App\Entity\Ride;
use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ImageUploadRestrictionTest extends AbstractControllerTestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private function file(string $content, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    /** @return iterable<string, array{class-string<City|Ride|User|FrontpageTeaser>}> */
    public static function entities(): iterable
    {
        foreach ([City::class, Ride::class, User::class, FrontpageTeaser::class] as $class) {
            yield $class => [$class];
        }
    }

    /** @param class-string<City|Ride|User|FrontpageTeaser> $class */
    #[DataProvider('entities')]
    public function testOnlyImagesAreAccepted(string $class): void
    {
        $validator = static::getContainer()->get('validator');

        $this->assertCount(0, $validator->validatePropertyValue($class, 'imageFile', $this->file((string) base64_decode(self::PNG), 'bild.png')));
        $this->assertCount(1, $validator->validatePropertyValue($class, 'imageFile', $this->file('<!DOCTYPE html><html><body>x</body></html>', 'bild.png')));
        $this->assertCount(1, $validator->validatePropertyValue($class, 'imageFile', $this->file('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"/>', 'bild.png')));
    }

    /**
     * Fund G2: Eine Bildbombe hat einen gueltigen MIME-Typ; erst SafeImage
     * sieht, dass sie 100.000 × 100.000 Pixel hat.
     */
    #[DataProvider('entities')]
    public function testImageBombsAreRejected(string $class): void
    {
        $validator = static::getContainer()->get('validator');

        $this->assertCount(1, $validator->validatePropertyValue($class, 'imageFile', $this->file(\Tests\Criticalmass\Image\Guard\ImageBombGuardTest::png(100_000, 100_000), 'bild.png')));
        $this->assertCount(1, $validator->validatePropertyValue($class, 'imageFile', $this->file(\Tests\Criticalmass\Image\Guard\ImageBombGuardTest::gif(1000), 'bild.gif')));
    }

    public function testProfilePhotoFormRejectsHtmlWithoutBreakingTheSession(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $crawler = $client->request('GET', '/profile/profilephoto');

        $form = $crawler->filter('form[name="user_profile_photo"]')->form();
        $values = $form->getPhpValues();
        $client->request('POST', '/profile/profilephoto', $values, ['user_profile_photo' => ['imageFile' => ['file' => $this->file('<!DOCTYPE html><html><body>x</body></html>', 'bild.png')]]]);

        $this->assertLessThan(500, $client->getResponse()->getStatusCode());
        $this->assertNull($this->getUser('testuser@criticalmass.in')->getImageName());

        $client->request('GET', '/profile/');
        $this->assertResponseIsSuccessful();
    }
}
