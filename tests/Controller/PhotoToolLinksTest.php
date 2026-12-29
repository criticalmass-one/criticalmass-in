<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Tests\Controller\Photo\Double\FakePhotoStorage;

/**
 * Die Fotoseite fuehrt zu den Werkzeugen "Zensieren" und "Verorten" — fuer
 * alle, die das Foto bearbeiten duerfen, und nur fuer sie.
 */
class PhotoToolLinksTest extends AbstractControllerTestCase
{
    private const string OWNER = 'testuser@criticalmass.in';
    private const string OTHER = 'cyclist@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';
    private const string PHOTO = 'hamburg_ride_001.jpg';

    private FakePhotoStorage $storage;

    private function client(?string $email): KernelBrowser
    {
        static::ensureKernelShutdown();
        $client = static::createClient();

        // Die Fotoseite fragt nach der Originaldatei; die Fixtures haben keine.
        $this->storage = new FakePhotoStorage();
        static::getContainer()->set(PhotoStorageInterface::class, $this->storage);

        if (null !== $email) {
            $this->loginAs($client, $email);
        }

        return $client;
    }

    private function photoId(): int
    {
        $id = static::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT id FROM photo WHERE imagename = ?', [self::PHOTO]);
        self::assertNotFalse($id);

        return (int) $id;
    }

    public function testThePhotoPageLinksToTheToolsForThoseWhoMayEdit(): void
    {
        $id = $this->photoId();
        $censor = sprintf('a.btn[href="/photo/%d/censor"]', $id);
        $place = sprintf('a.btn[href="/photo/%d/place"]', $id);

        foreach ([self::OWNER, self::ADMIN] as $email) {
            $crawler = $this->client($email)->request('GET', sprintf('/photo/%d', $id));
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter($censor), $email);
            self::assertStringContainsString('Zensieren', $crawler->filter($censor)->text());
            self::assertCount(1, $crawler->filter($place), $email);
            self::assertStringContainsString('Verorten', $crawler->filter($place)->text());
        }

        foreach ([null, self::OTHER] as $email) {
            $crawler = $this->client($email)->request('GET', sprintf('/photo/%d', $id));
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('a[href$="/censor"]'), (string) $email);
            self::assertCount(0, $crawler->filter('a[href$="/place"]'), (string) $email);
        }
    }

    public function testThePhotoPageOffersNoCensoringWithoutTheOriginalFile(): void
    {
        $client = $this->client(self::OWNER);
        $this->storage->missing = [self::PHOTO];
        $id = $this->photoId();

        $crawler = $client->request('GET', sprintf('/photo/%d', $id));
        self::assertResponseIsSuccessful();

        self::assertCount(0, $crawler->filter('a[href$="/censor"]'));
        self::assertCount(1, $crawler->filter(sprintf('a.btn[href="/photo/%d/place"]', $id)));
    }
}
