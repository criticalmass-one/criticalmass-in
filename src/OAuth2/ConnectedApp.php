<?php declare(strict_types=1);

namespace App\OAuth2;

/**
 * Eine App mit gültigem Zugriff auf ein Konto, für die Seite „Verbundene Apps“.
 */
final readonly class ConnectedApp
{
    /**
     * @param list<string> $redirectHosts
     * @param list<string> $scopeLabels
     */
    public function __construct(
        public string $clientIdentifier,
        public string $name,
        public array $redirectHosts,
        public array $scopeLabels,
        public \DateTimeImmutable $validUntil,
    ) {
    }
}
