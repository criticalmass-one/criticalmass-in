<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Entity\Promotion;
use App\Entity\Ride;
use Symfony\Component\DomCrawler\Crawler;

final class StatisticAndMapPagesTest extends AbstractV2TestCase
{
    /** Die Karten laden nicht mehr aus /api, das bald ein Token verlangt. */
    public function testMapsDoNotReadFromTheApi(): void
    {
        $crawler = $this->client->request('GET', '/explore');
        $this->assertNewDesign();
        self::assertSame('/map/cities', $crawler->filter('[data-controller="map--explore-map"]')->attr('data-map--explore-map-data-url-value'));
        self::assertCount(0, $crawler->filter('[data-map--explore-map-api-query-value], [data-map--explore-map-api-type-value]'));

        $this->em()->persist((new Promotion())->setSlug('kartenprobe')->setTitle('Kartenprobe')->setQuery('year=2026')->setShowMap(true)
            ->setCreatedAt(new \DateTime())->setUpdatedAt(new \DateTime()));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/promotion/kartenprobe');
        $this->assertNewDesign();
        $map = $crawler->filter('#promotion-map');
        self::assertCount(1, $map);
        self::assertStringNotContainsString('/api', (string) $map->attr('data-map--query-map-data-url-value'));

        $this->client->request('GET', (string) $map->attr('data-map--query-map-data-url-value'));
        self::assertResponseIsSuccessful();
        self::assertNotEmpty(json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testMonthPageIsSortableByValues(): void
    {
        $this->client->request('GET', '/statistic/2026/11');

        $this->assertNewDesign();
        self::assertSelectorExists('table[data-controller="datatable"] tbody tr td.cm-n[data-order]');
    }

    public function testCityStatisticLinksReviewsAndRoutesAndShowsTheMonths(): void
    {
        $crawler = $this->client->request('GET', '/hamburg/statistic');
        $this->assertNewDesign();

        self::assertSelectorExists('#year-review-links a');
        self::assertSelectorExists('#route-overlay-link');
        $cells = $crawler->filter('#month-grid[data-controller="month-grid"] [data-month-grid-target="cell"]');
        self::assertGreaterThan(0, $cells->count());

        $rides = \count($this->em()->getRepository(Ride::class)->findBy(['city' => $this->hamburg(), 'enabled' => true]));
        self::assertSame($rides, array_sum($cells->each(static fn (Crawler $cell): int => (int) $cell->attr('data-value-rides'))));

        $this->client->request('GET', $crawler->filter('#year-review-links a')->first()->attr('href'));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $crawler->filter('#route-overlay-link')->attr('href'));
        self::assertResponseIsSuccessful();
    }

    /** Ohne Treffpunkt (0/0) stammt das Wetter aus dem Golf von Guinea. */
    public function testWeatherFromNullIslandIsNotShown(): void
    {
        $this->client->request('GET', '/hamburg/statistic');
        self::assertStringContainsString('°C', (string) $this->client->getResponse()->getContent());

        $this->em()->createQuery('UPDATE App\Entity\Ride r SET r.latitude = 0, r.longitude = 0 WHERE r.city = :city')
            ->execute(['city' => $this->hamburg()]);
        $this->em()->clear();

        $this->client->request('GET', '/hamburg/statistic');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('°C', (string) $this->client->getResponse()->getContent());
    }

    /** Suchwoerter gehoeren nicht in den Seitentitel, den die Reichweitenmessung uebertraegt. */
    public function testForumSearchTitleDoesNotContainTheTerm(): void
    {
        $this->client->request('GET', '/boards/search?q=Klingelbeutel');

        $this->assertNewDesign();
        self::assertStringNotContainsString('Klingelbeutel', $this->client->getCrawler()->filter('title')->text());
        self::assertSelectorExists('input[name="q"][value="Klingelbeutel"]');
    }

    /** Chart.js misst den Elternkasten; steht dort noch Text, schrumpft das Diagramm auf dessen Hoehe. */
    public function testChartsHaveTheirOwnBoxAndTheirData(): void
    {
        $crawler = $this->client->request('GET', '/statistic');
        $this->assertNewDesign();
        self::assertCount(3, $crawler->filter('[data-controller="statistic-chart"] .cm-chart > canvas:only-child'));
    }

    /** Im Januar waere /statistic/2027/1 eine zweite Adresse fuer dieselbe Seite. */
    public function testMonthLinksUseTwoDigits(): void
    {
        $this->client->request('GET', '/statistic/2026/02');
        $this->assertNewDesign();
        self::assertSelectorExists('.cm-month-nav a[href="/statistic/2026/01"]');
        self::assertSelectorExists('.cm-month-nav a[href="/statistic/2026/03"]');
        self::assertSelectorExists('.cm-tabs a[href="/statistic/' . date('Y/m') . '"]');
    }
}
