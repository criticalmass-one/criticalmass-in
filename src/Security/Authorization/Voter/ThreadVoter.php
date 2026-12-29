<?php declare(strict_types=1);

namespace App\Security\Authorization\Voter;

use App\Entity\Thread;
use App\Entity\User;

class ThreadVoter extends AbstractVoter
{
    /**
     * Wer das Thema eröffnet hat, darf seinen Titel ändern, solange es offen ist
     * (wie PostVoter::canEdit()). Danach nur noch Admins.
     */
    protected function canEdit(Thread $thread, User $user): bool
    {
        if ($user->hasRole('ROLE_ADMIN')) {
            return true;
        }

        return $this->isOpener($thread, $user) && $thread->isOpenForPosts() && !$thread->isLocked();
    }

    /**
     * Schließen und Anheften sind Moderation und bleiben der Administration vorbehalten.
     */
    protected function canLock(Thread $thread, User $user): bool
    {
        return $user->hasRole('ROLE_ADMIN');
    }

    protected function canPin(Thread $thread, User $user): bool
    {
        return $user->hasRole('ROLE_ADMIN');
    }

    /**
     * Ein Thema in ein anderes Forum zu schieben ist eine Aufräumarbeit der Administration.
     */
    protected function canMove(Thread $thread, User $user): bool
    {
        return $user->hasRole('ROLE_ADMIN');
    }

    /**
     * Ein ganzes Thema zurückzuziehen darf, wer es eröffnet hat — und jeder Admin.
     */
    protected function canDelete(Thread $thread, User $user): bool
    {
        return $user->hasRole('ROLE_ADMIN') || $this->isOpener($thread, $user);
    }

    /**
     * Erkennbar am Autor des ersten Beitrags.
     */
    private function isOpener(Thread $thread, User $user): bool
    {
        $firstPost = $thread->getFirstPost();

        return null !== $firstPost && $user === $firstPost->getUser();
    }
}
