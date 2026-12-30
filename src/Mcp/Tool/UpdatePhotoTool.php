<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\Geo\CoordinatePayload;
use App\Criticalmass\Image\HiddenPhoto\PhotoVisibilityChanger;
use App\Criticalmass\Image\PhotoUpdate\LockedPhotoUpdater;
use App\Mcp\Support\EntityResolver;
use App\Entity\Photo;
use App\Entity\User;
use App\OAuth2\OAuthScope;
use App\Serializer\CriticalSerializerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Write-Tool: aktualisiert die Eigenschaften eines Fotos (per ID):
 * Beschreibung, Sichtbarkeit (enabled), Löschstatus (deleted), Koordinaten.
 */
final class UpdatePhotoTool implements McpToolInterface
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
        private readonly CriticalSerializerInterface $serializer,
        private readonly ValidatorInterface $validator,
    ) {
    }

    public function name(): string
    {
        return 'update_photo';
    }

    public function description(): string
    {
        return 'Aktualisiert ein Foto (per ID): description, enabled, deleted, latitude, longitude.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'photoId' => ['type' => 'integer', 'description' => 'ID des Fotos.'],
                'photo' => [
                    'type' => 'object',
                    'description' => 'Zu ändernde Felder: description, enabled (bool), deleted (bool), latitude, longitude.',
                ],
            ],
            'required' => ['photoId', 'photo'],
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
        $data = \is_array($arguments['photo'] ?? null) ? $arguments['photo'] : [];

        if ([] !== $errors = CoordinatePayload::errors($data)) {
            throw new McpToolException('Validierung fehlgeschlagen: ' . implode(' ', $errors));
        }

        if (array_key_exists('description', $data)) {
            $description = null === $data['description'] ? null : (string) $data['description'];

            if (0 < \count($violations = $this->validator->validatePropertyValue(Photo::class, 'description', $description))) {
                throw new McpToolException(sprintf('photo.description: %s', $violations[0]->getMessage()));
            }

            $data['description'] = $description;
        }

        foreach (['enabled', 'deleted'] as $field) {
            if (array_key_exists($field, $data) && !\is_bool($data[$field])) {
                throw new McpToolException(sprintf('photo.%s muss ein Boolean sein.', $field));
            }
        }

        $this->photoUpdater->update($photo, function (Photo $photo) use ($data): void {
            if (array_key_exists('description', $data)) {
                $photo->setDescription($data['description']);
            }

            if (array_key_exists('enabled', $data)) {
                $this->visibilityChanger->setEnabled($photo, $data['enabled'], $this->actor(), true);
            }

            if (array_key_exists('deleted', $data)) {
                $this->visibilityChanger->setDeleted($photo, $data['deleted'], $this->actor(), true);
            }

            if (array_key_exists('latitude', $data)) {
                $photo->setLatitude(null === $data['latitude'] ? null : (float) $data['latitude']);
            }

            if (array_key_exists('longitude', $data)) {
                $photo->setLongitude(null === $data['longitude'] ? null : (float) $data['longitude']);
            }
        });

        return $this->serializer->serialize($photo, 'json', ['groups' => ['photo-details']]);
    }

    private function actor(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
