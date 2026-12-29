<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Entity\Track;
use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Tests\Controller\AbstractControllerTestCase;

class TrackPrivacyTest extends AbstractControllerTestCase
{
    use NewDesignByDefault;

    private const string USER = 'testuser@criticalmass.in';

    /** @return iterable<string, array{string}> */
    public static function privatePages(): iterable
    {
        foreach ([
            '/track/list', '/track/view/%d', '/track/range/%d', '/track/time/%d', '/profile/heatmap',
            '/aktivitaeten', '/aktivitaeten/kalender/2026', '/aktivitaeten/kalender/2026/11', '/aktivitaeten/leistung',
            '/aktivitaeten/heatmap', '/aktivitaeten/routen', '/aktivitaeten/routen/import', '/aktivitaeten/routen/neu',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('privatePages')]
    public function testPrivatePagesUseTheNewDesignWithoutAnalytics(string $path): void
    {
        $client = static::createClient();
        $url = sprintf($path, $this->track()->getId());

        $client->request('GET', $url);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        try {
            $this->loginWithActivities($client);
            $crawler = $client->request('GET', $url);

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('body.cm-v2');
            self::assertCount(0, $crawler->filter('script[src*="matomo"]'));
        } finally {
            $this->setActivityRole(false);
        }
    }

    public function testThePublicPageStillCarriesAnalytics(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/calendar');

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('script[src*="matomo"]')->count());
    }

    public function testTheTrackListDeletesByPostWithToken(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);
        $track = $this->track();
        $url = sprintf('/track/%d/delete', $track->getId());

        $link = $client->request('GET', '/track/list')->filter(sprintf('a[href="%s"]', $url));
        self::assertSelectorExists('body.cm-v2');
        self::assertCount(1, $link);

        $client->request('POST', $url, ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', $url, ['_token' => $link->attr('data-delete-modal-token-value')]);

        try {
            self::assertResponseRedirects('/track/list');
        } finally {
            static::getContainer()->get('doctrine')->getConnection()
                ->executeStatement('UPDATE track SET deleted = false WHERE id = ?', [$track->getId()]);
        }
    }

    public function testTheUploadPageShowsThePrivacyHint(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);
        $client->request('GET', sprintf('%s/addtrack', $this->ridePath()));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2 [data-track-privacy-hint] a[href="/track/list"]');
        self::assertSelectorExists('input[type="file"][accept=".gpx,.fit,.tcx,.gz"]');
    }

    public function testTheHeatmapOffersItsFiltersAndTheListLinksIt(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);

        $client->request('GET', '/track/list');
        self::assertSelectorExists('a[href="/profile/heatmap"]');

        $client->request('GET', '/profile/heatmap');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertSelectorExists('.user-heatmap__filter .cm-crumb a[href="/track/list"]');

        foreach (['select[name="year"]', 'select[name="city"]', 'input[name="from"]', 'input[name="until"]'] as $field) {
            self::assertSelectorExists($field);
        }
    }

    private function track(): Track
    {
        $track = static::getContainer()->get('doctrine')->getRepository(Track::class)->createQueryBuilder('t')
            ->join('t.user', 'u')
            ->where('u.email = :email')
            ->andWhere('t.deleted = false')
            ->andWhere('t.enabled = true')
            ->andWhere('t.ride IS NOT NULL')
            ->andWhere('SIZE(t.trackPolylines) > 0')
            ->setParameter('email', self::USER)
            ->orderBy('t.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        self::assertInstanceOf(Track::class, $track);

        return $track;
    }

    private function ridePath(): string
    {
        $ride = $this->track()->getRide();
        self::assertNotNull($ride);

        return sprintf('/%s/%s', $ride->getCity()?->getMainSlugString(), $ride->getDateTime()->format('Y-m-d'));
    }

    private function loginWithActivities(KernelBrowser $client): void
    {
        $this->setActivityRole(true);
        $this->loginAs($client, self::USER);
    }

    private function setActivityRole(bool $granted): void
    {
        $manager = static::getContainer()->get('doctrine')->getManager();
        $user = $manager->getRepository(User::class)->findOneBy(['email' => self::USER]);
        self::assertInstanceOf(User::class, $user);

        $roles = array_diff($user->getRoles(), ['ROLE_ACTIVITIES']);
        $user->setRoles(array_values($granted ? [...$roles, 'ROLE_ACTIVITIES'] : $roles));
        $manager->flush();
    }
}
