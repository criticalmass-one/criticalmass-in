<?php declare(strict_types=1);

namespace App\Criticalmass\Upload\Quota;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Tagesgrenze der Uploads je Konto, nach Anzahl und Größe (Limiter upload_daily_files und
 * upload_daily_volume). Der Limiter upload begrenzt daneben das Tempo.
 *
 * Gezählt wird nur, was gespeichert wurde: Bei einem Sammelimport aller Aktivitäten fällt
 * das meiste als „keine Tour in der Nähe“ oder Dublette weg und belegt keinen Platz.
 */
class UploadQuota
{
    public const string MESSAGE_EXHAUSTED = 'Du hast in den letzten 24 Stunden sehr viel hochgeladen. Bitte versuche es morgen wieder.';

    private const int MEBIBYTE = 1024 * 1024;

    public function __construct(
        #[Target] private readonly RateLimiterFactoryInterface $uploadDailyFilesLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $uploadDailyVolumeLimiter,
    ) {
    }

    /** Passt eine weitere Datei dieser Größe nicht mehr hinein? Zählt noch nichts. */
    public function isExhausted(User $user, int $bytes): bool
    {
        return $this->remaining($this->uploadDailyFilesLimiter, $user) < 1
            || $this->remaining($this->uploadDailyVolumeLimiter, $user) < self::mebibytes($bytes);
    }

    /** Zählt eine gespeicherte Datei. */
    public function record(User $user, int $bytes): void
    {
        $this->consume($this->uploadDailyFilesLimiter, $user, 1);
        $this->consume($this->uploadDailyVolumeLimiter, $user, self::mebibytes($bytes));
    }

    private function remaining(RateLimiterFactoryInterface $limiter, User $user): int
    {
        return $limiter->create(self::key($user))->consume(0)->getRemainingTokens();
    }

    /** Gleichzeitige Uploads können die Grenze knapp überschreiten; dann zählt der Rest. */
    private function consume(RateLimiterFactoryInterface $limiter, User $user, int $tokens): void
    {
        $tokens = min($tokens, $this->remaining($limiter, $user));

        if ($tokens > 0) {
            $limiter->create(self::key($user))->consume($tokens);
        }
    }

    private static function key(User $user): string
    {
        return 'user-' . $user->getId();
    }

    private static function mebibytes(int $bytes): int
    {
        return max(1, (int) ceil($bytes / self::MEBIBYTE));
    }
}
