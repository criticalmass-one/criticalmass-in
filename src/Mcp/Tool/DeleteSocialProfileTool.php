<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\SocialNetwork\ProfileWriteException;
use App\Criticalmass\SocialNetwork\ProfileWriter;
use App\Mcp\Support\EntityResolver;
use App\Mcp\Support\McpActor;
use App\OAuth2\OAuthScope;

/**
 * Write-Tool: schaltet ein Social-Network-Profil ab (per ID) und löst es bei feeds.
 */
final class DeleteSocialProfileTool implements McpToolInterface
{
    public function __construct(
        private readonly ProfileWriter $profileWriter,
        private readonly McpActor $actor,
        private readonly EntityResolver $resolver,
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

        $profile = $this->resolver->socialNetworkProfile((int) $arguments['profileId']);

        try {
            $this->profileWriter->disable($profile, $this->actor->user());
        } catch (ProfileWriteException $exception) {
            throw new McpToolException($exception->getMessage(), previous: $exception);
        }

        return json_encode(['status' => 'ok', 'disabledProfileId' => $profile->getId()], JSON_THROW_ON_ERROR);
    }
}
