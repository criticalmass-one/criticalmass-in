<?php declare(strict_types=1);

namespace Tests\Controller\Api\CycleApi;

use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Tests\Controller\Api\AbstractApiControllerTestCase;

/**
 * Fund F28: GET /api/cycles ist anonym. Frueher lud die Ausgabe ueber
 * City::getCurrentRide() alle Touren jeder Stadt nach; die Gruppen (F3) haben
 * das abgestellt. Hier wird festgehalten, dass die Liste mit einer festen Zahl
 * von Abfragen auskommt, egal wie viele Staedte einen Zyklus haben — und dass
 * der ride-generator weiter bekommt, was er liest.
 */
class CycleApiLoadTest extends AbstractApiControllerTestCase
{
    public function testTheListNeedsAFixedNumberOfQueries(): void
    {
        $this->client->disableReboot();
        $this->client->request('GET', '/api/cycles', ['validNow' => 'true']);

        /** @var DebugDataHolder $queries */
        $queries = static::getContainer()->get('doctrine.debug_data_holder');
        $queries->reset();

        $this->client->request('GET', '/api/cycles', ['validNow' => 'true']);

        self::assertResponseIsSuccessful();

        $cycles = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($cycles);
        self::assertGreaterThan(2, \count(array_unique(array_map(static fn (array $cycle): int => $cycle['city']['id'], $cycles))), 'Fixtures brauchen mehrere Staedte mit Zyklus.');

        $statements = array_merge(...array_values($queries->getData()));
        $sql = implode("\n", array_map(static fn (array $query): string => (string) $query['sql'], $statements));

        self::assertStringNotContainsStringIgnoringCase('FROM ride ', $sql, 'Die Zyklenliste darf keine Touren laden.');
        // Eine Abfrage fuer die Zyklen samt Stadt und Slugs, eine vom Value-Resolver;
        // das Zugriffsprotokoll schreibt, liest aber nicht.
        $selects = array_filter($statements, static fn (array $query): bool => str_starts_with(ltrim((string) $query['sql']), 'SELECT'));
        self::assertLessThanOrEqual(2, \count($selects), $sql);
    }

    public function testTheRideGeneratorStillGetsTheCityAndItsSlug(): void
    {
        // So fragt ride-generator/src/CycleFetcher/CycleFetcher.php.
        $this->client->request('GET', '/api/cycles?' . http_build_query(['validNow' => true, 'citySlug' => 'hamburg']));

        self::assertResponseIsSuccessful();

        $cycles = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertNotEmpty($cycles);
        self::assertSame('hamburg', $cycles[0]['city']['main_slug']['slug'] ?? $cycles[0]['city']['slugs'][0]['slug'] ?? null);
        self::assertArrayHasKey('day_of_week', $cycles[0]);
    }

    public function testAMalformedDateIsABadRequest(): void
    {
        $this->client->request('GET', '/api/cycles', ['validFrom' => 'nonsense']);

        self::assertResponseStatusCodeSame(400);
    }
}
