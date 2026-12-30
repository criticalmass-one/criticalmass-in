<?php declare(strict_types=1);

namespace App\Validator\Constraint;

use App\Validator\AvailableUsernameValidator;
use Symfony\Component\Validator\Constraint;

/**
 * Ein neuer oder geaenderter Benutzername darf kein bestehendes Konto
 * nachahmen (F36). Unveraenderte Namen prueft der Validator nicht, damit
 * Konten mit Bestandsdubletten ihr Profil weiter bearbeiten koennen.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class AvailableUsername extends Constraint
{
    public string $takenMessage = 'Dieser Benutzername ist bereits vergeben.';
    public string $reservedMessage = 'Dieser Benutzername ist reserviert.';
    public string $invisibleMessage = 'Dieser Benutzername enthält unsichtbare Zeichen.';
    public string $confusableMessage = 'Dieser Benutzername mischt Schriftzeichen, die sich zum Verwechseln ähneln.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }

    public function validatedBy(): string
    {
        return AvailableUsernameValidator::class;
    }
}
