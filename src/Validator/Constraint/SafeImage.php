<?php declare(strict_types=1);

namespace App\Validator\Constraint;

use App\Validator\SafeImageValidator;
use Symfony\Component\Validator\Constraint;

/**
 * Ein hochgeladenes Bild muss ein Rasterbild innerhalb der Grenzen fuer
 * Abmessungen, Pixelzahl und Einzelbilder sein (ImageBombGuard, Fund G2 der
 * Sicherheitspruefung vom 21.12.2026). Assert\File prueft nur Dateigroesse und
 * MIME-Typ — ein PNG von wenigen hundert Kilobyte kann 100 Megapixel haben.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class SafeImage extends Constraint
{
    public string $message = '{{ reason }}';

    public function __construct(?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }

    public function validatedBy(): string
    {
        return SafeImageValidator::class;
    }
}
