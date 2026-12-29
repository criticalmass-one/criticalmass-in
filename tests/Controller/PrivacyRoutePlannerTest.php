<?php declare(strict_types=1);

namespace Tests\Controller;

class PrivacyRoutePlannerTest extends AbstractControllerTestCase
{
    public function testTheRoutePlannerIsDescribedBelowTheRoutes(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/content/privacy');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h4#routenplaner', 'Routenplaner');

        $sections = $crawler->filter('h3[id], h4[id]')->each(static fn ($heading): string => (string) $heading->attr('id'));
        $position = array_search('routenplaner', $sections, true);

        $this->assertIsInt($position);
        $this->assertSame('routen', $sections[$position - 1]);
        $this->assertSame('teilnahmen', $sections[$position + 1]);

        $page = $crawler->filter('body')->text();

        foreach (['BRouter', 'Photon', 'Schon während du zeichnest', 'criticalmass.route.draft.', 'criticalmass.route.heatmap', 'criticalmass.route.profile'] as $term) {
            $this->assertStringContainsString($term, $page);
        }
    }

    public function testTheSuggestionServiceIsNamedAsARecipient(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/content/privacy');

        $recipients = $crawler->filter('h3#empfaenger')->nextAll()->filter('ul')->first()->text();

        $this->assertStringContainsString('komoot GmbH', $recipients);
    }

    public function testEveryLinkWithinThePageHasATarget(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/content/privacy');

        $targets = $crawler->filter('.container a[href^="#"]')->each(static fn ($link): string => substr((string) $link->attr('href'), 1));

        $this->assertNotEmpty($targets);

        foreach (array_filter($targets) as $target) {
            $this->assertCount(1, $crawler->filter(sprintf('[id="%s"]', $target)), $target);
        }
    }
}
