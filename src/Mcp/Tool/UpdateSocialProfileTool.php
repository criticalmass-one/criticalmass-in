<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Criticalmass\SocialNetwork\ProfileWriteException;
use App\Criticalmass\SocialNetwork\ProfileWriter;
use App\Entity\SocialNetworkProfile;
use App\Mcp\Support\McpActor;
use App\OAuth2\OAuthScope;
use App\Serializer\CriticalSerializerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Write-Tool: spiegelt POST /api/{citySlug}/socialnetwork-profiles/{id}.
 */
final class UpdateSocialProfileTool extends AbstractWriteTool
{
    public function __construct(
        ManagerRegistry $registry,
        CriticalSerializerInterface $serializer,
        ValidatorInterface $validator,
        McpActor $actor,
        private readonly NetworkManagerInterface $networkManager,
        private readonly ProfileWriter $profileWriter,
    ) {
        parent::__construct($registry, $serializer, $validator, $actor);
    }

    public function name(): string
    {
        return 'update_social_profile';
    }

    public function description(): string
    {
        return 'Aktualisiert ein bestehendes Social-Network-Profil.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'profileId' => ['type' => 'integer', 'description' => 'ID des Profils.'],
                'profile' => [
                    'type' => 'object',
                    'description' => 'Zu ändernde Profil-Felder (api-write).',
                ],
            ],
            'required' => ['profileId', 'profile'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::SocialNetworkWrite;
    }

    public function call(array $arguments): string
    {
        $profile = $this->registry->getRepository(SocialNetworkProfile::class)->find((int) ($arguments['profileId'] ?? 0));

        if (!$profile instanceof SocialNetworkProfile) {
            throw new McpToolException('Social-Network-Profil nicht gefunden.');
        }

        try {
            $this->profileWriter->update($profile, $this->actor->user(), function () use ($arguments, $profile): bool {
                $this->deserializeInto(\is_array($arguments['profile'] ?? null) ? $arguments['profile'] : [], $profile);

                if (!$this->networkManager->hasNetwork((string) $profile->getNetwork())) {
                    throw new McpToolException('profile.network ist kein bekanntes Netzwerk.');
                }

                $this->validateEntity($profile);

                return true;
            });
        } catch (ProfileWriteException $exception) {
            throw new McpToolException($exception->getMessage(), previous: $exception);
        }

        return $this->serializer->serialize($profile, 'json', ['groups' => ['socialnetwork-profile', SocialNetworkProfile::INTERNAL_GROUP]]);
    }
}
