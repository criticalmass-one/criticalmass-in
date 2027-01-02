<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\Statistic\ParticipantEstimateWriter;
use App\Criticalmass\Geo\CoordinatePayload;
use App\Entity\RideEstimate;
use App\Event\RideEstimate\RideEstimateCreatedEvent;
use App\Mcp\Support\EntityResolver;
use App\Mcp\Support\McpActor;
use App\OAuth2\OAuthScope;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Write-Tool: spiegelt POST /api/estimate (Teilnehmerzahl-Schätzung für einen Ride).
 */
final class CreateRideEstimateTool implements McpToolInterface
{
    public function __construct(
        private readonly EntityResolver $resolver,
        private readonly ManagerRegistry $registry,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ParticipantEstimateWriter $estimateWriter,
        private readonly McpActor $actor,
    ) {
    }

    public function name(): string
    {
        return 'create_ride_estimate';
    }

    public function description(): string
    {
        return 'Meldet eine geschätzte Teilnehmerzahl für einen Ride.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'citySlug' => ['type' => 'string', 'description' => 'Slug der Stadt.'],
                'rideIdentifier' => ['type' => 'string', 'description' => 'Ride-Datum (YYYY-MM-DD) oder -Slug.'],
                'estimation' => ['type' => 'integer', 'description' => 'Geschätzte Teilnehmerzahl.', 'minimum' => 0, 'maximum' => RideEstimate::MAX_ESTIMATED_PARTICIPANTS],
                'latitude' => ['type' => 'number', 'description' => 'Optionaler Breitengrad der Schätzung.'],
                'longitude' => ['type' => 'number', 'description' => 'Optionaler Längengrad der Schätzung.'],
                'dateTime' => ['type' => 'string', 'description' => 'Zeitpunkt der Schätzung (ISO 8601, Standard jetzt).'],
            ],
            'required' => ['citySlug', 'rideIdentifier', 'estimation'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::EstimateWrite;
    }

    public function call(array $arguments): string
    {
        $ride = $this->resolver->ride((string) ($arguments['citySlug'] ?? ''), (string) ($arguments['rideIdentifier'] ?? ''));

        if (!is_numeric($arguments['estimation'] ?? null) || (int) $arguments['estimation'] < 0 || (int) $arguments['estimation'] > RideEstimate::MAX_ESTIMATED_PARTICIPANTS) {
            throw new McpToolException(sprintf('estimation muss eine Zahl zwischen 0 und %d sein.', RideEstimate::MAX_ESTIMATED_PARTICIPANTS));
        }

        if ([] !== $errors = CoordinatePayload::errors($arguments)) {
            throw new McpToolException('Validierung fehlgeschlagen: ' . implode(' ', $errors));
        }

        try {
            $dateTime = isset($arguments['dateTime']) ? new \DateTime((string) $arguments['dateTime']) : new \DateTime();
        } catch (\Exception) {
            throw new McpToolException('dateTime ist kein gültiger Zeitpunkt.');
        }

        // Wie bei API-Tokens: je Konto und Ride eine Schätzung, eine zweite ersetzt sie.
        $user = $this->actor->user();
        $fill = static fn (RideEstimate $estimate): RideEstimate => $estimate
            ->setSource($estimate->getId() ? $estimate->getSource() : 'mcp')
            ->setEstimatedParticipants((int) $arguments['estimation'])
            ->setLatitude(isset($arguments['latitude']) ? (float) $arguments['latitude'] : null)
            ->setLongitude(isset($arguments['longitude']) ? (float) $arguments['longitude'] : null)
            ->setDateTime($dateTime);

        if (null !== $user) {
            $estimate = $this->estimateWriter->write($user, $ride, $fill);
        } else {
            $estimate = $fill((new RideEstimate())->setRide($ride));
            $manager = $this->registry->getManager();
            $manager->persist($estimate);
            $manager->flush();

            $this->eventDispatcher->dispatch(new RideEstimateCreatedEvent($estimate), RideEstimateCreatedEvent::NAME);
        }

        return json_encode([
            'status' => 'ok',
            'id' => $estimate->getId(),
            'ride' => $ride->getTitle() ?? $ride->getDateTime()?->format('Y-m-d'),
            'estimation' => (int) $arguments['estimation'],
        ], JSON_THROW_ON_ERROR);
    }
}
