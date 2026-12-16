<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

use App\Entity\Activity;

final readonly class ActivityImportResult
{
    public const string CREATED = 'created';
    public const string DUPLICATE = 'duplicate';
    public const string REJECTED = 'rejected';

    private function __construct(
        public string $status,
        public ?Activity $activity = null,
        public ?string $reason = null,
    ) {
    }

    public static function created(Activity $activity): self
    {
        return new self(self::CREATED, $activity);
    }

    public static function duplicate(): self
    {
        return new self(self::DUPLICATE);
    }

    public static function rejected(string $reason): self
    {
        return new self(self::REJECTED, null, $reason);
    }
}
