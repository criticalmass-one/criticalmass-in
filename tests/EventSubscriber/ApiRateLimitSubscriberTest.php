<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\Entity\ApiToken;
use App\Entity\User;
use App\EventSubscriber\ApiRateLimitSubscriber;
use App\Security\ApiToken\ApiTokenAuthenticator;
use App\Security\ApiToken\ApiTokenRequestMatcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Echte RateLimiterFactory (final) mit In-Memory-Storage, limit 1: durch
 * gezieltes Vor-Erschöpfen des IP-Buckets lässt sich sowohl die Drosselung als
 * auch das Überspringen (Reads / Nicht-API) ohne Mocking nachweisen.
 */
final class ApiRateLimitSubscriberTest extends TestCase
{
    private const CLIENT_IP = '127.0.0.1';

    private function factory(): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => 'api_write_test', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'],
            new InMemoryStorage(),
        );
    }

    private function event(string $method, string $path): RequestEvent
    {
        return new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create($path, $method),
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    private function eventMitToken(string $method, string $path, string $token): RequestEvent
    {
        $request = Request::create($path, $method);
        $request->headers->set(ApiRateLimitSubscriber::TOKEN_HEADER, $token);

        return new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    public function testThrottlesApiWriteWhenLimitExceeded(): void
    {
        $factory = $this->factory();
        // Bucket der Client-IP vorab erschöpfen.
        $factory->create(self::CLIENT_IP)->consume();

        $this->expectException(TooManyRequestsHttpException::class);
        (new ApiRateLimitSubscriber($factory, $this->factory()))->onKernelRequest($this->event('POST', '/api/estimate'));
    }

    public function testAllowsApiWriteWithinLimit(): void
    {
        (new ApiRateLimitSubscriber($this->factory(), $this->factory()))->onKernelRequest($this->event('POST', '/api/estimate'));
        $this->addToAssertionCount(1);
    }

    public function testIgnoresApiReadRequests(): void
    {
        $factory = $this->factory();
        $factory->create(self::CLIENT_IP)->consume();

        // Bucket ist erschöpft — würde der Subscriber Reads verarbeiten, gäbe es 429.
        (new ApiRateLimitSubscriber($factory, $this->factory()))->onKernelRequest($this->event('GET', '/api/ride'));
        $this->addToAssertionCount(1);
    }

    public function testIgnoresNonApiPaths(): void
    {
        $factory = $this->factory();
        $factory->create(self::CLIENT_IP)->consume();

        (new ApiRateLimitSubscriber($factory, $this->factory()))->onKernelRequest($this->event('POST', '/login'));
        $this->addToAssertionCount(1);
    }

    /**
     * Der Kern der Sache: Wer sich ausweist, faellt nicht unter die Bremse
     * fuer alle anderen — auch dann nicht, wenn deren Eimer laengst leer ist.
     */
    public function testOurOwnServiceGetsItsOwnAllowance(): void
    {
        $fuerAlle = $this->factory();
        $fuerUns = $this->factory();
        $fuerAlle->create(self::CLIENT_IP)->consume();

        $subscriber = new ApiRateLimitSubscriber($fuerAlle, $fuerUns, 'geheim');
        $subscriber->onKernelRequest($this->eventMitToken('POST', '/api/estimate', 'geheim'));

        $this->addToAssertionCount(1);
    }

    public function testAWrongTokenFallsBackToTheOrdinaryLimit(): void
    {
        $fuerAlle = $this->factory();
        $fuerAlle->create(self::CLIENT_IP)->consume();

        $subscriber = new ApiRateLimitSubscriber($fuerAlle, $this->factory(), 'geheim');

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onKernelRequest($this->eventMitToken('POST', '/api/estimate', 'falsch'));
    }

    /**
     * Ohne konfiguriertes Token ist niemand vertrauenswuerdig. Sonst wuerde
     * eine vergessene Konfiguration jeden Absender durchwinken, der die
     * Kopfzeile weglaesst.
     */
    public function testWithoutAConfiguredTokenNobodyIsTrusted(): void
    {
        $fuerAlle = $this->factory();
        $fuerAlle->create(self::CLIENT_IP)->consume();

        $subscriber = new ApiRateLimitSubscriber($fuerAlle, $this->factory(), '');

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onKernelRequest($this->event('POST', '/api/estimate'));
    }

    public function testAnEmptyHeaderIsNoMatchEither(): void
    {
        $fuerAlle = $this->factory();
        $fuerAlle->create(self::CLIENT_IP)->consume();

        $subscriber = new ApiRateLimitSubscriber($fuerAlle, $this->factory(), 'geheim');

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onKernelRequest($this->eventMitToken('POST', '/api/estimate', ''));
    }

    /**
     * Und das weite Kontingent ist keine Freikarte: Ist auch dieser Eimer
     * leer, greift die Bremse ebenfalls.
     */
    public function testEvenOurOwnServiceIsStoppedWhenItRunsAway(): void
    {
        $fuerUns = $this->factory();
        $fuerUns->create('eigener-dienst')->consume();

        $subscriber = new ApiRateLimitSubscriber($this->factory(), $fuerUns, 'geheim');

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onKernelRequest($this->eventMitToken('POST', '/api/estimate', 'geheim'));
    }

    private function eventMitNutzerToken(string $method, string $path, string $ip = self::CLIENT_IP): RequestEvent
    {
        $request = Request::create($path, $method, server: ['REMOTE_ADDR' => $ip]);
        $request->headers->set('Authorization', 'Bearer ' . ApiToken::PREFIX . 'abc');

        return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function apiToken(int $id): ApiToken
    {
        $token = new ApiToken(new User());
        (new \ReflectionProperty(ApiToken::class, 'id'))->setValue($token, $id);

        return $token;
    }

    /**
     * Fund G16: Anonyme Schreibversuche leerten den Eimer der IP, und Nutzer-Tokens
     * hinter derselben IP bekamen danach 429.
     */
    public function testAnonymousAttemptsDoNotUseUpTheAllowanceOfUserTokens(): void
    {
        $fuerAlle = $this->factory();
        $fuerAlle->create(self::CLIENT_IP)->consume();

        $subscriber = new ApiRateLimitSubscriber($fuerAlle, $this->factory(), 'geheim', $this->factory(), $this->factory());

        $event = $this->eventMitNutzerToken('POST', '/api/estimate');
        $subscriber->onKernelRequest($event);

        $event->getRequest()->attributes->set(ApiTokenAuthenticator::REQUEST_ATTRIBUTE, $this->apiToken(7));
        $subscriber->onAuthenticatedRequest($event);

        $this->addToAssertionCount(1);
    }

    public function testUserTokensAreLimitedPerToken(): void
    {
        $jeToken = $this->factory();
        $subscriber = new ApiRateLimitSubscriber($this->factory(), $this->factory(), 'geheim', $jeToken, $this->factory());

        $erstes = $this->eventMitNutzerToken('POST', '/api/estimate');
        $erstes->getRequest()->attributes->set(ApiTokenAuthenticator::REQUEST_ATTRIBUTE, $this->apiToken(7));
        $subscriber->onAuthenticatedRequest($erstes);

        // Ein anderes Token hat seinen eigenen Eimer.
        $anderes = $this->eventMitNutzerToken('POST', '/api/estimate');
        $anderes->getRequest()->attributes->set(ApiTokenAuthenticator::REQUEST_ATTRIBUTE, $this->apiToken(8));
        $subscriber->onAuthenticatedRequest($anderes);

        $zweites = $this->eventMitNutzerToken('POST', '/api/estimate');
        $zweites->getRequest()->attributes->set(ApiTokenAuthenticator::REQUEST_ATTRIBUTE, $this->apiToken(7));

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onAuthenticatedRequest($zweites);
    }

    private function abgelehnt(RequestEvent $event): LoginFailureEvent
    {
        return new LoginFailureEvent(
            new BadCredentialsException(),
            $this->createMock(AuthenticatorInterface::class),
            $event->getRequest(),
            null,
            'api_token',
        );
    }

    public function testRejectedTokensAreCountedPerNetworkAndThenStopped(): void
    {
        $subscriber = new ApiRateLimitSubscriber($this->factory(), $this->factory(), 'geheim', $this->factory(), $this->factory());

        $subscriber->onLoginFailure($this->abgelehnt($this->eventMitNutzerToken('POST', '/api/estimate')));

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onLoginFailure($this->abgelehnt($this->eventMitNutzerToken('GET', '/api/ride')));
    }

    public function testRejectedTokensDoNotStopAValidOneFromTheSameNetwork(): void
    {
        $fehlschlaege = $this->factory();
        $fehlschlaege->create(self::CLIENT_IP)->consume();
        $subscriber = new ApiRateLimitSubscriber($this->factory(), $this->factory(), 'geheim', $this->factory(), $fehlschlaege, $this->factory());

        $event = $this->eventMitNutzerToken('GET', '/api/ride');
        $subscriber->onKernelRequest($event);
        $event->getRequest()->attributes->set(ApiTokenAuthenticator::REQUEST_ATTRIBUTE, $this->apiToken(7));
        $subscriber->onAuthenticatedRequest($event);

        $this->addToAssertionCount(1);
    }

    /**
     * Fund G18: Neue Adressen aus demselben /64 bekommen keinen frischen Eimer.
     */
    public function testIpv6AddressesOfOneNetworkShareTheAnonymousBucket(): void
    {
        $fuerAlle = $this->factory();
        $subscriber = new ApiRateLimitSubscriber($fuerAlle, $this->factory());

        $erste = new RequestEvent($this->createMock(HttpKernelInterface::class), Request::create('/api/estimate', 'POST', server: ['REMOTE_ADDR' => '2001:db8:1:2::1']), HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onKernelRequest($erste);

        $zweite = new RequestEvent($this->createMock(HttpKernelInterface::class), Request::create('/api/estimate', 'POST', server: ['REMOTE_ADDR' => '2001:db8:1:2:aaaa::2']), HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onKernelRequest($zweite);
    }

    public function testReadRequestsHaveTheirOwnAllowance(): void
    {
        $subscriber = new ApiRateLimitSubscriber($this->factory(), $this->factory(), 'geheim', apiReadLimiter: $this->factory());

        // Schreiben leert den Eimer fuers Lesen nicht.
        $subscriber->onKernelRequest($this->event('POST', '/api/estimate'));
        $subscriber->onKernelRequest($this->event('GET', '/api/ride'));

        // Ein CORS-Preflight zaehlt nicht.
        $subscriber->onKernelRequest($this->event('OPTIONS', '/api/ride'));

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onKernelRequest($this->event('GET', '/api/ride'));
    }

    public function testOurOwnServiceReadsWithoutLimit(): void
    {
        $lesen = $this->factory();
        $lesen->create(self::CLIENT_IP)->consume();

        $subscriber = new ApiRateLimitSubscriber($this->factory(), $this->factory(), 'geheim', apiReadLimiter: $lesen);
        $subscriber->onKernelRequest($this->eventMitToken('GET', '/api/ride', 'geheim'));
        $subscriber->onKernelRequest($this->eventMitToken('GET', '/api/ride', 'geheim'));

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onKernelRequest($this->eventMitToken('GET', '/api/ride', 'falsch'));
    }

    public function testUserTokensReadPerToken(): void
    {
        $lesen = $this->factory();
        $lesen->create(self::CLIENT_IP)->consume();

        $subscriber = new ApiRateLimitSubscriber($this->factory(), $this->factory(), 'geheim', $this->factory(), $this->factory(), $lesen);

        $event = $this->eventMitNutzerToken('GET', '/api/ride');
        $subscriber->onKernelRequest($event);
        $event->getRequest()->attributes->set(ApiTokenAuthenticator::REQUEST_ATTRIBUTE, $this->apiToken(7));
        $subscriber->onAuthenticatedRequest($event);

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onAuthenticatedRequest($event);
    }

    public function testEncodedPathsCountLikePlainOnes(): void
    {
        $subscriber = new ApiRateLimitSubscriber($this->factory(), $this->factory(), 'geheim', apiReadLimiter: $this->factory());
        $subscriber->onKernelRequest($this->event('GET', '/%61pi/ride'));

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onKernelRequest($this->event('GET', '/api/ride'));
    }

    public function testEncodedPathsWithUserTokensCountPerToken(): void
    {
        $subscriber = new ApiRateLimitSubscriber($this->factory(), $this->factory(), 'geheim', $this->factory(), $this->factory(), $this->factory());

        $event = $this->eventMitNutzerToken('GET', '/%61pi/ride');
        self::assertTrue((new ApiTokenRequestMatcher())->matches($event->getRequest()));

        $event->getRequest()->attributes->set(ApiTokenAuthenticator::REQUEST_ATTRIBUTE, $this->apiToken(7));
        $subscriber->onAuthenticatedRequest($event);

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onAuthenticatedRequest($event);
    }
}
