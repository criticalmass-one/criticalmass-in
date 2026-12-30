<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Mcp\Support\EntityResolver;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileReleaser;
use App\OAuth2\OAuthScope;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Write-Tool: löscht ein Social-Network-Profil (per ID) samt seiner Feed-Items
 * (deren FK auf das Profil ist NOT NULL, daher werden sie zuerst entfernt).
 */
final class DeleteSocialProfileTool implements McpToolInterface
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly FeedsProfileReleaser $feedsProfileReleaser,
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

        $this->feedsProfileReleaser->disable($profile);
        $this->registry->getManager()->flush();

        return json_encode(['status' => 'ok', 'disabledProfileId' => $profile->getId()], JSON_THROW_ON_ERROR);
    }
}
