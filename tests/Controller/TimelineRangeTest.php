<?php declare(strict_types=1);

namespace Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Fund G13: /timeline/{year}/{month} nahm jedes Jahr von 0000 bis 9999 an.
 * Jeder Monat war ein eigener Cache-Eintrag mit eigenen Abfragen, und
 * Monate 13 bis 99 endeten in einem 500er. Dasselbe galt fuer die Statistik.
 */
final class TimelineRangeTest extends AbstractControllerTestCase
{
    /**
     * @return array<string, array{0: string, 1: list<int>}>
     */
    public static function adressen(): array
    {
        return [
            'Monat 13' => ['/timeline/2020/13', [404]],
            'Monat 99' => ['/timeline/2020/99', [404]],
            'Monat 00' => ['/timeline/2020/00', [404]],
            'Jahr 0001' => ['/timeline/0001/01', [404]],
            'Jahr 9999' => ['/timeline/9999/12', [404]],
            'vor Beginn' => ['/timeline/2009/12', [302]],
            'Zukunft' => ['/timeline/2099/12', [302]],
            'Statistik Monat 13' => ['/statistic/2020/13', [404]],
            'Statistik Monat 99' => ['/statistic/2020/99', [404]],
        ];
    }

    /**
     * @param list<int> $erwartet
     */
    #[DataProvider('adressen')]
    public function testOutOfRangeMonthsAreNoNewPages(string $adresse, array $erwartet): void
    {
        $client = static::createClient();
        $client->followRedirects(false);
        $client->request('GET', $adresse);

        // Unbekannte Pfade gehen erst ueber remove_trailing_slash (301), bevor sie im 404 enden.
        for ($spruenge = 0; 301 === $client->getResponse()->getStatusCode() && $spruenge < 5; ++$spruenge) {
            $client->followRedirect();
        }

        $status = $client->getResponse()->getStatusCode();
        self::assertContains($status, $erwartet, sprintf('%s antwortet mit %d.', $adresse, $status));

        if (302 === $status) {
            self::assertStringEndsWith('/timeline', (string) $client->getResponse()->headers->get('Location'));
        }
    }

    public function testAValidPastMonthStillRenders(): void
    {
        $client = static::createClient();
        $client->request('GET', '/timeline/2020/05');

        self::assertResponseIsSuccessful();
    }
}
