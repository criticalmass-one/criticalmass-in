<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Ride;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Stichprobe gerenderter Seiten: Wo ein Text aus translations/messages.de.yml
 * kommt, steht der Text auf der Seite und nicht sein Schluessel.
 */
class TranslatedPageChromeTest extends AbstractControllerTestCase
{
    private const array RAW_KEY_PREFIXES = [
        'criticalmass.logoname',
        'criticalmass.navigation',
        'hint_modal.',
        'cycle.event_date.',
        'track_privacy.',
    ];

    public function testFrontpageShowsTranslatedFrameTexts(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSame('Suche', $crawler->filter('input[placeholder="Suche"]')->attr('placeholder'));
        self::assertSelectorTextContains('#footer', 'Api-Dokumentation');
        self::assertStringContainsString('criticalmass.in', $crawler->filter('.navbar-brand')->text());
        $this->assertNoRawKeys((string) $client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        yield 'Städteliste' => ['/citylist'];
        yield 'Stadtseite' => ['/hamburg'];
        yield 'Fotogalerien der Stadt' => ['/hamburg/galleries'];
        yield 'Suche' => ['/search/query?query=Hamburg'];
    }

    #[DataProvider('pages')]
    public function testPageShowsNoRawTranslationKey(string $url): void
    {
        $client = static::createClient();

        $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        $this->assertNoRawKeys((string) $client->getResponse()->getContent());
    }

    public function testCityListSpellsOutTheCycle(): void
    {
        $client = static::createClient();

        $client->request('GET', '/citylist');

        self::assertSelectorTextContains('html', 'am letzten Freitag');
    }

    public function testRidePageShowsHintTextsInsteadOfKeys(): void
    {
        $client = static::createClient();

        $ride = static::getContainer()->get('doctrine')->getManager()->getRepository(Ride::class)
            ->createQueryBuilder('r')
            ->join('r.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :slug')
            ->setParameter('slug', 'hamburg')
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        self::assertInstanceOf(Ride::class, $ride);

        $client->request('GET', sprintf('/hamburg/%s', $ride->getDateTime()->format('Y-m-d')));

        $html = (string) $client->getResponse()->getContent();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Bist du dabei?', $html);
        $this->assertNoRawKeys($html);
    }

    private function assertNoRawKeys(string $html): void
    {
        foreach (self::RAW_KEY_PREFIXES as $prefix) {
            self::assertStringNotContainsString($prefix, $html);
        }
    }
}
