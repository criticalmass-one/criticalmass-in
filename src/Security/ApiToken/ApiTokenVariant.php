<?php declare(strict_types=1);

namespace App\Security\ApiToken;

/**
 * Wofuer ein API-Token beantragt ist. Die Tagesgrenzen stehen in
 * rate_limiter.yaml (api_token_daily_…), siehe ApiTokenDailyLimit.
 */
enum ApiTokenVariant: string
{
    /** Rechte einzeln beantragt und freigegeben, nur mit Kopfzeile. */
    case ReadWrite = 'read_write';

    /** Darf insgesamt nur lesen, auch per ?token=cm_…. */
    case ReadOnly = 'read_only';

    public function permits(ApiScope $scope): bool
    {
        return self::ReadWrite === $this || !$scope->isWrite();
    }

    public function allowsQueryParameter(): bool
    {
        return self::ReadOnly === $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::ReadWrite => 'Lesen und Schreiben, 25.000 Abrufe pro Tag',
            self::ReadOnly => 'Nur lesen, auch per GET-Parameter, 1.000 Abrufe pro Tag',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::ReadWrite => 'Lesen und Schreiben',
            self::ReadOnly => 'Nur lesen, GET-Parameter',
        };
    }
}
