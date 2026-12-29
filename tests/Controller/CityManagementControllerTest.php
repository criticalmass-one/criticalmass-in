<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;
use App\Entity\Region;
use PHPUnit\Framework\Attributes\DataProvider;

class CityManagementControllerTest extends AbstractControllerTestCase
{
    public function testCityEditAccessibleWhenLoggedIn(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', '/hamburg/edit');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testCityEditRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $client->request('GET', '/hamburg/edit');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testCityEditFormContainsCityName(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $crawler = $client->request('GET', '/hamburg/edit');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $this->assertSelectorExists('input[name="city[city]"]');
        $cityField = $crawler->filter('input[name="city[city]"]');
        $this->assertEquals('Hamburg', $cityField->attr('value'));
    }

    public function testCityEditImageFieldHasNoDownloadLink(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        // Ohne Bild baut VichFileType gar keinen Download-Link; erst mit Bild ist die Prüfung aussagekräftig.
        $em = static::getContainer()->get('doctrine')->getManager();
        $city = $em->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        $city->setImageName('hamburg-test.jpg');
        $em->flush();

        try {
            $client->request('GET', '/hamburg/edit');

            $this->assertEquals(200, $client->getResponse()->getStatusCode());
            $this->assertSelectorExists('input[name="city[imageFile][file]"]');
            $this->assertSelectorExists('input[name="city[imageFile][delete]"]');
            $this->assertSelectorNotExists('a[download]');
        } finally {
            $em->clear();
            $city = $em->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
            $city->setImageName(null);
            $em->flush();
        }
    }

    public function testAddRideAccessibleWhenLoggedIn(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', '/hamburg/add-ride');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testAddRideRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $client->request('GET', '/hamburg/add-ride');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testEditCitySubmissionRedirects(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $crawler = $client->request('GET', '/hamburg/edit');

        $form = $crawler->selectButton('Speichern')->form();
        $form['city[punchLine]'] = 'Testpunchline';

        $client->submit($form);

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testEditCityChangesLongDescriptionInDatabase(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $crawler = $client->request('GET', '/hamburg/edit');

        $form = $crawler->selectButton('Speichern')->form();
        $form['city[longDescription]'] = 'Hamburg ist eine wunderschöne Hafenstadt an der Elbe.';

        $client->submit($form);

        $em = static::getContainer()->get('doctrine')->getManager();
        $city = $em->getRepository(City::class)
            ->createQueryBuilder('c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :slug')
            ->setParameter('slug', 'hamburg')
            ->getQuery()
            ->getOneOrNullResult();

        $this->assertNotNull($city);
        $this->assertEquals('Hamburg ist eine wunderschöne Hafenstadt an der Elbe.', $city->getLongDescription());
    }

    public function testEditCityChangesDescriptionInDatabase(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $crawler = $client->request('GET', '/hamburg/edit');

        $form = $crawler->selectButton('Speichern')->form();
        $form['city[description]'] = 'Die schönste Stadt im Norden.';

        $client->submit($form);

        $em = static::getContainer()->get('doctrine')->getManager();
        $city = $em->getRepository(City::class)
            ->createQueryBuilder('c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :slug')
            ->setParameter('slug', 'hamburg')
            ->getQuery()
            ->getOneOrNullResult();

        $this->assertNotNull($city);
        $this->assertEquals('Die schönste Stadt im Norden.', $city->getDescription());
    }

    public function testEditCityChangesPunchLineInDatabase(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $crawler = $client->request('GET', '/hamburg/edit');

        $form = $crawler->selectButton('Speichern')->form();
        $form['city[punchLine]'] = 'Radfahren in Hamburg';

        $client->submit($form);

        $em = static::getContainer()->get('doctrine')->getManager();
        $city = $em->getRepository(City::class)
            ->createQueryBuilder('c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :slug')
            ->setParameter('slug', 'hamburg')
            ->getQuery()
            ->getOneOrNullResult();

        $this->assertNotNull($city);
        $this->assertEquals('Radfahren in Hamburg', $city->getPunchLine());
    }

    public function testEditCityShowsAndChangesTheTimezone(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $em = static::getContainer()->get('doctrine')->getManager();

        try {
            $form = $client->request('GET', '/hamburg/edit')->selectButton('Speichern')->form();
            $this->assertSame('Europe/Berlin', $form['city[timezone]']->getValue());

            $form['city[timezone]'] = 'America/New_York';
            $client->submit($form);
            $this->assertResponseRedirects();

            $em->clear();
            $this->assertSame('America/New_York', $em->getRepository(City::class)->findOneBy(['city' => 'Hamburg'])->getTimezone());
        } finally {
            $em->clear();
            $em->getRepository(City::class)->findOneBy(['city' => 'Hamburg'])->setTimezone('Europe/Berlin');
            $em->flush();
        }
    }

    public function testNewCityHasNoPreselectedTimezoneAndNeedsOne(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $form = $client->request('GET', '/world/europe/germany/bayern/addcity')->selectButton('Speichern')->form();
        $this->assertSame('', $form['city[timezone]']->getValue());

        $form['city[city]'] = 'Ohne Zeitzone';
        $form['city[title]'] = 'Critical Mass Ohne Zeitzone';
        $client->submit($form);

        $this->assertLessThan(500, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('Bitte wähle die Zeitzone der Stadt aus.', (string) $client->getResponse()->getContent());
        $this->assertNull(static::getContainer()->get('doctrine')->getRepository(City::class)->findOneBy(['city' => 'Ohne Zeitzone']));
    }

    /**
     * Ein Land ohne Unterregionen (hier frisch angelegt) nimmt Staedte selbst auf.
     */
    public function testACityCanBeAddedToACountryWithoutRegions(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->getConnection()->beginTransaction();

        try {
            $europe = $em->getRepository(Region::class)->findOneBy(['slug' => 'europe']);
            $em->persist((new Region())->setName('Portugal')->setSlug('portugal')->setParent($europe));
            $em->flush();

            $crawler = $client->request('GET', '/world/europe/portugal');
            $this->assertResponseIsSuccessful();
            $link = $crawler->filter('a[href="/world/europe/portugal/addcity"]');
            $this->assertCount(1, $link);

            $form = $client->click($link->link())->selectButton('Speichern')->form();
            $this->assertStringEndsWith('/world/europe/portugal/addcity', $form->getUri());
            $form['city[city]'] = 'Aveiro';
            $form['city[title]'] = 'Critical Mass Aveiro';
            $form['city[timezone]'] = 'Europe/Lisbon';
            $form['city[latitude]'] = '40.64';
            $form['city[longitude]'] = '-8.65';
            $client->submit($form);
            $this->assertResponseRedirects('/aveiro');

            $em->clear();
            $this->assertSame('portugal', $em->getRepository(City::class)->findOneBy(['city' => 'Aveiro'])?->getRegion()?->getSlug());

            $client->request('GET', '/world/europe/portugal');
            $this->assertStringContainsString('Critical Mass Aveiro', (string) $client->getResponse()->getContent());

            // Bekommt das Land spaeter Regionen, bleibt die Stadt beim Bearbeiten, wo sie ist.
            $portugal = $em->getRepository(Region::class)->findOneBy(['slug' => 'portugal']);
            $em->persist((new Region())->setName('Norte')->setSlug('norte')->setParent($portugal));
            $em->flush();
            $portugalId = (string) $portugal->getId();

            $form = $client->request('GET', '/aveiro/edit')->selectButton('Speichern')->form();
            $this->assertSame($portugalId, $form['city[region]']->getValue());
            $this->assertCount(0, $client->request('GET', '/world/europe/portugal')->filter('a[href$="/addcity"]'));
        } finally {
            $em->getConnection()->rollBack();
        }
    }

    /**
     * Zwei Regionen mit demselben Slug: Der Elternteil in der Adresse entscheidet, sonst
     * landete die Stadt in der aelteren der beiden (oder das Formular antwortete mit 404).
     */
    public function testTheParentInTheAddressDecidesBetweenRegionsWithTheSameSlug(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->getConnection()->beginTransaction();

        try {
            $regions = $em->getRepository(Region::class);
            $europe = $regions->findOneBy(['slug' => 'europe']);
            $germany = $regions->findOneBy(['slug' => 'germany']);
            $em->persist((new Region())->setName('Georgia im Land')->setSlug('georgia')->setParent($germany));
            $em->flush();
            $country = (new Region())->setName('Georgia als Land')->setSlug('georgia')->setParent($europe);
            $em->persist($country);
            $em->flush();
            $countryId = (string) $country->getId();
            $em->clear();

            $crawler = $client->request('GET', '/world/europe/georgia');
            $this->assertStringContainsString('Georgia als Land', $crawler->filter('h1')->text());

            $form = $client->click($crawler->filter('a[href="/world/europe/georgia/addcity"]')->link())->selectButton('Speichern')->form();
            $this->assertSame($countryId, $form['city[region]']->getValue());

            $em->clear();
            $crawler = $client->request('GET', '/world/europe/germany/georgia');
            $this->assertStringContainsString('Georgia im Land', $crawler->filter('h1')->text());

            // Ein falscher Elternteil fuehrte schon bisher zur Region und tut es weiter.
            $client->request('GET', '/world/europe/france/bayern');
            $this->assertResponseIsSuccessful();
        } finally {
            $em->getConnection()->rollBack();
        }
    }

    #[DataProvider('pathsWithoutRegion')]
    public function testAddingACityWithoutAUsableRegionIsNotFound(string $path): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', $path);

        $this->assertResponseStatusCodeSame(404);
    }

    /** @return iterable<string, array{string}> */
    public static function pathsWithoutRegion(): iterable
    {
        yield 'unbekannte Region' => ['/world/europe/germany/gibt-es-nicht/addcity'];
        yield 'unbekanntes Land' => ['/world/europe/gibt-es-nicht/addcity'];
        yield 'Land mit Regionen' => ['/world/europe/germany/addcity'];
        yield 'Kontinent an dritter Stelle' => ['/world/x/y/europe/addcity'];
        yield 'Welt' => ['/world/world/addcity'];
        // Ziffern gehen nie an Nominatim, der Test bleibt also offline.
        yield 'unbekannter Ort' => ['/ort12345/add'];
    }

    public function testRegionPageStillLinksToTheFormOfAState(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $crawler = $client->request('GET', '/world/europe/germany/bayern');
        $this->assertCount(1, $crawler->filter('a[href="/world/europe/germany/bayern/addcity"]'));
        $this->assertCount(0, $client->request('GET', '/world/europe/germany')->filter('a[href$="/addcity"]'));
    }
}
