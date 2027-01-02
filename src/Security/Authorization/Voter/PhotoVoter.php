<?php declare(strict_types=1);

namespace App\Security\Authorization\Voter;

use App\Entity\Photo;
use App\Entity\User;

class PhotoVoter extends AbstractVoter
{
    protected function canView(Photo $photo, User $user, bool $isAdmin): bool
    {
        return true;
    }

    protected function canUpload(Photo $photo, User $user, bool $isAdmin): bool
    {
        return true;
    }

    protected function canEdit(Photo $photo, User $user, bool $isAdmin): bool
    {
        if ($isAdmin) {
            return true;
        }

        if ($user === $photo->getUser()) {
            return true;
        }

        return false;
    }
}
