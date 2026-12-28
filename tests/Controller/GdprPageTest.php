<?php declare(strict_types=1);

namespace Tests\Controller;

class GdprPageTest extends AbstractControllerTestCase
{
    public function testEveryEntryOfTheContentsLeadsToASection(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/content/gdpr');

        $this->assertResponseIsSuccessful();

        $targets = $crawler->filter('nav.nav-pills a.nav-link')->each(static fn ($link): string => (string) $link->attr('href'));

        $this->assertNotEmpty($targets);

        foreach ($targets as $target) {
            $this->assertStringStartsWith('#', $target);
            $this->assertCount(1, $crawler->filter(sprintf('h3[id="%s"]', substr($target, 1))), $target);
        }

        $sections = $crawler->filter('h3[id]')->each(static fn ($heading): string => '#' . $heading->attr('id'));

        $this->assertSame($sections, $targets);
    }

    public function testTheRoutePlannerHasItsOwnSection(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/content/gdpr');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h3#routenplaner', 'Routenplaner');
        $this->assertSelectorExists('nav a.nav-link[href="#routenplaner"]');

        // Eigener Abschnitt: nach „Routen“, vor „Städte, Touren und Zubringertouren“, nicht in „Landkarten“.
        $sections = $crawler->filter('h3[id]')->each(static fn ($heading): string => (string) $heading->attr('id'));
        $position = array_search('routenplaner', $sections, true);

        $this->assertIsInt($position);
        $this->assertSame('routen', $sections[$position - 1]);
        $this->assertSame('staedte-touren-zubringertouren', $sections[$position + 1]);

        $page = $crawler->filter('.col-md-8')->text();

        foreach (['Photon', 'photon.komoot.io', 'Nominatim', 'maps.jetzt', 'BRouter', 'criticalmass.route.draft.', 'criticalmass.route.heatmap', 'criticalmass.route.profile'] as $term) {
            $this->assertStringContainsString($term, $page);
        }

        // Die Punkte gehen schon beim Zeichnen an den Server: Der Entwurf im Browser ist keine Zusage über die Route.
        $this->assertStringNotContainsString('verlässt deinen Browser erst', $page);
        $this->assertStringContainsString('Schon während du zeichnest', $page);
    }
}
