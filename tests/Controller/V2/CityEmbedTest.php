<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Entity\City;
use App\Repository\CitySlugRepository;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\DomCrawler\Crawler;

#[TestDox('Neue Ansicht: Terminbild und Widget einbinden')]
class CityEmbedTest extends AbstractV2TestCase
{
    public function testPageOffersTheSnippetsWithAnEscapedTitle(): void
    {
        $city = static::getContainer()->get(CitySlugRepository::class)->findOneBy(['slug' => 'hamburg'])?->getCity();
        self::assertInstanceOf(City::class, $city);
        $city->setTitle('CM" onmouseover="alert(1)');
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/hamburg/einbinden');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorCount(6, 'textarea[data-clipboard-target="source"]');

        foreach (['#embed-banner-html' => 'img', '#embed-widget-html' => 'iframe'] as $field => $tag) {
            $element = (new Crawler($crawler->filter($field)->text(normalizeWhitespace: false)))->filter($tag);

            self::assertCount(1, $element);
            self::assertNull($element->attr('onmouseover'));
        }
    }
}
