<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Ride;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Der Import über die Strava-API ist abgeschaltet: Stravas API-Bedingungen verbieten,
 * Aktivitäten dauerhaft zu speichern und anderen Nutzern zu zeigen.
 */
class StravaImportDisabledTest extends AbstractControllerTestCase
{
    private function ride(): Ride
    {
        /** @var ManagerRegistry $doctrine */
        $doctrine = static::getContainer()->get('doctrine');

        $ride = $doctrine->getRepository(Ride::class)->findBy([], ['id' => 'ASC'], 1)[0] ?? null;

        self::assertInstanceOf(Ride::class, $ride);

        return $ride;
    }

    public function testTheRideImportRoutesAreGone(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $router = static::getContainer()->get(ObjectRouterInterface::class);
        $ride = $this->ride();

        foreach (['caldera_criticalmass_strava_auth', 'caldera_criticalmass_strava_list', 'caldera_criticalmass_strava_import'] as $route) {
            $client->request('GET', $router->generate($ride, $route));

            self::assertResponseStatusCodeSame(404, $route);
        }
    }

    public function testTheMassImportRoutesAreGone(): void
    {
        self::bootKernel();

        $routes = static::getContainer()->get('router')->getRouteCollection();

        // Die Pfade /trackimport/… fallen jetzt auf /{citySlug}/{rideIdentifier}; geprüft
        // wird daher, dass kein Import-Controller mehr dahinter hängt.
        foreach ($routes as $name => $route) {
            $controller = $route->getDefault('_controller');
            self::assertStringNotContainsString('MassImport', is_string($controller) ? $controller : (string) json_encode($controller), $name);
            self::assertFalse(str_starts_with($route->getPath(), '/trackimport/'), $name);
        }
    }

    public function testTheTracksTabOffersNoStravaImport(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $router = static::getContainer()->get(ObjectRouterInterface::class);
        $ride = $this->ride();

        $client->request('GET', $router->generate($ride));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(sprintf('a[href="%s"]', $router->generate($ride, 'caldera_criticalmass_strava_auth')));
        self::assertSelectorExists(sprintf('a[href="%s"]', static::getContainer()->get('router')->generate('caldera_criticalmass_unified_upload')));
    }
}
