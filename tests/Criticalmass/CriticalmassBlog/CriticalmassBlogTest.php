<?php declare(strict_types=1);

namespace Tests\Criticalmass\CriticalmassBlog;

use App\Criticalmass\CriticalmassBlog\CriticalmassBlog;
use PHPUnit\Framework\TestCase;

/**
 * Sicherheitsbericht F33: Der Blog-Feed wurde mit LIBXML_NOENT geparst, und
 * seine Links gingen ungeprueft in den Footer.
 */
final class CriticalmassBlogTest extends TestCase
{
    private string $secretFile;

    protected function setUp(): void
    {
        $this->secretFile = (string) tempnam(sys_get_temp_dir(), 'cm-blog-xxe');
        file_put_contents($this->secretFile, 'GEHEIMNIS-AUS-DER-ENV');
    }

    protected function tearDown(): void
    {
        @unlink($this->secretFile);
    }

    private function item(string $title, string $link): string
    {
        return sprintf('<item><title>%s</title><link>%s</link><pubDate>Mon, 14 Dec 2026 10:00:00 +0000</pubDate></item>', $title, $link);
    }

    public function testExternalEntitiesAreNotExpanded(): void
    {
        $feed = '<?xml version="1.0"?>'
            . '<!DOCTYPE rss [<!ENTITY xxe SYSTEM "file://' . $this->secretFile . '">]>'
            . '<rss version="2.0"><channel>' . $this->item('Titel &xxe;', 'https://criticalmass.blog/a') . '</channel></rss>';

        $articles = (new CriticalmassBlog())->parseFeed($feed);

        // Ohne diese Pruefung waere der Test auch gruen, wenn gar nichts mehr
        // geparst wird.
        self::assertCount(1, $articles);

        foreach ($articles as $article) {
            self::assertStringNotContainsString('GEHEIMNIS', $article->getTitle());
        }
    }

    public function testOnlyHttpLinksAreTaken(): void
    {
        $feed = '<?xml version="1.0"?><rss version="2.0"><channel>'
            . $this->item('Boese', 'javascript:alert(document.domain)')
            . $this->item('Daten', 'data:text/html,x')
            . $this->item('Gut', 'https://criticalmass.blog/2026/12/gut/')
            . '</channel></rss>';

        $articles = (new CriticalmassBlog())->parseFeed($feed);

        self::assertCount(1, $articles);
        self::assertSame('Gut', $articles[0]->getTitle());
        self::assertSame('https://criticalmass.blog/2026/12/gut/', $articles[0]->getPermalink());
    }

    public function testBrokenFeedYieldsNoArticles(): void
    {
        self::assertSame([], (new CriticalmassBlog())->parseFeed('kein xml'));
    }
}
