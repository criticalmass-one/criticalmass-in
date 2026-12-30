<?php declare(strict_types=1);

namespace App\Security\Authorization\Voter;

use App\Entity\CityCycle;
use App\Entity\User;

class CityCycleVoter extends AbstractVoter
{
    /**
     * Zyklen pflegt jedes Konto (Wiki-Prinzip). Was die Administration beendet
     * hat, aendert nur sie und loest nur sie wieder aus.
     */
    protected function canEdit(CityCycle $cityCycle, User $user): bool
    {
        return !$cityCycle->isEndedByModeration() || $user->hasRole('ROLE_ADMIN');
    }

    /**
     * Auch ein kuenftiges Enddatum der Administration ist fest; vorher beendet den
     * Zyklus nur sie.
     */
    protected function canDisable(CityCycle $cityCycle, User $user): bool
    {
        return !$cityCycle->isDisabledByModeration() || $user->hasRole('ROLE_ADMIN');
    }
}
