<?php declare(strict_types=1);

namespace App\Criticalmass\ApiToken;

use App\Entity\ApiToken;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Schreibt das Zugriffsprotokoll. Ein Fehler hier darf keine Antwort verderben,
 * er landet nur im Log.
 */
class ApiAccessLogger
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function log(?ApiToken $apiToken, string $route, string $method, string $path, int $status, int $durationMs, string $ip, ?string $missingScope): void
    {
        $now = new \DateTimeImmutable();

        try {
            $this->connection->executeStatement(
                'INSERT INTO api_access_daily (day, api_token_id, route, method, status, hits, missing_scope)
                 VALUES (:day, :token, :route, :method, :status, 1, :missing)
                 ON CONFLICT (day, api_token_id, route, method, status) DO UPDATE SET
                     hits = api_access_daily.hits + 1,
                     missing_scope = api_access_daily.missing_scope + EXCLUDED.missing_scope',
                [
                    'day' => $now->format('Y-m-d'),
                    'token' => $apiToken?->getId() ?? 0,
                    'route' => mb_substr($route, 0, 100),
                    'method' => $method,
                    'status' => $status,
                    'missing' => null === $missingScope ? 0 : 1,
                ],
            );

            // Was die Drosseln abweisen, steht nur im Tageszaehler darueber.
            if (null === $apiToken || Response::HTTP_TOO_MANY_REQUESTS === $status) {
                return;
            }

            $this->connection->insert('api_access_log', [
                'api_token_id' => $apiToken->getId(),
                'created_at' => $now->format('Y-m-d H:i:s'),
                'method' => $method,
                'path' => mb_substr($path, 0, 255),
                'status' => $status,
                'duration_ms' => $durationMs,
                'ip' => IpUtils::anonymize($ip),
                'missing_scope' => $missingScope,
            ]);

            $this->connection->update('api_token', ['last_used_at' => $now->format('Y-m-d H:i:s')], ['id' => $apiToken->getId()]);
        } catch (\Throwable $exception) {
            $this->logger->error('API access could not be logged.', ['exception' => $exception]);
        }
    }
}
