<?php declare(strict_types=1);

namespace App\Criticalmass\EmailChange;

final readonly class PendingEmailChange
{
    public function __construct(
        public int $userId,
        public ?string $currentEmail,
        public string $newEmail,
    ) {
    }
}
