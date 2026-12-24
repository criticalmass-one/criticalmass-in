<?php declare(strict_types=1);

namespace App\Criticalmass\ApiToken;

use App\Entity\ApiToken;
use App\Security\ApiToken\ApiTokenVariant;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Aufrufe je Token und Kalendertag in Berliner Zeit. Der Tag steht im Schluessel
 * der Drossel, um Mitternacht beginnt also ein neuer Zaehler. Die Drossel sperrt
 * beim Zaehlen (lock.yaml), gleichzeitige Anfragen kommen nicht ueber die Grenze.
 */
class ApiTokenDailyLimit
{
    private const string TIMEZONE = 'Europe/Berlin';

    public function __construct(
        #[Target] private readonly RateLimiterFactoryInterface $apiTokenDailyReadWriteLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $apiTokenDailyReadOnlyLimiter,
    ) {
    }

    /**
     * Zaehlt einen Aufruf.
     *
     * @return int|null Sekunden bis Mitternacht, wenn die Grenze erreicht ist; sonst null
     */
    public function consume(ApiToken $apiToken): ?int
    {
        $timestamp = time();
        $now = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(self::TIMEZONE));

        $limiter = match ($apiToken->getVariant()) {
            ApiTokenVariant::ReadWrite => $this->apiTokenDailyReadWriteLimiter,
            ApiTokenVariant::ReadOnly => $this->apiTokenDailyReadOnlyLimiter,
        };

        if ($limiter->create(self::key($apiToken, $now))->consume()->isAccepted()) {
            return null;
        }

        return $now->modify('tomorrow')->getTimestamp() - $timestamp;
    }

    public static function key(ApiToken $apiToken, \DateTimeInterface $berlinTime): string
    {
        return sprintf('token-%d-%s', $apiToken->getId(), $berlinTime->format('Y-m-d'));
    }
}
