<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Design\DesignChoice;
use App\Entity\Ride;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Den Import über die Strava-API gibt es nicht mehr: Stravas API-Bedingungen verbieten,
 * Aktivitäten dauerhaft zu speichern und anderen Nutzern zu zeigen. Die Anmeldung mit
 * Strava bleibt.
 */
class StravaImportRemovedTest extends AbstractControllerTestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['FEATURE_DESIGN_V2']);

        parent::tearDown();
    }

    private function ride(): Ride
    {
        /** @var ManagerRegistry $doctrine */
        $doctrine = static::getContainer()->get('doctrine');

        $ride = $doctrine->getRepository(Ride::class)->findBy([], ['id' => 'ASC'], 1)[0] ?? null;

        self::assertInstanceOf(Ride::class, $ride);

        return $ride;
    }

    public function testTheRideImportPathsAreGone(): void
    {
        $client = static::createClient();
        // Unbekannte Adressen bekommen erst einen Schrägstrich angehängt, dann den 404.
        $client->followRedirects();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $rideUrl = static::getContainer()->get(ObjectRouterInterface::class)->generate($this->ride());

        foreach (['stravaauth', 'stravatoken', 'stravalist', 'stravaimport'] as $page) {
            $client->request('GET', $rideUrl . '/' . $page);

            self::assertResponseStatusCodeSame(404, $page);
        }
    }

    public function testNoRouteLeadsToAnImport(): void
    {
        self::bootKernel();

        $stravaRoutes = [];

        // Die Pfade /trackimport/… fallen jetzt auf /{citySlug}/{rideIdentifier}; geprüft
        // wird daher, dass kein Import-Controller mehr dahinter hängt.
        foreach (static::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            $controller = $route->getDefault('_controller');
            self::assertStringNotContainsString('MassImport', is_string($controller) ? $controller : (string) json_encode($controller), $name);
            self::assertFalse(str_starts_with($route->getPath(), '/trackimport/'), $name);

            if (false !== stripos($name . $route->getPath(), 'strava')) {
                $stravaRoutes[$name] = $route->getPath();
            }
        }

        self::assertSame(['strava_login' => '/login/check-strava'], $stravaRoutes, 'Nur der Rückweg der Anmeldung bleibt.');
    }

    /** @return iterable<string, array{string}> */
    public static function designs(): iterable
    {
        yield 'bisherige Ansicht' => [DesignChoice::V1];
        yield 'neue Ansicht' => [DesignChoice::V2];
    }

    #[DataProvider('designs')]
    public function testTheTracksTabOffersOnlyFileUploads(string $design): void
    {
        $_ENV['FEATURE_DESIGN_V2'] = 'true';

        $client = static::createClient();
        $client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, $design));
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', static::getContainer()->get(ObjectRouterInterface::class)->generate($this->ride()));

        self::assertResponseIsSuccessful();
        DesignChoice::V2 === $design ? self::assertSelectorExists('body.cm-v2') : self::assertSelectorNotExists('body.cm-v2');
        self::assertStringNotContainsStringIgnoringCase('strava', $client->getCrawler()->filter('#tracks')->html());
        self::assertSelectorExists(sprintf('#tracks a[href="%s"]', static::getContainer()->get('router')->generate('caldera_criticalmass_unified_upload')));
    }

    #[DataProvider('designs')]
    public function testTheLoginPageShowsStravasOwnButton(string $design): void
    {
        $_ENV['FEATURE_DESIGN_V2'] = 'true';

        $client = static::createClient();
        $client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, $design));
        $crawler = $client->request('GET', '/login');

        self::assertResponseIsSuccessful();

        $button = $crawler->filter(DesignChoice::V2 === $design ? 'body.cm-v2 a.cm-strava-connect' : 'a.strava-connect');
        self::assertCount(1, $button);
        self::assertSame('Connect with Strava', trim($button->text()));
        self::assertStringEndsWith('/connect/strava', (string) $button->attr('href'));
        self::assertCount(0, $crawler->filter('.fa-strava, [href="#l-strava"]'), 'Kein nachgezeichnetes Logo.');
    }
}
