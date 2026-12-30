<?php declare(strict_types=1);

namespace App\OAuth2;

use Doctrine\DBAL\Connection;

/**
 * Laesst Ausstellen und Widerrufen von OAuth2-Tokens nicht ineinandergreifen.
 *
 * Eine Anfrage an /token prueft erst, ob Code oder Refresh-Token noch gelten, und
 * speichert danach neue Tokens. Ein Widerruf dazwischen saehe die neuen nicht. Der
 * Widerruf wartet deshalb, bis laufende Anfragen fertig sind, und neue warten auf
 * ihn. Untereinander halten sich die Anfragen an /token nicht auf (geteilte Sperre).
 */
final readonly class TokenIssueLock
{
    public const string KEY = 'oauth2.token-issue';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $issue
     *
     * @return T
     */
    public function whileIssuing(\Closure $issue): mixed
    {
        $this->connection->executeStatement('SELECT pg_advisory_lock_shared(hashtextextended(:key, 0))', ['key' => self::KEY]);

        try {
            return $issue();
        } finally {
            $this->connection->executeStatement('SELECT pg_advisory_unlock_shared(hashtextextended(:key, 0))', ['key' => self::KEY]);
        }
    }

    /**
     * Innerhalb der Transaktion aufrufen, die widerruft, und vor der ersten Abfrage
     * nach Tokens. Die Sperre endet mit der Transaktion.
     */
    public function beforeRevoking(): void
    {
        $this->connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => self::KEY]);
    }
}
