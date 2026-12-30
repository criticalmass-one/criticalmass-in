<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\Image\HiddenPhoto\PhotoVisibilityChanger;
use App\Criticalmass\Image\PhotoUpdate\LockedPhotoUpdater;
use App\Mcp\Support\EntityResolver;
use App\Entity\Photo;
use App\Entity\User;
use App\OAuth2\OAuthScope;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Write-Tool: löscht ein Foto (Soft-Delete via deleted-Flag).
 */
final class DeletePhotoTool implements McpToolInterface
{
    public function __construct(
        private readonly EntityResolver $resolver,
        private readonly LockedPhotoUpdater $photoUpdater,
        // Schreib-Scopes bekommen ueber MCP nur Administratoren: Was sie an
        // fremden Fotos ausblenden, gilt als Moderationsentscheidung (F25); bei
        // eigenen bleibt es ihre Entscheidung als Hochladende. Die
        // Liip-Fassungen raeumt PhotoVisibilityListener nach dem Flush weg (F16).
        private readonly PhotoVisibilityChanger $visibilityChanger,
        private readonly Security $security,
    ) {
    }

    public function name(): string
    {
        return 'delete_photo';
    }

    public function description(): string
    {
        return 'Löscht ein Foto (Soft-Delete). Das Foto bleibt erhalten, wird aber als gelöscht markiert.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'photoId' => ['type' => 'integer', 'description' => 'ID des Fotos.'],
            ],
            'required' => ['photoId'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::PhotoWrite;
    }

    public function call(array $arguments): string
    {
        if (!isset($arguments['photoId']) || !is_numeric($arguments['photoId'])) {
            throw new McpToolException('photoId ist erforderlich und muss eine Zahl sein.');
        }

        $photo = $this->resolver->photo((int) $arguments['photoId']);
        $this->photoUpdater->update($photo, fn (Photo $photo) => $this->visibilityChanger->setDeleted($photo, true, $this->actor(), true));

        return json_encode(['status' => 'ok', 'deletedPhotoId' => $photo->getId()], JSON_THROW_ON_ERROR);
    }

    private function actor(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
