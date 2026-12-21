<?php declare(strict_types=1);

namespace App\Security\Authorization\Voter;

use App\Entity\SocialNetworkProfile;
use App\Entity\User;

/**
 * Social-Media-Profile aendern oder abschalten darf nur, wer sie angelegt hat, das
 * Konto, zu dem ein Profil gehoert, und die Administration (F10).
 *
 * Anders als Staedte und Touren hängt an einem Profil ein bezahlter Abruf bei feeds:
 * Abschalten loest das Profil dort, Aendern biegt die Adresse um, auf die der Knopf
 * an der Stadt verweist. Profile ohne bekannten Ersteller (Altbestand) pflegt nur
 * noch die Administration.
 */
class SocialNetworkProfileVoter extends AbstractVoter
{
    protected function canEdit(SocialNetworkProfile $profile, User $user): bool
    {
        return $this->isOwnerOrAdmin($profile, $user);
    }

    protected function canDisable(SocialNetworkProfile $profile, User $user): bool
    {
        return $this->isOwnerOrAdmin($profile, $user);
    }

    private function isOwnerOrAdmin(SocialNetworkProfile $profile, User $user): bool
    {
        if ($user->hasRole('ROLE_ADMIN')) {
            return true;
        }

        if (null !== $profile->getCreatedBy() && $profile->getCreatedBy()->getId() === $user->getId()) {
            return true;
        }

        return null !== $profile->getUser() && $profile->getUser()->getId() === $user->getId();
    }
}
