<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\RideEstimate\RideEstimateListPresenter;
use App\Entity\User;
use App\Mcp\Support\EntityResolver;
use App\OAuth2\OAuthScope;
use App\Repository\RideEstimateRepository;
use League\Bundle\OAuth2ServerBundle\Security\Authentication\Token\OAuth2Token;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Read-Tool: listet die Teilnehmerzahl-Schätzungen eines Rides inkl. ihrer IDs.
 * Die IDs werden von update_ride_estimate / delete_ride_estimate benötigt.
 *
 * Standort und Benutzername stehen nur bei eigenen Schätzungen in der Antwort
 * (F29), wie bei GET /api/{city}/{ride}/estimates.
 *
 * Fremde Schätzungen mit Details gibt es nur für Administratoren, deren Token
 * zusätzlich estimate:write trägt. Das league-Bundle überträgt die Rollen des
 * Kontos auf jedes OAuth-Token; ROLE_ADMIN allein hieße, dass jeder Client, dem
 * ein Admin nur „Termine und Rides lesen“ erlaubt hat, Ort und Verfasser aller
 * Schätzungen bekäme. estimate:write erlaubt einem Admin ohnehin, jede Schätzung
 * zu ändern und zu löschen (McpController::grantedScopes()). Ein API-Token
 * erbt die Admin-Rolle ebenfalls nicht, dort braucht es estimate:read.
 */
final class ListRideEstimatesTool implements McpToolInterface
{
    public function __construct(
        private readonly EntityResolver $resolver,
        private readonly RideEstimateRepository $repository,
        private readonly Security $security,
    ) {
    }

    public function name(): string
    {
        return 'list_ride_estimates';
    }

    public function description(): string
    {
        return 'Listet alle Teilnehmerzahl-Schätzungen eines Rides mit ihren IDs.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'citySlug' => ['type' => 'string', 'description' => 'Slug der Stadt.'],
                'rideIdentifier' => ['type' => 'string', 'description' => 'Ride-Datum (YYYY-MM-DD) oder -Slug.'],
            ],
            'required' => ['citySlug', 'rideIdentifier'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::RideRead;
    }

    public function call(array $arguments): string
    {
        $ride = $this->resolver->ride((string) ($arguments['citySlug'] ?? ''), (string) ($arguments['rideIdentifier'] ?? ''));

        $viewer = $this->security->getUser();
        $viewer = $viewer instanceof User ? $viewer : null;
        $privileged = $this->mayReadForeignDetails();

        $estimates = [];
        foreach ($this->repository->findEstimatesByRide($ride) as $estimate) {
            $estimates[] = RideEstimateListPresenter::present(
                $estimate,
                $privileged || RideEstimateListPresenter::isOwnEstimate($estimate, $viewer),
            );
        }

        return json_encode(['estimates' => $estimates], JSON_THROW_ON_ERROR);
    }

    private function mayReadForeignDetails(): bool
    {
        $token = $this->security->getToken();

        return $token instanceof OAuth2Token
            && in_array(OAuthScope::EstimateWrite->value, $token->getScopes(), true)
            && $this->security->isGranted('ROLE_ADMIN');
    }
}
