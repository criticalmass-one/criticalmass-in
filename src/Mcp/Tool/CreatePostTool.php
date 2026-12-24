<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\Post;
use App\Mcp\Support\EntityResolver;
use App\Mcp\Support\McpActor;
use App\OAuth2\OAuthScope;
use App\Serializer\CriticalSerializerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Write-Tool: legt einen Beitrag (Post) zu einem Ride an. Beiträge ohne Ride sind
 * Statusbeiträge, die nur die Webseite annimmt.
 */
final class CreatePostTool extends AbstractWriteTool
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
        return 'create_post';
    }

    public function description(): string
    {
        return 'Legt einen Beitrag (Post) zu einem Ride an, im Namen des angemeldeten Kontos.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'citySlug' => ['type' => 'string', 'description' => 'Slug der Stadt.'],
                'rideIdentifier' => ['type' => 'string', 'description' => 'Ride-Datum (YYYY-MM-DD) oder -Slug.'],
                'post' => [
                    'type' => 'object',
                    'description' => 'Post-Felder: message (Pflicht), latitude, longitude.',
                ],
            ],
            'required' => ['citySlug', 'rideIdentifier', 'post'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::PostWrite;
    }

    public function call(array $arguments): string
    {
        $city = $this->resolver->city((string) ($arguments['citySlug'] ?? ''));
        $data = \is_array($arguments['post'] ?? null) ? $arguments['post'] : [];

        if (array_key_exists('dateTime', $data)) {
            throw new McpToolException('post.dateTime lässt sich nicht setzen.');
        }

        $ride = $this->resolver->ride((string) $arguments['citySlug'], (string) ($arguments['rideIdentifier'] ?? ''));

        $post = new Post();
        $post
            ->setCity($city)
            ->setRide($ride)
            ->setUser($this->actor->user())
            ->setText((string) ($data['message'] ?? ''))
            ->setDateTime(new \DateTime())
            ->setEnabled(true);

        if (isset($data['latitude'])) {
            $post->setLatitude((float) $data['latitude']);
        }

        if (isset($data['longitude'])) {
            $post->setLongitude((float) $data['longitude']);
        }

        $this->validateEntity($post);
        $this->persist($post);
        $this->flush();

        return $this->serializer->serialize($post, 'json', ['groups' => ['post-list']]);
    }
}
