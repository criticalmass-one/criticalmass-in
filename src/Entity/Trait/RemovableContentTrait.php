<?php declare(strict_types=1);

namespace App\Entity\Trait;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Wann ein Track oder Foto entfernt wurde und wann seine Dateien samt Geodaten
 * endgueltig geloescht wurden (#1713).
 *
 * `removedAt` steht nur bei Inhalten, die eindeutig der Eigentuemer ausgeblendet
 * oder jemand geloescht hat. `enabled = false` allein genuegt nicht: Das setzen auch
 * der Upload (ersetzte Strava-Tracks) und die Moderation waehrend einer Pruefung.
 * Ohne `removedAt` loescht der naechtliche Lauf nichts.
 */
trait RemovableContentTrait
{
    #[ORM\Column(name: 'removed_at', type: 'datetime', nullable: true)]
    #[Ignore]
    protected ?\DateTime $removedAt = null;

    #[ORM\Column(name: 'purged_at', type: 'datetime', nullable: true)]
    #[Ignore]
    protected ?\DateTime $purgedAt = null;

    #[Ignore]
    public function getRemovedAt(): ?\DateTime
    {
        return $this->removedAt;
    }

    #[Ignore]
    public function getPurgedAt(): ?\DateTime
    {
        return $this->purgedAt;
    }

    #[Ignore]
    public function isPurged(): bool
    {
        return null !== $this->purgedAt;
    }

    /** Startet die Frist; ein schon geloeschter Inhalt behaelt seine. */
    public function markHiddenByOwner(): static
    {
        if (!($this->deleted ?? false)) {
            $this->removedAt = self::now();
        }

        return $this;
    }

    private function noteDeletion(bool $deleted): void
    {
        if (!$deleted) {
            $this->removedAt = null;
        } elseif (!($this->deleted ?? false) || null === $this->removedAt) {
            $this->removedAt = self::now();
        }
    }

    private function noteActivation(bool $enabled): void
    {
        if ($enabled && !($this->deleted ?? false)) {
            $this->removedAt = null;
        }
    }

    private static function now(): \DateTime
    {
        return new \DateTime('@' . time());
    }
}
