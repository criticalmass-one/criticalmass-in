<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\Forum\ContentWithdrawal;
use App\Mcp\Support\EntityResolver;
use App\OAuth2\OAuthScope;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Write-Tool: zieht einen Forenbeitrag zurück (per ID), wie Webseite und API-Tokens.
 */
final class DeletePostTool implements McpToolInterface
{
    public function __construct(
        private readonly EntityResolver $resolver,
        private readonly ManagerRegistry $registry,
        private readonly ContentWithdrawal $contentWithdrawal,
        private readonly Security $security,
    ) {
    }

    public function name(): string
    {
        return 'delete_post';
    }

    public function description(): string
    {
        return 'Zieht einen Forenbeitrag zurück (per ID): Er wird ausgeblendet, nicht gelöscht.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'postId' => ['type' => 'integer', 'description' => 'ID des Posts.'],
            ],
            'required' => ['postId'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::PostWrite;
    }

    public function call(array $arguments): string
    {
        if (!isset($arguments['postId']) || !is_numeric($arguments['postId'])) {
            throw new McpToolException('postId ist erforderlich und muss eine Zahl sein.');
        }

        $post = $this->resolver->post((int) $arguments['postId']);

        // Wie auf der Webseite: Der erste Beitrag traegt das Thema und laesst
        // sich nicht einzeln zurueckziehen (PostVoter).
        if (!$this->security->isGranted('delete', $post)) {
            throw new McpToolException('Dieser Beitrag lässt sich nicht einzeln zurückziehen.');
        }

        $this->contentWithdrawal->withdrawPost($post);
        $this->registry->getManager()->flush();

        return json_encode(['status' => 'ok', 'disabledPostId' => $post->getId()], JSON_THROW_ON_ERROR);
    }
}
