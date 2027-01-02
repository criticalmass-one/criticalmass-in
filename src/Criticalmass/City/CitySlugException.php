<?php declare(strict_types=1);

namespace App\Criticalmass\City;

/**
 * Aus dem Namen einer Stadt entsteht keine brauchbare Adresse: Sie ist schon
 * vergeben ($takenSlug), leer oder zu lang.
 */
final class CitySlugException extends \RuntimeException
{
    private function __construct(string $message, public readonly ?string $takenSlug = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function taken(string $slug, ?\Throwable $previous = null): self
    {
        return new self(sprintf('Eine Stadt mit der Adresse „%s“ gibt es schon.', $slug), $slug, $previous);
    }

    public static function unusable(): self
    {
        return new self('Aus diesem Namen lässt sich keine Adresse bilden.');
    }
}
