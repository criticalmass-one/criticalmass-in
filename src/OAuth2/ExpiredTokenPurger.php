<?php declare(strict_types=1);

namespace App\OAuth2;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\AuthorizationCode;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;

/**
 * Löscht abgelaufene und widerrufene OAuth2-Tokens und -Codes.
 *
 * Ein abgelaufenes Access-Token bleibt stehen, solange ein gültiges
 * Refresh-Token darauf zeigt: Nur darüber gehört das Refresh-Token zu einem
 * Konto, nur so ist die App unter „Verbundene Apps“ sichtbar und widerrufbar.
 * Genau das beachtet `league:oauth2-server:clear-expired-tokens` nicht.
 *
 * Unbekannte Tokens und Codes gelten bei league als widerrufen, das Löschen
 * macht also nichts wieder gültig.
 */
class ExpiredTokenPurger
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{refreshTokens: int, accessTokens: int, codes: int} Zahl der (zu) löschenden Zeilen
     */
    public function purge(bool $dryRun = false): array
    {
        $now = new \DateTimeImmutable();

        return $this->entityManager->wrapInTransaction(fn (): array => [
            // Erst die Refresh-Tokens: Der Fremdschlüssel leert sonst ihren Verweis.
            'refreshTokens' => $this->execute(
                $this->builder(RefreshToken::class, $dryRun)->where('t.expiry < :now OR t.revoked = true'),
                $now,
                $dryRun,
            ),
            'accessTokens' => $this->execute(
                $this->builder(AccessToken::class, $dryRun)
                    ->where('t.expiry < :now OR t.revoked = true')
                    ->andWhere(sprintf(
                        'NOT EXISTS (SELECT rt.identifier FROM %s rt WHERE rt.accessToken = t AND rt.revoked = false AND rt.expiry >= :now)',
                        RefreshToken::class,
                    )),
                $now,
                $dryRun,
            ),
            'codes' => $this->execute(
                $this->builder(AuthorizationCode::class, $dryRun)->where('t.expiry < :now OR t.revoked = true'),
                $now,
                $dryRun,
            ),
        ]);
    }

    /**
     * @param class-string $class
     */
    private function builder(string $class, bool $dryRun): QueryBuilder
    {
        $builder = $this->entityManager->createQueryBuilder();

        return $dryRun
            ? $builder->select('COUNT(t.identifier)')->from($class, 't')
            : $builder->delete($class, 't');
    }

    private function execute(QueryBuilder $builder, \DateTimeImmutable $now, bool $dryRun): int
    {
        $query = $builder->setParameter('now', $now, 'datetime_immutable')->getQuery();

        return (int) ($dryRun ? $query->getSingleScalarResult() : $query->execute());
    }
}
