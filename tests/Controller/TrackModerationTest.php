<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Track;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/** Was die Administration an Tracks ausblendet, blendet nur sie wieder ein. */
final class TrackModerationTest extends WebTestCase
{
    private const string ADMIN = 'admin@criticalmass.in';

    private KernelBrowser $client;
    private int $trackId;
    private string $cityListUrl;
    private User $owner;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em()->getConnection()->beginTransaction();

        $track = $this->em()->getRepository(Track::class)->createQueryBuilder('t')
            ->join('t.user', 'u')
            ->where('u.email <> :admin')
            ->andWhere('t.ride IS NOT NULL')
            ->andWhere('t.deleted = false')
            ->andWhere('t.enabled = true')
            ->andWhere('SIZE(t.trackPolylines) > 0')
            ->setParameter('admin', self::ADMIN)
            ->orderBy('t.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        self::assertInstanceOf(Track::class, $track, 'Fixtures enthalten keinen Track.');
        self::assertInstanceOf(User::class, $track->getUser());
        $this->trackId = (int) $track->getId();
        $this->owner = $track->getUser();
        $this->cityListUrl = sprintf('/%s/tracks', $track->getRide()?->getCity()?->getMainSlugString());

        // Die Tracklisten blaettern; uebrig bleibt nur dieser Track.
        $this->em()->getConnection()->executeStatement('UPDATE track SET deleted = true WHERE id <> ?', [$this->trackId]);
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    #[DataProvider('designs')]
    public function testTheOwnerCannotShowATrackHiddenByTheAdministration(string $design): void
    {
        $this->client->getCookieJar()->set(new Cookie('cm_design', $design));
        $this->client->loginUser($this->owner, 'user');
        $token = $this->ownToken();

        $this->client->loginUser($this->admin(), 'user');
        $this->client->request('POST', $this->url(), ['_token' => (string) $this->toggleInCityList()->first()->attr('value')]);
        self::assertResponseRedirects();
        self::assertSame([false, true], $this->state());

        $this->client->loginUser($this->owner, 'user');
        $this->em()->clear();
        $crawler = $this->client->request('GET', '/track/list');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(sprintf('/track/%d/delete', $this->trackId), (string) $this->client->getResponse()->getContent(), 'Der Track steht weiter in der eigenen Liste.');
        self::assertCount(0, $crawler->filter(sprintf('form[action="%s"]', $this->url())));

        $this->client->request('POST', $this->url(), ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([false, true], $this->state());

        self::assertCount(0, $this->toggleInCityList(), 'Oeffentlich steht der Track nicht mehr in der Liste der Stadt.');

        $this->client->loginUser($this->admin(), 'user');
        $token = (string) $this->toggleInCityList()->first()->attr('value');
        $this->client->request('POST', $this->url(), ['_token' => $token]);
        self::assertResponseRedirects();
        self::assertSame([true, false], $this->state(), 'Die Administration hebt ihre Entscheidung auf.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function designs(): iterable
    {
        yield 'alt' => ['v1'];
        yield 'neu' => ['v2'];
    }

    public function testTheOwnerShowsATrackTheyHidThemselves(): void
    {
        $this->client->loginUser($this->owner, 'user');

        $this->client->request('POST', $this->url(), ['_token' => $this->ownToken()]);
        self::assertSame([false, false], $this->state());

        $this->client->loginUser($this->admin(), 'user');
        self::assertCount(0, $this->toggleInCityList(), 'Was das Konto ausblendet, bietet die Liste niemandem an.');
        $this->client->loginUser($this->owner, 'user');

        $this->client->request('POST', $this->url(), ['_token' => $this->ownToken()]);
        self::assertSame([true, false], $this->state());
    }

    private function url(): string
    {
        return sprintf('/track/%d/toggle', $this->trackId);
    }

    private function ownToken(): string
    {
        $field = $this->client->request('GET', '/track/list')->filter(sprintf('form[action="%s"] input[name="_token"]', $this->url()));
        self::assertGreaterThan(0, $field->count());

        return (string) $field->first()->attr('value');
    }

    private function toggleInCityList(): Crawler
    {
        return $this->client->request('GET', $this->cityListUrl)->filter(sprintf('form[action="%s"] input[name="_token"]', $this->url()));
    }

    private function admin(): User
    {
        $admin = $this->em()->getRepository(User::class)->findOneBy(['email' => self::ADMIN]);
        self::assertInstanceOf(User::class, $admin);

        return $admin;
    }

    /**
     * @return array{bool, bool}
     */
    private function state(): array
    {
        $row = $this->em()->getConnection()->fetchAssociative('SELECT enabled, hidden_by_moderation FROM track WHERE id = ?', [$this->trackId]);
        self::assertIsArray($row);

        return [(bool) $row['enabled'], (bool) $row['hidden_by_moderation']];
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get('doctrine')->getManager();
    }
}
