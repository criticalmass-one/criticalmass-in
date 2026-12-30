<?php declare(strict_types=1);

namespace App\Security\Authorization\Voter;

use App\Criticalmass\Visibility\ContentPlace;
use App\Entity\Post;
use App\Entity\User;

class PostVoter extends AbstractVoter
{
    /**
     * Wie bei neuen Antworten (Thread::isOpenForPosts(), isLocked()): Was
     * zurueckgezogen, entfernt oder geschlossen ist, aendern nur noch Admins.
     */
    protected function canEdit(Post $post, User $user): bool
    {
        if ($user->hasRole('ROLE_ADMIN')) {
            return true;
        }

        if ($user !== $post->getUser() || !$post->getEnabled() || !ContentPlace::isOpen($post)) {
            return false;
        }

        $thread = $post->getThread();

        return null === $thread || ($thread->isOpenForPosts() && !$thread->isLocked());
    }

    /**
     * Der erste Beitrag traegt das Thema — er laesst sich nicht einzeln zurueckziehen,
     * sonst bliebe ein Thema ohne Anfang stehen. Dafuer gibt es das Loeschen des Themas.
     */
    protected function canDelete(Post $post, User $user): bool
    {
        $thread = $post->getThread();

        if (null !== $thread && $thread->getFirstPost() === $post) {
            return false;
        }

        return $user === $post->getUser() || $user->hasRole('ROLE_ADMIN');
    }
}
