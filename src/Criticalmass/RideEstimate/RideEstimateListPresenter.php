<?php declare(strict_types=1);

namespace App\Criticalmass\RideEstimate;

use App\Entity\RideEstimate;
use App\Entity\User;

/**
 * Eintraege der Schaetzungsliste (API und MCP).
 *
 * Oeffentlich steht nur, was fuer die Teilnehmerzahl noetig ist: Wert, Zeit,
 * Quelle und die ID. Genauer Standort und Benutzername verrieten sonst, wer sich
 * wann wo aufgehalten hat (F29). Beides sehen nur der Verfasser selbst,
 * Administratoren und die eigenen Dienste bzw. API-Tokens mit estimate:read.
 * Kein Abnehmer im Workspace braucht die Koordinaten der Liste.
 */
final class RideEstimateListPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function present(RideEstimate $estimate, bool $detailed): array
    {
        $entry = [
            'id' => $estimate->getId(),
            'estimation' => $estimate->getEstimatedParticipants(),
            'dateTime' => $estimate->getDateTime()->format(\DateTimeInterface::ATOM),
            'source' => $estimate->getSource(),
        ];

        if (!$detailed) {
            return $entry;
        }

        return $entry + [
            'latitude' => $estimate->getLatitude(),
            'longitude' => $estimate->getLongitude(),
            'user' => $estimate->getUser()?->getUsername(),
        ];
    }

    public static function isOwnEstimate(RideEstimate $estimate, ?User $viewer): bool
    {
        return null !== $viewer
            && null !== $viewer->getId()
            && $estimate->getUser()?->getId() === $viewer->getId();
    }
}
