<?php declare(strict_types=1);

namespace App\Criticalmass\RideEstimate;

use App\Entity\RideEstimate;
use App\Entity\User;

/**
 * Eintraege der Schaetzungsliste (API und MCP).
 *
 * Oeffentlich steht nur, was fuer die Teilnehmerzahl noetig ist: Wert, Zeit,
 * Quelle und die ID. Standort und Benutzername sehen der Verfasser selbst,
 * Administratoren, die eigenen Dienste und API-Tokens mit estimate:read.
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
