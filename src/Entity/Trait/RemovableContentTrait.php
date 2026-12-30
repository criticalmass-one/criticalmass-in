<?php declare(strict_types=1);

namespace App\Entity\Trait;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Wann ein Track oder Foto entfernt wurde und wann seine Dateien samt Geodaten
 * endgueltig geloescht wurden (#1713).
 *
 * `removedAt` steht nur bei geloeschten Inhalten. Nur Ausgeblendetes
 * (`enabled = false`) bleibt samt Dateien stehen, egal wer es ausgeblendet hat.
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

    /** Startet die Frist oder beendet sie; ein schon geloeschter Inhalt behaelt seine. */
    private function noteDeletion(bool $deleted): void
    {
        if (!$deleted) {
            $this->removedAt = null;
        } elseif (!($this->deleted ?? false) || null === $this->removedAt) {
            $this->removedAt = self::now();
        }
    }

    private static function now(): \DateTime
    {
        return new \DateTime('@' . time());
    }
}
