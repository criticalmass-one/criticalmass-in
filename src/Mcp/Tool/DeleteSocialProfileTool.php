<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\SocialNetwork\ProfileWriteException;
use App\Criticalmass\SocialNetwork\ProfileWriter;
use App\Entity\SocialNetworkProfile;
use App\Mcp\Support\McpActor;
use App\OAuth2\OAuthScope;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Write-Tool: schaltet ein Social-Network-Profil ab (per ID) und löst es bei feeds.
 */
final class DeleteSocialProfileTool implements McpToolInterface
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly ProfileWriter $profileWriter,
        private readonly McpActor $actor,
    ) {
    }

    public function name(): string
    {
        return 'delete_social_profile';
    }

    public function description(): string
    {
        return 'Schaltet ein Social-Network-Profil ab (per ID) und löst es bei feeds. Gelöscht wird es nicht.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'profileId' => ['type' => 'integer', 'description' => 'ID des Social-Network-Profils.'],
            ],
            'required' => ['profileId'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::SocialNetworkWrite;
    }

    public function call(array $arguments): string
    {
        if (!isset($arguments['profileId']) || !is_numeric($arguments['profileId'])) {
            throw new McpToolException('profileId ist erforderlich und muss eine Zahl sein.');
        }

        $manager = $this->registry->getManager();
        $profile = $manager->getRepository(SocialNetworkProfile::class)->find((int) $arguments['profileId']);

        if (null === $profile) {
            throw new McpToolException(sprintf('Kein Social-Network-Profil mit der ID %d gefunden.', (int) $arguments['profileId']));
        }

        try {
            $this->profileWriter->disable($profile, $this->actor->user());
        } catch (ProfileWriteException $exception) {
            throw new McpToolException($exception->getMessage(), previous: $exception);
        }

        return json_encode(['status' => 'ok', 'disabledProfileId' => $profile->getId()], JSON_THROW_ON_ERROR);
    }
}
