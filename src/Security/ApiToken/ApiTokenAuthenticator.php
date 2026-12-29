<?php declare(strict_types=1);

namespace App\Security\ApiToken;

use App\Entity\ApiToken;
use App\Repository\ApiTokenRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Meldet das Konto hinter einem API-Token an, aber nur mit ROLE_API_TOKEN: Die
 * Rollen des Kontos (etwa ROLE_ADMIN) gehen nicht auf das Token ueber.
 */
final class ApiTokenAuthenticator extends AbstractAuthenticator
{
    public const string ROLE = 'ROLE_API_TOKEN';
    public const string REQUEST_ATTRIBUTE = '_api_token';

    public function __construct(
        private readonly ApiTokenRepository $apiTokenRepository,
    ) {
    }

    public function supports(Request $request): bool
    {
        return null !== ApiTokenRequestMatcher::extract($request);
    }

    public function authenticate(Request $request): Passport
    {
        $apiToken = $this->apiTokenRepository->findOneByPlainToken((string) ApiTokenRequestMatcher::extract($request));

        if (null === $apiToken) {
            throw new BadCredentialsException('Invalid API token.');
        }

        // Schon vor der Pruefung merken, damit auch Versuche mit einem
        // widerrufenen oder als Parameter nicht zugelassenen Token im Protokoll stehen.
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $apiToken);

        if ($apiToken->isRevoked()) {
            throw new BadCredentialsException('Revoked API token.');
        }

        if (ApiTokenRequestMatcher::usesParameter($request) && !$apiToken->getVariant()->allowsQueryParameter()) {
            throw new BadCredentialsException('API token not allowed as query parameter.');
        }

        $user = $apiToken->getUser();

        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn () => $user));
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        return new PostAuthenticationToken($passport->getUser(), $firewallName, [self::ROLE]);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return new JsonResponse(['message' => 'Invalid API token.'], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer error="invalid_token"']);
    }
}
