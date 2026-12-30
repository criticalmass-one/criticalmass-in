<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\Moderation\LockedChange;
use App\Entity\CityCycle;
use App\Mcp\Support\EntityResolver;
use App\Mcp\Support\McpActor;
use App\OAuth2\OAuthScope;
use App\Repository\CityCycleRepository;
use App\Serializer\CriticalSerializerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Write-Tool: spiegelt POST /api/{citySlug}/cycles/{cycleId} (Cycle bearbeiten).
 */
final class UpdateCycleTool extends AbstractWriteTool
{
    public function __construct(
        ManagerRegistry $registry,
        CriticalSerializerInterface $serializer,
        ValidatorInterface $validator,
        McpActor $actor,
        private readonly EntityResolver $resolver,
        private readonly CityCycleRepository $cityCycleRepository,
        private readonly LockedChange $lockedChange,
    ) {
        parent::__construct($registry, $serializer, $validator, $actor);
    }

    public function name(): string
    {
        return 'update_cycle';
    }

    public function description(): string
    {
        return 'Aktualisiert einen bestehenden Termin-Zyklus einer Stadt.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'citySlug' => ['type' => 'string', 'description' => 'Slug der Stadt.'],
                'cycleId' => ['type' => 'integer', 'description' => 'ID des Cycles.'],
                'cycle' => [
                    'type' => 'object',
                    'description' => 'Zu ändernde Cycle-Felder (api-write).',
                ],
            ],
            'required' => ['citySlug', 'cycleId', 'cycle'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::CycleWrite;
    }

    public function call(array $arguments): string
    {
        $city = $this->resolver->city((string) ($arguments['citySlug'] ?? ''));
        $cycle = $this->cityCycleRepository->find((int) ($arguments['cycleId'] ?? 0));

        if (null === $cycle || $cycle->getCity()?->getId() !== $city->getId()) {
            throw new McpToolException('Cycle nicht gefunden oder gehört nicht zu dieser Stadt.');
        }

        $this->lockedChange->apply($cycle, function () use ($cycle, $arguments): void {
            $previousValidUntil = null === $cycle->getValidUntil() ? null : clone $cycle->getValidUntil();
            $this->deserializeInto(\is_array($arguments['cycle'] ?? null) ? $arguments['cycle'] : [], $cycle);
            $cycle->setUpdatedAt(new \DateTime());
            $cycle->setUser($this->actor->user());

            $this->validateEntity($cycle);
            $cycle->recordModeration($previousValidUntil);
            $this->flush();
        });

        return $this->serializer->serialize($cycle, 'json', ['groups' => CityCycle::API_GROUPS]);
    }
}
