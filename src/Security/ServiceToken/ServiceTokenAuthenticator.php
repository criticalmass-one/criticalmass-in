<?php declare(strict_types=1);

namespace App\Security\ServiceToken;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Meldet die eigenen Hintergrunddienste anhand von X-Criticalmass-Token an.
 * Sie bekommen keinen Benutzer aus der Datenbank, sondern einen Dienst-Nutzer
 * mit ROLE_API_SERVICE; die access_control laesst damit die Schreibzugriffe
 * auf /api zu.
 */
final class ServiceTokenAuthenticator extends AbstractAuthenticator
{
    public const ROLE = 'ROLE_API_SERVICE';
    public const IDENTIFIER = 'eigener-dienst';

    public function __construct(
        private readonly ServiceToken $serviceToken,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return ServiceToken::wirdMitgeschickt($request);
    }

    public function authenticate(Request $request): Passport
    {
        if (!$this->serviceToken->istGueltig($request)) {
            throw new BadCredentialsException('Invalid service token.');
        }

        return new SelfValidatingPassport(new UserBadge(
            self::IDENTIFIER,
            static fn (string $identifier): InMemoryUser => new InMemoryUser($identifier, null, [self::ROLE]),
        ));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return new JsonResponse(['message' => 'Invalid service token.'], Response::HTTP_UNAUTHORIZED);
    }
}
