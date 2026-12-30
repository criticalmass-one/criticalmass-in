<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;

/**
 * CityCycle::$time ist bereits Ortszeit. Die Suche darf sie nicht noch einmal
 * in die Zeitzone der Stadt umrechnen, sonst steht sie eine Stunde zu spaet da.
 */
class SearchCycleTimeTest extends AbstractControllerTestCase
{
    public function testCityResultShowsTheStoredLocalTime(): void
    {
        $client = static::createClient();

        $city = static::getContainer()->get('doctrine')->getManager()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);

        self::assertInstanceOf(City::class, $city);
        self::assertSame('Europe/Berlin', $city->getTimezone());

        $cycle = $city->getCycles()->first();

        self::assertNotFalse($cycle);

        $time = $cycle->getTime()?->format('H:i');

        self::assertNotNull($time);

        $client->request('GET', '/search/query?query=Hamburg');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('html', sprintf('am letzten Freitag um %s Uhr', $time));
    }
}
