<?php declare(strict_types=1);

namespace App\Security\Authorization\Voter;

use App\Entity\Ride;
use App\Entity\User;

class RideVoter extends AbstractVoter
{
    /**
     * Absagen und wieder einschalten darf jedes Konto (Wiki-Prinzip). Was die
     * Administration abgesagt hat, schaltet nur sie wieder ein.
     */
    protected function canEnable(Ride $ride, User $user): bool
    {
        return !$ride->isDisabledByModeration() || $user->hasRole('ROLE_ADMIN');
    }
}
