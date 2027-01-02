<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Mcp\Support\EntityResolver;
use App\Criticalmass\Participation\Manager\ParticipationManagerInterface;
use App\OAuth2\OAuthScope;

/**
 * Write-Tool: meldet die Teilnahme des authentifizierten Users an einem Ride.
 * Der User stammt aus dem OAuth2-Token (Security-Context); der
 * ParticipationManager liest ihn intern aus dem TokenStorage.
 */
final class SetParticipationTool implements McpToolInterface
{
    private const STATUSES = ['yes', 'maybe', 'no'];

    public function __construct(
        private readonly EntityResolver $resolver,
        private readonly ParticipationManagerInterface $participationManager,
    ) {
    }

    public function name(): string
    {
        return 'set_participation';
    }

    public function description(): string
    {
        return 'Meldet die eigene Teilnahme an einem Ride: "yes", "maybe" oder "no".';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'citySlug' => [
                    'type' => 'string',
                    'description' => 'Slug der Stadt, z. B. "hamburg".',
                ],
                'rideIdentifier' => [
                    'type' => 'string',
                    'description' => 'Datum des Rides (YYYY-MM-DD) oder dessen Slug.',
                ],
                'status' => [
                    'type' => 'string',
                    'enum' => self::STATUSES,
                    'description' => 'Teilnahmestatus.',
                ],
            ],
            'required' => ['citySlug', 'rideIdentifier', 'status'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::ParticipationWrite;
    }

    public function call(array $arguments): string
    {
        $status = (string) ($arguments['status'] ?? '');

        if (!in_array($status, self::STATUSES, true)) {
            throw new McpToolException('status muss "yes", "maybe" oder "no" sein.');
        }

        $ride = $this->resolver->ride((string) ($arguments['citySlug'] ?? ''), (string) ($arguments['rideIdentifier'] ?? ''));

        if (!$ride->acceptsParticipation() && 'no' !== $status) {
            throw new McpToolException('Für diese Tour kannst du nicht zusagen.');
        }

        $this->participationManager->participate($ride, $status);

        return json_encode([
            'status' => 'ok',
            'ride' => $ride->getTitle() ?? $ride->getDateTime()?->format('Y-m-d'),
            'participation' => $status,
        ], JSON_THROW_ON_ERROR);
    }
}
