<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Entity\Photo;
use App\Entity\User;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Blendet Fotos ein und aus und merkt sich, ob die Moderation das war.
 *
 * Moderation und Hochladende teilen sich die Flags `enabled` und `deleted`.
 * Ohne Unterscheidung konnte der Hochladende ein von der Moderation
 * ausgeblendetes Foto einfach wieder einschalten, noch bevor es endgueltig
 * geloescht war (F25). Seit `hiddenByModeration` hebt das nur noch die
 * Moderation selbst auf.
 *
 * Moderation ist, wer Administrator ist oder als eigener Dienst schreibt, und
 * dabei ein fremdes Foto ausblendet. Blendet ein Administrator sein eigenes Foto
 * aus, bleibt es seine Entscheidung als Hochladender.
 *
 * Die Dateien raeumt PhotoVisibilityListener nach dem Flush weg.
 */
class PhotoVisibilityChanger
{
    /**
     * @throws AccessDeniedException wenn ein Hochladender eine Moderationsentscheidung umkehren will
     */
    public function setEnabled(Photo $photo, bool $enabled, ?User $actor, bool $moderator): void
    {
        if ($enabled === $photo->isEnabled()) {
            $this->confirmHiding($photo, !$enabled, $actor, $moderator);

            return;
        }

        if ($enabled) {
            $this->denyUnlessMayRevert($photo, $moderator);
            $photo->setEnabled(true);
            $this->clearModerationIfVisible($photo, $moderator);

            return;
        }

        $photo->setEnabled(false);
        $this->markModeration($photo, $actor, $moderator);

        // Blendet jemand sein eigenes Foto aus, laeuft die Loeschfrist (#1713). Was die
        // Moderation nur ausblendet, wird noch geprueft und bleibt.
        if (self::isOwner($photo, $actor)) {
            $photo->markHiddenByOwner();
        }
    }

    /**
     * @throws AccessDeniedException wenn ein Hochladender eine Moderationsentscheidung umkehren will
     */
    public function setDeleted(Photo $photo, bool $deleted, ?User $actor, bool $moderator): void
    {
        if ($deleted === $photo->isDeleted()) {
            $this->confirmHiding($photo, $deleted, $actor, $moderator);

            return;
        }

        if (!$deleted) {
            $this->denyUnlessMayRevert($photo, $moderator);
            $photo->setDeleted(false);
            $this->clearModerationIfVisible($photo, $moderator);

            return;
        }

        $photo->setDeleted(true);
        $this->markModeration($photo, $actor, $moderator);
    }

    public function mayReveal(Photo $photo, bool $moderator): bool
    {
        // Ohne Dateien gibt es nichts mehr einzublenden.
        return !$photo->isPurged() && ($moderator || !$photo->isHiddenByModeration());
    }

    private function denyUnlessMayRevert(Photo $photo, bool $moderator): void
    {
        if (!$this->mayReveal($photo, $moderator)) {
            throw new AccessDeniedException($photo->isPurged() ? 'The files of this photo have been deleted.' : 'This photo was hidden by the moderation.');
        }
    }

    /** Blendet die Moderation aus, was schon ausgeblendet ist, gilt ab da ihre Entscheidung. */
    private function confirmHiding(Photo $photo, bool $hiding, ?User $actor, bool $moderator): void
    {
        if ($hiding) {
            $this->markModeration($photo, $actor, $moderator);
        }
    }

    private function markModeration(Photo $photo, ?User $actor, bool $moderator): void
    {
        if ($moderator && !self::isOwner($photo, $actor)) {
            $photo->setHiddenByModeration(true);
        }
    }

    private static function isOwner(Photo $photo, ?User $actor): bool
    {
        return null !== $actor && null !== $photo->getUser() && $actor->getId() === $photo->getUser()->getId();
    }

    private function clearModerationIfVisible(Photo $photo, bool $moderator): void
    {
        if ($moderator && $photo->isEnabled() && !$photo->isDeleted()) {
            $photo->setHiddenByModeration(false);
        }
    }
}
