<?php declare(strict_types=1);

namespace App\Criticalmass\Embed;

enum AnnouncementFormat: string
{
    case Banner = 'banner';
    case Square = 'quadrat';

    public function width(): int
    {
        return match ($this) {
            self::Banner => 1200,
            self::Square => 1080,
        };
    }

    public function height(): int
    {
        return match ($this) {
            self::Banner => 400,
            self::Square => 1080,
        };
    }
}
