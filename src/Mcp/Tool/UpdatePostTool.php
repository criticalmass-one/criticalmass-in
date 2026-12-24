<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Mcp\Support\EntityResolver;
use App\Mcp\Support\McpActor;
use App\OAuth2\OAuthScope;
use App\Serializer\CriticalSerializerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Write-Tool: aktualisiert einen bestehenden Forenbeitrag (per ID).
 */
final class UpdatePostTool extends AbstractWriteTool
{
    public function __construct(
        ManagerRegistry $registry,
        CriticalSerializerInterface $serializer,
        ValidatorInterface $validator,
        McpActor $actor,
        private readonly EntityResolver $resolver,
    ) {
        parent::__construct($registry, $serializer, $validator, $actor);
    }

    public function name(): string
    {
        return 'update_post';
    }

    public function description(): string
    {
        return 'Aktualisiert einen bestehenden Forenbeitrag (per ID): message, Koordinaten.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'postId' => ['type' => 'integer', 'description' => 'ID des Posts.'],
                'post' => [
                    'type' => 'object',
                    'description' => 'Zu ändernde Felder: message, latitude, longitude.',
                ],
            ],
            'required' => ['postId', 'post'],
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
        $data = \is_array($arguments['post'] ?? null) ? $arguments['post'] : [];

        // Ausgeblendet wird nur ueber delete_post, damit die Zaehler des Forums stimmen.
        foreach (['enabled', 'dateTime'] as $field) {
            if (array_key_exists($field, $data)) {
                throw new McpToolException(sprintf('post.%s lässt sich nicht setzen.', $field));
            }
        }

        if (array_key_exists('message', $data)) {
            $post->setText((string) $data['message']);
        }

        if (array_key_exists('latitude', $data)) {
            $post->setLatitude((float) $data['latitude']);
        }

        if (array_key_exists('longitude', $data)) {
            $post->setLongitude((float) $data['longitude']);
        }

        $this->validateEntity($post);
        $post->setUpdatedAt(new \DateTime())->setUpdatedBy($this->actor->user());
        $this->flush();

        return $this->serializer->serialize($post, 'json', ['groups' => ['post-list']]);
    }
}
