<?php declare(strict_types=1);

namespace App\Security\RememberMe;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Welche Remember-me-Cookies zur selben Anmeldung gehoeren und welche
 * Anmeldungen durch Abmelden oder eine neue Anmeldung im selben Browser beendet
 * sind.
 *
 * Bei jeder Benutzung stellt Symfony ein neues Cookie aus. Alle, die so
 * auseinander hervorgehen, bilden eine Familie, benannt nach dem ersten.
 * Beendet wird immer die ganze Familie; andere Geraete haben ihre eigene. Gespeichert
 * werden nur Hashes.
 */
final readonly class RememberMeFamilies
{
    /** Kein Cookie lebt laenger (security.yaml, remember_me.lifetime). */
    private const int LIFETIME_SECONDS = 31536000;

    public function __construct(
        #[Autowire(service: 'cache.remember_me')]
        private CacheItemPoolInterface $pool,
    ) {
    }

    public function link(string $usedCookie, string $newCookie): void
    {
        if ($usedCookie === $newCookie) {
            return;
        }

        $this->store('family_'.self::hash($newCookie), $this->familyOf($usedCookie));
    }

    public function revoke(string $cookie): void
    {
        $this->store('revoked_'.$this->familyOf($cookie), true);
    }

    public function isRevoked(string $cookie): bool
    {
        return $this->isFamilyRevoked($this->familyOf($cookie));
    }

    public function isFamilyRevoked(string $family): bool
    {
        return $this->pool->getItem('revoked_'.$family)->isHit();
    }

    public function familyOf(string $cookie): string
    {
        $hash = self::hash($cookie);
        $item = $this->pool->getItem('family_'.$hash);

        return $item->isHit() ? (string) $item->get() : $hash;
    }

    private function store(string $key, string|bool $value): void
    {
        $this->pool->save($this->pool->getItem($key)->set($value)->expiresAfter(self::LIFETIME_SECONDS));
    }

    private static function hash(string $cookie): string
    {
        return hash('sha256', $cookie);
    }
}
