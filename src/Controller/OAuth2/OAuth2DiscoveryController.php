<?php declare(strict_types=1);

namespace App\Controller\OAuth2;

use App\OAuth2\OAuthScope;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Discovery- und Registrierungs-Endpunkte, die MCP-Clients (ChatGPT-/Claude-
 * Connectoren) für ein automatisches Onboarding erwarten:
 *
 * - RFC 9728: OAuth 2.0 Protected Resource Metadata (der MCP-Resource-Server)
 * - RFC 8414: OAuth 2.0 Authorization Server Metadata
 * - RFC 7591: Dynamic Client Registration (öffentliche Clients mit PKCE)
 */
final class OAuth2DiscoveryController extends AbstractController
{
    private const int MAX_REDIRECT_URIS = 5;
    private const int MAX_REDIRECT_URI_LENGTH = 512;
    private const int MAX_CLIENT_NAME_LENGTH = 100;
    private const string DEFAULT_CLIENT_NAME = 'MCP Client';
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    public function __construct(
        private readonly ClientManagerInterface $clientManager,
        #[Target] private readonly RateLimiterFactoryInterface $oauth2RegisterLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $oauth2RegisterGlobalLimiter,
    ) {
    }

    #[Route('/.well-known/oauth-protected-resource', name: 'oauth2_protected_resource_metadata', methods: ['GET'], priority: 500)]
    public function protectedResourceMetadata(Request $request, UrlGeneratorInterface $urlGenerator): JsonResponse
    {
        $base = $request->getSchemeAndHttpHost();

        return new JsonResponse([
            'resource' => $base . '/mcp',
            'authorization_servers' => [$base],
            'scopes_supported' => OAuthScope::values(),
            'bearer_methods_supported' => ['header'],
        ]);
    }

    #[Route('/.well-known/oauth-authorization-server', name: 'oauth2_authorization_server_metadata', methods: ['GET'], priority: 500)]
    public function authorizationServerMetadata(Request $request, UrlGeneratorInterface $urlGenerator): JsonResponse
    {
        $base = $request->getSchemeAndHttpHost();

        return new JsonResponse([
            'issuer' => $base,
            'authorization_endpoint' => $urlGenerator->generate('oauth2_authorize', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'token_endpoint' => $urlGenerator->generate('oauth2_token', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'registration_endpoint' => $urlGenerator->generate('oauth2_register', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'scopes_supported' => OAuthScope::values(),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
        ]);
    }

    #[Route('/oauth2/register', name: 'oauth2_register', methods: ['POST'], priority: 500)]
    public function register(Request $request): JsonResponse
    {
        // Anonym und offen (RFC 7591, MCP-Connectoren), aber gedrosselt: je IP
        // und insgesamt, damit niemand die Tabelle oauth2_client vollschreibt.
        foreach ([
            $this->oauth2RegisterLimiter->create('ip-' . ($request->getClientIp() ?? 'unknown')),
            $this->oauth2RegisterGlobalLimiter->create('global'),
        ] as $limiter) {
            $limit = $limiter->consume();

            if (!$limit->isAccepted()) {
                $response = $this->registrationError('too_many_requests', 'Too many client registrations, try again later.');
                $response->setStatusCode(JsonResponse::HTTP_TOO_MANY_REQUESTS);
                $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

                return $response;
            }
        }

        try {
            /** @var mixed $payload */
            $payload = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->registrationError('invalid_client_metadata', 'Request body must be JSON.');
        }

        if (!is_array($payload)) {
            return $this->registrationError('invalid_client_metadata', 'Request body must be a JSON object.');
        }

        $redirectUris = $payload['redirect_uris'] ?? null;

        if (!is_array($redirectUris) || [] === $redirectUris) {
            return $this->registrationError('invalid_redirect_uri', 'At least one redirect_uri is required.');
        }

        if (count($redirectUris) > self::MAX_REDIRECT_URIS) {
            return $this->registrationError('invalid_redirect_uri', sprintf('At most %d redirect_uris are allowed.', self::MAX_REDIRECT_URIS));
        }

        $redirectUris = array_values($redirectUris);

        foreach ($redirectUris as $uri) {
            $problem = self::redirectUriProblem($uri);

            if (null !== $problem) {
                return $this->registrationError('invalid_redirect_uri', $problem);
            }
        }

        try {
            $redirectUriObjects = array_map(
                static fn (string $uri): RedirectUri => new RedirectUri($uri),
                $redirectUris,
            );
        } catch (\Throwable $exception) {
            return $this->registrationError('invalid_redirect_uri', $exception->getMessage());
        }

        $clientName = self::clientName($payload['client_name'] ?? null);

        $requestedScopes = is_string($payload['scope'] ?? null)
            ? OAuthScope::filterKnown(explode(' ', trim($payload['scope'])))
            : [];
        // Ohne Angabe alle Scopes, damit Connectoren, die beim Autorisieren die
        // Liste aus den Metadaten schicken, nicht an invalid_scope scheitern.
        // Schreib-Scopes landen trotzdem nur nach ausdruecklicher Freigabe
        // eines Administrators im Token (OAuth2ScopeResolveListener).
        $scopes = [] !== $requestedScopes ? array_values(array_unique($requestedScopes)) : OAuthScope::values();

        $identifier = 'mcp_' . bin2hex(random_bytes(12));

        // Öffentlicher Client (kein Secret) → PKCE erzwungen, User-Consent nötig.
        $client = new Client($clientName, $identifier, null);
        $client->setActive(true);
        $client->setGrants(new Grant('authorization_code'), new Grant('refresh_token'));
        $client->setRedirectUris(...$redirectUriObjects);
        $client->setScopes(...array_map(static fn (string $scope): Scope => new Scope($scope), $scopes));

        $this->clientManager->save($client);

        return new JsonResponse([
            'client_id' => $identifier,
            'client_id_issued_at' => time(),
            'client_name' => $clientName,
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => implode(' ', $scopes),
        ], JsonResponse::HTTP_CREATED);
    }

    /**
     * Erlaubt sind https-Adressen und http nur an die eigene Maschine
     * (Loopback, RFC 8252), jeweils ohne Fragment und ohne Zugangsdaten in
     * der Adresse — sonst zeigte die Consent-Seite einen anderen Host an als
     * den, der den Code bekommt.
     */
    private static function redirectUriProblem(mixed $uri): ?string
    {
        if (!is_string($uri) || '' === $uri) {
            return 'Every redirect_uri must be a non-empty string.';
        }

        if (strlen($uri) > self::MAX_REDIRECT_URI_LENGTH) {
            return sprintf('A redirect_uri may have at most %d characters.', self::MAX_REDIRECT_URI_LENGTH);
        }

        if (1 === preg_match('/[\x00-\x20\x7f\\\\]/', $uri)) {
            return 'A redirect_uri must not contain whitespace, control characters or backslashes.';
        }

        $parts = parse_url($uri);

        if (false === $parts || !isset($parts['scheme'], $parts['host']) || '' === $parts['host']) {
            return 'A redirect_uri must be an absolute URL.';
        }

        if (isset($parts['fragment']) || str_contains($uri, '#')) {
            return 'A redirect_uri must not contain a fragment.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'A redirect_uri must not contain credentials.';
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if ('https' === $scheme) {
            return null;
        }

        if ('http' === $scheme && in_array($host, self::LOOPBACK_HOSTS, true)) {
            return null;
        }

        return 'A redirect_uri must use https, or http on a loopback address.';
    }

    private static function clientName(mixed $name): string
    {
        if (!is_string($name)) {
            return self::DEFAULT_CLIENT_NAME;
        }

        // Steuerzeichen raus, Leerraum zusammenziehen, Laenge begrenzen (Spalte VARCHAR(128)).
        $name = (string) preg_replace('/[\p{C}]+/u', '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $name = mb_substr($name, 0, self::MAX_CLIENT_NAME_LENGTH);

        return '' === $name ? self::DEFAULT_CLIENT_NAME : $name;
    }

    private function registrationError(string $error, string $description): JsonResponse
    {
        return new JsonResponse([
            'error' => $error,
            'error_description' => $description,
        ], JsonResponse::HTTP_BAD_REQUEST);
    }
}
