<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Criticalmass\SocialNetwork\ProfileWriteException;
use App\Criticalmass\SocialNetwork\ProfileWriter;
use App\Entity\SocialNetworkProfile;
use App\Mcp\Support\EntityResolver;
use App\Mcp\Support\McpActor;
use App\OAuth2\OAuthScope;
use App\Serializer\CriticalSerializerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Write-Tool: spiegelt PUT /api/{citySlug}/socialnetwork-profiles.
 */
final class CreateSocialProfileTool extends AbstractWriteTool
{
    public function __construct(
        ManagerRegistry $registry,
        CriticalSerializerInterface $serializer,
        ValidatorInterface $validator,
        McpActor $actor,
        private readonly EntityResolver $resolver,
        private readonly NetworkManagerInterface $networkManager,
        private readonly ProfileWriter $profileWriter,
    ) {
        parent::__construct($registry, $serializer, $validator, $actor);
    }

    public function name(): string
    {
        return 'create_social_profile';
    }

    public function description(): string
    {
        return 'Legt ein Social-Network-Profil für eine Stadt an. `feeds_sync` in der Antwort sagt, ob es auch zum Abruf angemeldet ist (ok oder failed).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'citySlug' => ['type' => 'string', 'description' => 'Slug der Stadt.'],
                'profile' => [
                    'type' => 'object',
                    'description' => 'Profil-Felder (api-write), z. B. network, identifier.',
                ],
            ],
            'required' => ['citySlug', 'profile'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::SocialNetworkWrite;
    }

    public function call(array $arguments): string
    {
        $city = $this->resolver->city((string) ($arguments['citySlug'] ?? ''));

        /** @var SocialNetworkProfile $profile */
        $profile = $this->deserialize(\is_array($arguments['profile'] ?? null) ? $arguments['profile'] : [], SocialNetworkProfile::class);
        $profile
            ->setCity($city)
            ->setCreatedBy($this->actor->user())
            ->setCreatedAt(new \DateTime());

        if (!$this->networkManager->hasNetwork((string) $profile->getNetwork())) {
            throw new McpToolException('profile.network ist kein bekanntes Netzwerk.');
        }

        $this->validateEntity($profile);

        try {
            $feedsSynced = $this->profileWriter->create($profile, $this->actor->user());
        } catch (ProfileWriteException $exception) {
            throw new McpToolException($exception->getMessage(), previous: $exception);
        }

        $data = json_decode($this->serializer->serialize($profile, 'json', ['groups' => ['socialnetwork-profile', SocialNetworkProfile::INTERNAL_GROUP]]), true, flags: JSON_THROW_ON_ERROR);

        return json_encode($data + ['feeds_sync' => $feedsSynced ? 'ok' : 'failed'], JSON_THROW_ON_ERROR);
    }
}
