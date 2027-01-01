<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Criticalmass\Flash\LinkFlashMessage;
use App\Design\DesignChoice;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

final class LayoutTest extends AbstractV2TestCase
{
    /** @return iterable<string, array{?string}> */
    public static function visitors(): iterable
    {
        yield 'guest' => [null];
        yield 'user' => [self::USER];
        yield 'admin' => [self::ADMIN];
    }

    /** @return list<string> */
    private function hrefs(Crawler $crawler, string $selector): array
    {
        $hrefs = $crawler->filter($selector)->each(static fn (Crawler $link): string => (string) $link->attr('href'));

        return array_values(array_unique(array_filter($hrefs, static fn (string $href): bool => '' !== $href && !str_starts_with($href, '#'))));
    }

    /** Was Menue und Fusszeile der bisherigen Ansicht verlinken, ist auch in der neuen erreichbar. */
    #[DataProvider('visitors')]
    public function testEveryLinkOfTheOldFrameIsReachable(?string $email): void
    {
        if (null !== $email) {
            $this->loginAs($this->client, $email);
        }

        $this->useDesign(DesignChoice::V1);
        $old = $this->hrefs($this->client->request('GET', '/calendar'), '#navigation a[href], #footer a[href]');
        self::assertGreaterThan(20, \count($old));

        $this->useDesign(DesignChoice::V2);
        $crawler = $this->client->request('GET', '/calendar');
        $this->assertNewDesign();
        $new = $this->hrefs($crawler, '.cm-sidenav a[href], .cm-menu a[href], .cm-footer a[href], .cm-topbar a[href]');

        // Die Statistik verlinkt ihre Unterseiten selbst, Blogartikel stehen gekuerzt
        // und die Einfuehrung samt Fragen verlinkt die neue Ansicht nur auf der eigenen Seite.
        $new = [...$new, ...$this->hrefs($this->client->request('GET', '/statistic'), 'main a[href]')];
        $missing = array_filter(array_diff($old, $new, ['/timeline']), static fn (string $href): bool => !preg_match('#^https://criticalmass\.blog/(critical-mass/)?[^/]+/$#', $href));

        self::assertSame([], array_values($missing));
    }

    #[DataProvider('visitors')]
    public function testSwitchBackIsOnTheSideInTheMenuAndInTheFooter(?string $email): void
    {
        if (null !== $email) {
            $this->loginAs($this->client, $email);
        }

        $this->client->request('GET', '/calendar');

        foreach (['.cm-sidenav', '.cm-menu', '.cm-footer'] as $place) {
            self::assertSelectorCount(1, $place . ' form[action="/ansicht"][method="post"] input[name="design"][value="v1"]');
            self::assertSelectorExists($place . ' form[action="/ansicht"] input[name="_token"]');
        }
    }

    public function testKeyboardUsersCanSkipTheNavigation(): void
    {
        $crawler = $this->client->request('GET', '/calendar');
        $this->assertNewDesign();

        $target = (string) $crawler->filter('body a[href]')->first()->attr('href');
        self::assertSame('#inhalt', $target);
        self::assertSelectorCount(1, 'main' . $target . '[tabindex="-1"]');
    }

    #[DataProvider('pagesWithoutAVisibleHeading')]
    public function testEveryPageHasExactlyOneMainHeading(string $url): void
    {
        $this->client->request('GET', $url);
        $this->assertNewDesign();
        self::assertSelectorCount(1, 'h1');
    }

    /** @return iterable<string, array{string}> */
    public static function pagesWithoutAVisibleHeading(): iterable
    {
        yield 'timeline' => ['/'];
        yield 'search' => ['/search/query?query=hamburg'];
    }

    public function testTheActiveCityTabIsMarkedForScreenReaders(): void
    {
        $this->client->request('GET', '/hamburg/list');
        $this->assertNewDesign();
        self::assertSelectorCount(1, '.cm-tabs[data-controller="active-tab"] a.is-active[aria-current="page"]');
        self::assertSelectorTextSame('.cm-tabs a.is-active', 'Touren');
    }

    public function testLogoutIsAPostFormWithToken(): void
    {
        $this->loginAs($this->client, self::USER);
        $crawler = $this->client->request('GET', '/calendar');

        self::assertSelectorNotExists('a[href="/logout"]');
        self::assertSelectorCount(2, 'form[action="/logout"][method="post"] input[name="_csrf_token"]');

        $this->client->submit($crawler->filter('.cm-sidenav form[action="/logout"]')->form());
        self::assertResponseRedirects();
        $this->client->request('GET', '/calendar');
        self::assertSelectorNotExists('.cm-me');
    }

    public function testModerationLinksAreOnlyForAdministrators(): void
    {
        $this->client->request('GET', '/calendar');
        self::assertSelectorNotExists('a[href^="/moderation"]');

        $this->loginAs($this->client, self::USER);
        $this->client->request('GET', '/calendar');
        self::assertSelectorNotExists('a[href^="/moderation"]');

        $this->loginAs($this->client, self::ADMIN);
        $this->client->request('GET', '/calendar');
        self::assertSelectorCount(1, '.cm-sidenav a[href^="/moderation"]');
        self::assertSelectorCount(1, '.cm-menu a[href^="/moderation"]');
    }

    public function testTheAccountMenuHoldsNoSettings(): void
    {
        $this->loginAs($this->client, self::ADMIN);

        $this->useDesign(DesignChoice::V2);
        $crawler = $this->client->request('GET', '/calendar');
        self::assertSame(
            ['Dein Konto', 'Deine Touren', 'Deine Tracks', 'Deine Fotos', 'Moderation', 'Abmelden'],
            $crawler->filter('.cm-me-wrap .dropdown-item')->each(static fn (Crawler $item): string => trim($item->text())),
        );

        $this->useDesign(DesignChoice::V1);
        $crawler = $this->client->request('GET', '/calendar');
        self::assertSame(
            ['Dein Konto', 'Tracks & Fotos hochladen', 'Deine Touren', 'Deine Tracks', 'Deine Fotos', 'Moderation', 'Abmelden'],
            $crawler->filter('#navigation .dropdown-menu:has(form[action="/logout"]) .dropdown-item')->each(static fn (Crawler $item): string => trim($item->text())),
        );
    }

    /** Das Menue fuehrt nur auf die erste Seite, die anderen sind ueber die Reiter erreichbar. */
    #[DataProvider('moderationPages')]
    public function testModerationPagesShareTheirTabs(string $design, string $tabs, string $active, string $url): void
    {
        $this->loginAs($this->client, self::ADMIN);
        $this->useDesign($design);
        $crawler = $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSame(['/moderation/reports', '/moderation/fotos', '/moderation/api-tokens'], $this->hrefs($crawler, $tabs . ' a'));
        self::assertSame($url, $crawler->filter($tabs . ' a.' . $active . '[aria-current="page"]')->attr('href'));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function moderationPages(): iterable
    {
        foreach (['/moderation/reports', '/moderation/fotos', '/moderation/api-tokens'] as $url) {
            yield 'v1 ' . $url => [DesignChoice::V1, '#moderation-tabs', 'active', $url];
            yield 'v2 ' . $url => [DesignChoice::V2, 'main .cm-tabs', 'is-active', $url];
        }
    }

    public function testActivitiesAreOnlyLinkedForAccountsWithTheRole(): void
    {
        $this->loginAs($this->client, self::ADMIN);
        $this->client->request('GET', '/calendar');
        self::assertSelectorNotExists('a[href="/aktivitaeten"]');

        $user = $this->getUser(self::USER);
        $user->setRoles(['ROLE_USER', 'ROLE_ACTIVITIES']);
        $this->em()->flush();
        $this->loginAs($this->client, self::USER);

        $this->client->request('GET', '/calendar');
        self::assertSelectorExists('.cm-sidenav a[href="/aktivitaeten"]');
        self::assertSelectorExists('.cm-menu a[href="/aktivitaeten"]');
    }

    public function testFooterNamesTheDataSources(): void
    {
        $this->client->request('GET', '/calendar');

        self::assertSelectorExists('.cm-footer a[href="https://open-meteo.com/"]');
        self::assertSelectorExists('.cm-footer a[href="https://www.openstreetmap.org/copyright"]');
        self::assertSelectorNotExists('a[href="/content/gdpr"]');
        self::assertSelectorTextNotContains('.cm-footer', 'OpenWeatherMap');
    }

    public function testFlashMessageWithLinkIsShownAsLink(): void
    {
        $twig = static::getContainer()->get('twig');
        $html = $twig->render('Flash/_message.html.twig', ['message' => new LinkFlashMessage('Gespeichert <b>.', '/hamburg', 'Ansehen')]);

        self::assertStringContainsString('Gespeichert &lt;b&gt;.', $html);
        self::assertStringContainsString('<a href="/hamburg" class="alert-link">Ansehen</a>', $html);
        self::assertStringContainsString("include 'Flash/_message.html.twig'", $twig->getLoader()->getSourceContext('v2/Layout/_flashes.html.twig')->getCode());
    }

    public function testFormerPrivacyAddressLeadsToThePrivacyPage(): void
    {
        $this->client->request('GET', '/content/gdpr');

        self::assertResponseRedirects('/content/privacy');
    }
}
