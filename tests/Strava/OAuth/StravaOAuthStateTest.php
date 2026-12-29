<?php declare(strict_types=1);

namespace Tests\Strava\OAuth;

use App\Controller\Track\StravaController;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Strava\OAuth\StravaOAuthState;
use App\Entity\Ride;
use Doctrine\Persistence\ManagerRegistry;
use Iamstuartwilson\StravaApi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Fund F6, Geschwisterstelle: Der Strava-Track-Import (derzeit per Feature-Schalter
 * aus) tauscht einen Autorisierungscode nur mit dem state dieser Sitzung ein.
 */
final class StravaOAuthStateTest extends TestCase
{
    public function testStateIsValidOnceAndOnlyInItsSession(): void
    {
        $oauthState = new StravaOAuthState();
        $session = $this->session();
        $state = $oauthState->issue($session);

        self::assertSame(64, strlen($state));
        self::assertFalse($oauthState->consume($this->session(), $state), 'fremde Sitzung');
        self::assertTrue($oauthState->consume($session, $state));
        self::assertFalse($oauthState->consume($session, $state), 'nur einmal');
    }

    public function testWrongOrMissingStateIsRejectedAndUsesUpTheIssuedOne(): void
    {
        $oauthState = new StravaOAuthState();
        $session = $this->session();

        self::assertFalse($oauthState->consume($session, null), 'ohne ausgestellten state');
        self::assertFalse($oauthState->consume($session, ''));

        $state = $oauthState->issue($session);
        self::assertFalse($oauthState->consume($session, 'falsch'));
        self::assertFalse($oauthState->consume($session, $state), 'ein Fehlversuch verbraucht den state');

        $oauthState->issue($session);
        self::assertFalse($oauthState->consume($session, ['array']));
    }

    public function testTokenActionWithoutValidStateDoesNotExchangeTheCode(): void
    {
        $controller = $this->controller();
        $session = $this->session();
        (new StravaOAuthState())->issue($session);

        foreach ([[], ['state' => 'vom-angreifer']] as $extra) {
            $request = new Request(['code' => 'code-des-angreifers'] + $extra);
            $request->setSession($session);

            $response = $controller->tokenAction($request, new Ride(), $this->router(), $session, new StravaOAuthState());

            self::assertInstanceOf(RedirectResponse::class, $response);
            self::assertSame('/strava_auth', $response->getTargetUrl());
            self::assertFalse($session->has('strava_token'));
        }
    }

    public function testTokenActionWithOwnStateExchangesTheCode(): void
    {
        $controller = $this->controller();
        $session = $this->session();
        $state = (new StravaOAuthState())->issue($session);

        $request = new Request(['code' => 'eigener-code', 'state' => $state]);
        $request->setSession($session);

        $this->expectExceptionMessage('tokenExchange');
        $controller->tokenAction($request, new Ride(), $this->router(), $session, new StravaOAuthState());
    }

    private function session(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        return $session;
    }

    private function router(): ObjectRouterInterface
    {
        $router = $this->createStub(ObjectRouterInterface::class);
        $router->method('generate')->willReturnCallback(static fn (object $object, ?string $route = null): string => '/'.str_replace('caldera_criticalmass_', '', (string) $route));

        return $router;
    }

    private function controller(): StravaController
    {
        return new class($this->createStub(ManagerRegistry::class), 'id', 'secret') extends StravaController {
            protected function createApi(): StravaApi
            {
                throw new \LogicException('tokenExchange');
            }
        };
    }
}
