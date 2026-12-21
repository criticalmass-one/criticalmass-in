<?php declare(strict_types=1);

namespace Tests\Twig;

use App\Criticalmass\SeoPage\PageMetadata;
use App\Twig\Extension\PageMetadataTwigExtension;
use PHPUnit\Framework\TestCase;

final class PageMetadataTwigExtensionTest extends TestCase
{
    public function testCanonicalLinkCannotLeaveItsAttribute(): void
    {
        $page = new PageMetadata();
        $page->setLinkCanonical('https://criticalmass.in/x"><script>alert(1)</script>');

        $html = (new PageMetadataTwigExtension($page))->linkCanonical();

        self::assertStringNotContainsString('<script>', $html);
        self::assertSame("<link rel=\"canonical\" href=\"https://criticalmass.in/x&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;\"/>\n", $html);
    }

    public function testOrdinaryCanonicalLinkIsUnchanged(): void
    {
        $page = new PageMetadata();
        $page->setLinkCanonical('https://criticalmass.in/hamburg');

        self::assertSame("<link rel=\"canonical\" href=\"https://criticalmass.in/hamburg\"/>\n", (new PageMetadataTwigExtension($page))->linkCanonical());
    }
}
