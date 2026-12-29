<?php declare(strict_types=1);

namespace App\Mcp\Support;

use App\Mcp\Tool\McpToolInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;

/**
 * Hält jeden Aufruf eines Schreib-Werkzeugs fest: Konto, App, Werkzeug, Ziel und
 * Ausgang. Vom Ziel stehen nur Kennungen im Protokoll, nie Texte oder andere
 * Inhalte. Ein Fehler hier darf keine Antwort verderben, er landet nur im Log.
 *
 * Bewusst per SQL: Ein Flush würde nach einem abgelehnten Aufruf auch dessen
 * halbfertige Änderungen speichern.
 */
class McpWriteLogger
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly McpActor $actor,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     * @param string|null          $result    Ergebnis des Werkzeugs, null bei einem Fehler
     */
    public function log(McpToolInterface $tool, array $arguments, ?string $result): void
    {
        try {
            $this->connection->insert('mcp_write_log', [
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'user_id' => $this->actor->user()?->getId(),
                'client_id' => $this->actor->clientId(),
                'tool' => $tool->name(),
                'target' => self::target($tool, $arguments, $result),
                'success' => null !== $result,
            ], ['success' => ParameterType::BOOLEAN]);
        } catch (\Throwable $exception) {
            $this->logger->error('MCP write access could not be logged.', ['exception' => $exception]);
        }
    }

    /**
     * Die Kennungen aus den Argumenten (citySlug, rideIdentifier, postId …) und
     * bei neuen Objekten die vergebene ID aus dem Ergebnis. Es zählen nur Argumente
     * aus dem Schema des Werkzeugs, umgewandelt wie im Werkzeug selbst.
     *
     * @param array<string, mixed> $arguments
     */
    private static function target(McpToolInterface $tool, array $arguments, ?string $result): string
    {
        $parts = [];

        foreach ((array) ($tool->inputSchema()['properties'] ?? []) as $name => $property) {
            if (1 !== preg_match('/^(rideIdentifier|[a-z]+Slug|[a-z]+Id)$/', (string) $name)) {
                continue;
            }

            $value = self::identifier($arguments[$name] ?? null, 'integer' === ($property['type'] ?? null));

            if ('' !== $value) {
                $parts[] = sprintf('%s=%s', $name, $value);
            }
        }

        $created = null === $result ? null : json_decode($result, true);

        if (\is_array($created) && \is_int($created['id'] ?? null)) {
            $parts[] = sprintf('id=%d', $created['id']);
        }

        return mb_substr(implode(' ', $parts), 0, 255);
    }

    private static function identifier(mixed $value, bool $integer): string
    {
        if ($integer) {
            return is_numeric($value) ? (string) (int) $value : '';
        }

        if (!\is_scalar($value)) {
            return '';
        }

        $text = preg_replace('/\p{Cc}+/u', '', mb_scrub((string) $value)) ?? '';

        return mb_substr(trim($text), 0, 60);
    }
}
