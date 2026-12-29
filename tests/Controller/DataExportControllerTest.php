<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Photo;
use App\Entity\Track;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

class DataExportControllerTest extends AbstractControllerTestCase
{
    private const string TESTUSER = 'testuser@criticalmass.in';

    private function user(string $email): User
    {
        $user = static::getContainer()->get(ManagerRegistry::class)->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /** Der Begrenzer liegt in var/cache/test und überdauert Läufe — vorher leeren. */
    private function resetLimiter(User $user): void
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.data_export');
        $factory->create((string) $user->getId())->reset();
    }

    private function loggedInClient(): KernelBrowser
    {
        $client = static::createClient();
        $this->loginAs($client, self::TESTUSER);
        $this->resetLimiter($this->user(self::TESTUSER));

        return $client;
    }

    /**
     * @return array<string, string> Dateiname im ZIP → Inhalt
     */
    private function download(KernelBrowser $client): array
    {
        $crawler = $client->request('GET', '/profile/export');
        self::assertResponseIsSuccessful();

        $client->submit($crawler->selectButton('Daten herunterladen')->form());

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');
        self::assertStringContainsString('attachment', (string) $client->getResponse()->headers->get('Content-Disposition'));

        $file = tempnam(sys_get_temp_dir(), 'cm-export-test-');
        file_put_contents($file, $client->getInternalResponse()->getContent());

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file));
        $entries = [];

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($file);

        return $entries;
    }

    /**
     * @return list<list<string>> Zeilen ohne Kopfzeile
     */
    private static function csvRows(string $content): array
    {
        $lines = array_filter(explode("\n", trim(ltrim($content, "\xEF\xBB\xBF"))));
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ';', '"', ''), $lines);
        array_shift($rows);

        return array_values($rows);
    }

    public function testGuestsMustLogIn(): void
    {
        $client = static::createClient();
        $client->request('GET', '/profile/export');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testTheArchiveHoldsExactlyTheUsersOwnData(): void
    {
        $client = $this->loggedInClient();
        $user = $this->user(self::TESTUSER);
        $doctrine = static::getContainer()->get(ManagerRegistry::class);

        $entries = $this->download($client);

        $names = array_keys($entries);
        self::assertSame(['profil.json', 'teilnahmen.csv', 'fotos.csv', 'tracks.csv'], array_slice($names, 0, 4));

        // GPX-Dateien gibt es nur, wenn ein anderer Test der Suite einen echten Track oder eine Route hinterlassen hat.
        $files = array_values(array_filter($names, static fn (string $name): bool => str_contains($name, '/')));

        foreach ($files as $name) {
            self::assertMatchesRegularExpression('#^(tracks|offene-uploads|routen|tourverlaeufe)/\d+\.gpx$#', $name);
            self::assertStringContainsString($name, $entries[dirname($name) . '.csv']);
        }

        self::assertSame([
            'beitraege.csv', 'schaetzungen.csv', 'forum-abos.csv', 'meldungen.csv', 'social-media-profile.csv',
            'offene-uploads.csv', 'api-zugriffe.csv', 'app-schreibzugriffe.csv', 'routen.csv', 'tourverlaeufe.csv',
        ], array_values(array_diff(array_slice($names, 4), $files)));
        self::assertSame(self::TESTUSER, json_decode($entries['profil.json'], true)['email']);
        self::assertCount(count($doctrine->getRepository(Track::class)->findBy(['user' => $user])), self::csvRows($entries['tracks.csv']));
        self::assertCount(count($doctrine->getRepository(Photo::class)->findBy(['user' => $user])), self::csvRows($entries['fotos.csv']));
        self::assertStringNotContainsString('cyclist', $entries['profil.json']);
    }

    public function testHiddenPhotosAreListedWithoutLinks(): void
    {
        $client = $this->loggedInClient();

        $rows = self::csvRows($this->download($client)['fotos.csv']);
        $hidden = array_values(array_filter($rows, static fn (array $row): bool => 'sichtbar' !== $row[5]));
        $visible = array_values(array_filter($rows, static fn (array $row): bool => 'sichtbar' === $row[5]));

        self::assertNotEmpty($visible);
        self::assertStringStartsWith('http', $visible[0][6]);
        self::assertStringContainsString('/download', $visible[0][7]);

        foreach ($hidden as $row) {
            self::assertSame(['', ''], [$row[6], $row[7]]);
        }
    }

    public function testTheFourthExportOfADayIsRefused(): void
    {
        $client = $this->loggedInClient();

        for ($i = 0; $i < 3; ++$i) {
            $this->download($client);
        }

        $crawler = $client->request('GET', '/profile/export');
        $client->submit($crawler->selectButton('Daten herunterladen')->form());

        self::assertResponseRedirects('/profile/export');
        $client->followRedirect();
        self::assertSelectorTextContains('.alert', 'dreimal');
    }

    public function testAPostWithoutTokenExportsNothing(): void
    {
        $client = $this->loggedInClient();
        $client->request('POST', '/profile/export', ['data_export' => ['export' => '']]);

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('text/html', (string) $client->getResponse()->headers->get('Content-Type'));
    }

    public function testTheProfilePageLinksTheExport(): void
    {
        $client = $this->loggedInClient();
        $client->request('GET', '/profile/');

        self::assertSelectorExists('#data-export-link[href="/profile/export"]');
    }
}
