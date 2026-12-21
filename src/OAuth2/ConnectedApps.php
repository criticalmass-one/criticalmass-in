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
 * Access- oder Refresh-Token hat. Die Tokens tragen die Mailadresse als
 * Kennung (User::getUserIdentifier()).
 *
 * Grenze: Ein Refresh-Token hängt nur über sein Access-Token am Nutzer.
 * `league:oauth2-server:clear-expired-tokens` löst diese Verbindung, danach
 * ist so ein Refresh-Token hier weder sichtbar noch widerrufbar — den Befehl
 * deshalb nicht laufen lassen.
 */
class ConnectedApps
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<ConnectedApp>
     */
    public function findForUser(User $user): array
    {
        // Konten ohne Adresse (alte Facebook-/Strava-Konten) haben keine
        // eindeutige Kennung und koennen keine Tokens besitzen.
        if (!$user->hasMailLogin()) {
            return [];
        }

        $now = new \DateTimeImmutable();
        $userIdentifier = $user->getUserIdentifier();

        /** @var list<AccessToken> $accessTokens */
        $accessTokens = $this->entityManager->createQueryBuilder()
            ->select('at')
            ->from(AccessToken::class, 'at')
            ->where('at.userIdentifier = :user')
            ->andWhere('at.revoked = false')
            ->andWhere('at.expiry > :now')
            ->setParameter('user', $userIdentifier)
            ->setParameter('now', $now, 'datetime_immutable')
            ->getQuery()
            ->getResult();

        /** @var list<RefreshToken> $refreshTokens */
        $refreshTokens = $this->entityManager->createQueryBuilder()
            ->select('rt', 'at')
            ->from(RefreshToken::class, 'rt')
            ->join('rt.accessToken', 'at')
            ->where('at.userIdentifier = :user')
            ->andWhere('rt.revoked = false')
            ->andWhere('rt.expiry > :now')
            ->setParameter('user', $userIdentifier)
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
                    static fn ($uri): string => self::hostOf((string) $uri),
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

        $userIdentifier = $user->getUserIdentifier();

        return $this->entityManager->wrapInTransaction(function () use ($userIdentifier, $clientIdentifier): int {
            $accessTokenIds = $this->entityManager->createQueryBuilder()
                ->select('at.identifier')
                ->from(AccessToken::class, 'at')
                ->where('at.userIdentifier = :user')
                ->andWhere('IDENTITY(at.client) = :client')
                ->setParameter('user', $userIdentifier)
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
                ->where('ac.userIdentifier = :user')
                ->andWhere('IDENTITY(ac.client) = :client')
                ->andWhere('ac.revoked = false')
                ->setParameter('revoked', true)
                ->setParameter('user', $userIdentifier)
                ->setParameter('client', $clientIdentifier)
                ->getQuery()
                ->execute();

            return $count;
        });
    }

    private static function hostOf(string $uri): string
    {
        $host = parse_url($uri, PHP_URL_HOST);

        return is_string($host) && '' !== $host ? mb_strtolower($host) : $uri;
    }
}
