<?php declare(strict_types=1);

namespace App\OAuth2;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\AuthorizationCode;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;

/**
 * Die Apps (OAuth2-Clients, etwa MCP-Connectoren), denen ein Nutzer Zugriff
 * erteilt hat, und ihr Widerruf (Fund F5).
 *
 * Als verbunden gilt ein Client, solange er für den Nutzer ein gültiges
 * Access- oder Refresh-Token hat. Die Tokens tragen die Kennung aus
 * {@see TokenSubject}, aeltere noch die Mailadresse.
 *
 * Grenze: Ein Refresh-Token hängt nur über sein Access-Token am Nutzer.
 * `league:oauth2-server:clear-expired-tokens` löst diese Verbindung, danach
 * ist so ein Refresh-Token hier weder sichtbar noch widerrufbar — den Befehl
 * deshalb nicht laufen lassen, sondern
 * `criticalmass:oauth2:purge-expired-tokens` ({@see ExpiredTokenPurger}).
 */
class ConnectedApps
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TokenIssueLock $tokenIssueLock,
    ) {
    }

    /**
     * @return list<ConnectedApp>
     */
    public function findForUser(User $user): array
    {
        // Konten ohne Adresse (alte Facebook-/Strava-Konten) bekommen keine Tokens.
        if (!$user->hasMailLogin()) {
            return [];
        }

        $now = new \DateTimeImmutable();
        $userIdentifiers = TokenSubject::allOf($user);

        /** @var list<AccessToken> $accessTokens */
        $accessTokens = $this->entityManager->createQueryBuilder()
            ->select('at')
            ->from(AccessToken::class, 'at')
            ->where('at.userIdentifier IN (:users)')
            ->andWhere('at.revoked = false')
            ->andWhere('at.expiry > :now')
            ->setParameter('users', $userIdentifiers)
            ->setParameter('now', $now, 'datetime_immutable')
            ->getQuery()
            ->getResult();

        /** @var list<RefreshToken> $refreshTokens */
        $refreshTokens = $this->entityManager->createQueryBuilder()
            ->select('rt', 'at')
            ->from(RefreshToken::class, 'rt')
            ->join('rt.accessToken', 'at')
            ->where('at.userIdentifier IN (:users)')
            ->andWhere('rt.revoked = false')
            ->andWhere('rt.expiry > :now')
            ->setParameter('users', $userIdentifiers)
            ->setParameter('now', $now, 'datetime_immutable')
            ->getQuery()
            ->getResult();

        /** @var array<string, array{client: Client, scopes: array<string, string>, until: \DateTimeImmutable}> $apps */
        $apps = [];

        $add = static function (AccessToken $accessToken, \DateTimeInterface $until) use (&$apps): void {
            /** @var Client $client */
            $client = $accessToken->getClient();
            $id = $client->getIdentifier();
            $until = \DateTimeImmutable::createFromInterface($until);

            $apps[$id] ??= ['client' => $client, 'scopes' => [], 'until' => $until];

            foreach ($accessToken->getScopes() as $scope) {
                $apps[$id]['scopes'][(string) $scope] = (string) $scope;
            }

            if ($until > $apps[$id]['until']) {
                $apps[$id]['until'] = $until;
            }
        };

        foreach ($accessTokens as $accessToken) {
            $add($accessToken, $accessToken->getExpiry());
        }

        foreach ($refreshTokens as $refreshToken) {
            $accessToken = $refreshToken->getAccessToken();

            if ($accessToken instanceof AccessToken) {
                $add($accessToken, $refreshToken->getExpiry());
            }
        }

        $result = [];

        foreach ($apps as $app) {
            $result[] = new ConnectedApp(
                $app['client']->getIdentifier(),
                $app['client']->getName(),
                array_values(array_unique(array_map(
                    static fn ($uri): string => RedirectUriPolicy::displayHost((string) $uri),
                    $app['client']->getRedirectUris(),
                ))),
                array_map(
                    static fn (string $scope): string => OAuthScope::tryFrom($scope)?->label() ?? $scope,
                    array_values($app['scopes']),
                ),
                $app['until'],
            );
        }

        usort($result, static fn (ConnectedApp $a, ConnectedApp $b): int => strcasecmp($a->name, $b->name));

        return $result;
    }

    /**
     * Widerruft alle Access-, Refresh-Tokens und Codes eines Clients für
     * diesen Nutzer. Andere Nutzer desselben Clients bleiben unberührt.
     *
     * @return int Anzahl widerrufener Access-Tokens und Codes
     */
    public function revoke(User $user, string $clientIdentifier): int
    {
        if (!$user->hasMailLogin()) {
            return 0;
        }

        $userIdentifiers = TokenSubject::allOf($user);

        return $this->entityManager->wrapInTransaction(function () use ($userIdentifiers, $clientIdentifier): int {
            $this->tokenIssueLock->beforeRevoking();

            $accessTokenIds = $this->entityManager->createQueryBuilder()
                ->select('at.identifier')
                ->from(AccessToken::class, 'at')
                ->where('at.userIdentifier IN (:users)')
                ->andWhere('IDENTITY(at.client) = :client')
                ->setParameter('users', $userIdentifiers)
                ->setParameter('client', $clientIdentifier)
                ->getQuery()
                ->getSingleColumnResult();

            $count = 0;

            if ([] !== $accessTokenIds) {
                $this->entityManager->createQueryBuilder()
                    ->update(RefreshToken::class, 'rt')
                    ->set('rt.revoked', ':revoked')
                    ->where('rt.accessToken IN (:ids)')
                    ->setParameter('revoked', true)
                    ->setParameter('ids', $accessTokenIds)
                    ->getQuery()
                    ->execute();

                $count += (int) $this->entityManager->createQueryBuilder()
                    ->update(AccessToken::class, 'at')
                    ->set('at.revoked', ':revoked')
                    ->where('at.identifier IN (:ids)')
                    ->andWhere('at.revoked = false')
                    ->setParameter('revoked', true)
                    ->setParameter('ids', $accessTokenIds)
                    ->getQuery()
                    ->execute();
            }

            $count += (int) $this->entityManager->createQueryBuilder()
                ->update(AuthorizationCode::class, 'ac')
                ->set('ac.revoked', ':revoked')
                ->where('ac.userIdentifier IN (:users)')
                ->andWhere('IDENTITY(ac.client) = :client')
                ->andWhere('ac.revoked = false')
                ->setParameter('revoked', true)
                ->setParameter('users', $userIdentifiers)
                ->setParameter('client', $clientIdentifier)
                ->getQuery()
                ->execute();

            return $count;
        });
    }
}
