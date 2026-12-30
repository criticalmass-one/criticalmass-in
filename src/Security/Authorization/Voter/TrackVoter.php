<?php declare(strict_types=1);

namespace App\Security\Authorization\Voter;

use App\Entity\Track;
use App\Entity\User;

class TrackVoter extends AbstractVoter
{
    protected function canView(Track $track, User $user, bool $isAdmin): bool
    {
        return $this->isOwnerOrAdmin($track, $user, $isAdmin);
    }

    protected function canDownload(Track $track, User $user, bool $isAdmin): bool
    {
        return $this->isOwnerOrAdmin($track, $user, $isAdmin);
    }

    protected function canApprove(Track $track, User $user, bool $isAdmin): bool
    {
        return $this->canEdit($track, $user, $isAdmin);
    }

    /** Einen geloeschten Track kann das Konto noch ansehen und herunterladen, aber nicht mehr aendern. */
    protected function canEdit(Track $track, User $user, bool $isAdmin): bool
    {
        return $this->isOwnerOrAdmin($track, $user, $isAdmin) && (!$track->getDeleted() || $isAdmin);
    }

    /** Was die Administration ausgeblendet hat, blendet nur sie wieder ein. */
    protected function canToggle(Track $track, User $user, bool $isAdmin): bool
    {
        return $this->canEdit($track, $user, $isAdmin) && ($isAdmin || $track->getEnabled() || !$track->isHiddenByModeration());
    }

    private function isOwnerOrAdmin(Track $track, User $user, bool $isAdmin): bool
    {
        if ($isAdmin) {
            return true;
        }

        if ($user === $track->getUser()) {
            return true;
        }

        return false;
    }
}
