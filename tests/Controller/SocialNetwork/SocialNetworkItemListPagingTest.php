<?php declare(strict_types=1);

namespace Tests\Controller\SocialNetwork;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\FeedItem;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedItemProvider;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedItemProviderInterface;
use App\Design\DesignChoice;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Tests\Controller\AbstractControllerTestCase;

final class SocialNetworkItemListPagingTest extends AbstractControllerTestCase
{
    /** @return iterable<string, array{string}> */
    public static function designs(): iterable
    {
        yield 'v1' => ['v1'];
        yield 'v2' => ['v2'];
    }

    #[DataProvider('designs')]
    public function testTheLastPageHasNoNextLink(string $design): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, $design));
        $items = $this->createStub(FeedItemProviderInterface::class);
        $items->method('getFeedItemsForCity')->willReturn([FeedItem::fromApiResponse([
            'id' => 1, 'uniqueIdentifier' => 'a', 'text' => 'Text', 'dateTime' => '2026-12-01T12:00:00+00:00',
            'createdAt' => '2026-12-01T12:00:00+00:00', 'profile' => ['id' => 1],
        ])]);
        static::getContainer()->set(FeedItemProviderInterface::class, $items);

        foreach ([[FeedItemProvider::MAX_PAGE - 1, 1], [FeedItemProvider::MAX_PAGE, 0]] as [$page, $links]) {
            $crawler = $client->request('GET', '/hamburg/socialnetwork/list-items?page=' . $page);
            self::assertResponseIsSuccessful();
            self::assertCount($links, $crawler->filter(sprintf('a[href$="page=%d"]', $page + 1)));
        }
    }
}
