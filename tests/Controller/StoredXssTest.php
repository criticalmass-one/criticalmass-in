<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\Dto\FeedItem;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedItemProviderInterface;
use App\Criticalmass\Timeline\Item\SocialNetworkFeedItemItem;
use App\Entity\City;
use App\Entity\Ride;
use App\Repository\RideRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * Regressionstests zu den XSS-Funden F7, F8 und F32 des Sicherheitsberichts vom
 * 21.12.2026. Stadtname und -titel kann jedes Konto aendern; Feed-Permalinks
 * kommen aus fremden RSS-Feeds.
 */
final class StoredXssTest extends AbstractControllerTestCase
{
    private const string NAME_PAYLOAD = '<img src=x onerror=alert(1)>';
    private const string TITLE_PAYLOAD = 'CM" onmouseover="alert(1)';

    private ?string $originalName = null;
    private ?string $originalTitle = null;

    protected function tearDown(): void
    {
        // Die Testdatenbank wird nicht zurueckgesetzt -- Hamburg wieder herstellen.
        if (null !== $this->originalName) {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            $city = $em->getRepository(City::class)->findOneBy(['city' => self::NAME_PAYLOAD]);

            if ($city instanceof City) {
                $city->setCity($this->originalName)->setTitle($this->originalTitle);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    private function poisonHamburg(): City
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $city = $em->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        $this->originalName = $city->getCity();
        $this->originalTitle = $city->getTitle();

        $city->setCity(self::NAME_PAYLOAD)->setTitle(self::TITLE_PAYLOAD);
        $em->flush();

        return $city;
    }

    /**
     * Der Hinweis-Dialog liest data-modal-hint-text ueber dataset (also dekodiert)
     * und gibt ihn als HTML aus. Dekodiert darf darin kein Element aus dem
     * Stadtnamen stehen.
     */
    private function assertHintTextsAreInert(Crawler $crawler): void
    {
        $hints = $crawler->filter('[data-controller="hint-modal"]');
        self::assertGreaterThan(0, $hints->count(), 'Die Seite zeigt Gaesten keinen Hinweis-Dialog.');

        $sawCity = false;

        $hints->each(function (Crawler $hint) use (&$sawCity): void {
            $text = (string) $hint->attr('data-modal-hint-text');

            self::assertStringNotContainsString('<img', $text);

            if (str_contains($text, '&lt;img src=x onerror=alert(1)&gt;')) {
                $sawCity = true;
            }
        });

        self::assertTrue($sawCity, 'Der Stadtname sollte maskiert im Hinweistext stehen.');
    }

    public function testCityPageHintEscapesTheCityName(): void
    {
        $client = static::createClient();
        $this->poisonHamburg();

        $crawler = $client->request('GET', '/hamburg');

        self::assertResponseIsSuccessful();
        $this->assertHintTextsAreInert($crawler);
    }

    public function testRidePageHintsEscapeTheCityName(): void
    {
        $client = static::createClient();
        $city = $this->poisonHamburg();

        $ride = static::getContainer()->get(RideRepository::class)->findOneBy(['city' => $city]);
        self::assertInstanceOf(Ride::class, $ride);
        $url = static::getContainer()->get(ObjectRouterInterface::class)->generate($ride);

        $crawler = $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        $this->assertHintTextsAreInert($crawler);
    }

    public function testEmbedSnippetsEscapeTheCityTitle(): void
    {
        $client = static::createClient();
        $this->poisonHamburg();

        $crawler = $client->request('GET', '/hamburg/einbinden');
        self::assertResponseIsSuccessful();

        // textarea-Inhalt = das, was kopiert und auf fremden Seiten eingefuegt wird.
        $bannerHtml = $crawler->filter('#embed-banner-html')->text(normalizeWhitespace: false);
        $widgetHtml = $crawler->filter('#embed-widget-html')->text(normalizeWhitespace: false);

        foreach ([$bannerHtml, $widgetHtml] as $snippet) {
            self::assertStringNotContainsString('" onmouseover="', $snippet);
            self::assertStringContainsString('CM&quot; onmouseover=&quot;alert(1)', $snippet);

            // Als HTML geparst bleibt der Titel ein einziges Attribut.
            $element = (new Crawler($snippet))->filter('img, iframe');
            self::assertSame(1, $element->count());
            self::assertNull($element->attr('onmouseover'));
        }
    }

    private function feedItem(?string $permalink): FeedItem
    {
        // Am DTO-Filter vorbei: Auch ein alter Cache-Eintrag darf im Template nicht
        // zum javascript:-Link werden.
        return new FeedItem(
            id: 1,
            uniqueIdentifier: 'xss',
            permalink: $permalink,
            title: 'Beitragstitel',
            text: 'Beitragstext',
            dateTime: new \DateTimeImmutable('-1 hour'),
            hidden: false,
            deleted: false,
            createdAt: new \DateTimeImmutable('-1 hour'),
            profileId: 1,
        );
    }

    public function testCityFeedListDoesNotLinkScriptPermalinks(): void
    {
        $client = static::createClient();

        $items = [$this->feedItem('javascript:alert(document.cookie)'), $this->feedItem('https://example.org/beitrag')];

        $provider = new class($items) implements FeedItemProviderInterface {
            /** @param FeedItem[] $items */
            public function __construct(private readonly array $items)
            {
            }

            public function getFeedItemsForCity(City $city, int $page = 1, bool $refresh = false): array
            {
                return $this->items;
            }

            public function getTimelineItems(?\DateTimeInterface $since = null, ?\DateTimeInterface $until = null, ?int $limit = null, bool $refresh = false): array
            {
                return $this->items;
            }
        };

        static::getContainer()->set(FeedItemProviderInterface::class, $provider);

        $crawler = $client->request('GET', '/hamburg/socialnetwork/list-items');
        self::assertResponseIsSuccessful();

        $hrefs = $crawler->filter('a[href]')->each(static fn (Crawler $a): string => (string) $a->attr('href'));

        foreach ($hrefs as $href) {
            self::assertStringStartsNotWith('javascript:', strtolower(trim($href)));
        }

        self::assertContains('https://example.org/beitrag', $hrefs);
    }

    public function testTimelineFeedItemDoesNotLinkScriptPermalinks(): void
    {
        static::bootKernel();
        $twig = static::getContainer()->get(Environment::class);

        $render = function (?string $permalink) use ($twig): string {
            $item = (new SocialNetworkFeedItemItem())->setFeedItem($this->feedItem($permalink));

            return $twig->render('Timeline/Items/socialNetworkFeed.html.twig', ['item' => $item]);
        };

        $html = $render('javascript:alert(document.cookie)');
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('Beitragstitel', $html);

        $html = $render('https://example.org/beitrag');
        self::assertStringContainsString('href="https://example.org/beitrag"', $html);
    }
}
