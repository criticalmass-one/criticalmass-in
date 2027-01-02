<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Criticalmass\City\CityCreator;
use App\Criticalmass\City\CitySlugException;
use App\Criticalmass\City\NewCityCheck;
use App\Entity\City;
use App\Mcp\Support\McpActor;
use App\OAuth2\OAuthScope;
use App\Serializer\CriticalSerializerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Write-Tool: spiegelt PUT /api/{citySlug} (Stadt anlegen).
 */
final class CreateCityTool extends AbstractWriteTool
{
    public function __construct(
        ManagerRegistry $registry,
        CriticalSerializerInterface $serializer,
        ValidatorInterface $validator,
        McpActor $actor,
        private readonly NewCityCheck $newCityCheck,
        private readonly CityCreator $cityCreator,
    ) {
        parent::__construct($registry, $serializer, $validator, $actor);
    }

    public function name(): string
    {
        return 'create_city';
    }

    public function description(): string
    {
        return 'Legt eine neue Stadt an (inkl. Slugs).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'citySlug' => ['type' => 'string', 'description' => 'Slug der neuen Stadt (muss frei sein).'],
                'region' => ['type' => 'string', 'description' => 'Slug der Region, in der die Stadt liegt, z. B. bayern.'],
                'city' => [
                    'type' => 'object',
                    'description' => 'Stadt-Felder (api-write), z. B. city, title, description, latitude, longitude. timezone ist Pflicht, z. B. America/New_York.',
                ],
            ],
            'required' => ['citySlug', 'region', 'city'],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::CityWrite;
    }

    public function call(array $arguments): string
    {
        $citySlug = trim((string) ($arguments['citySlug'] ?? ''));

        if ('' === $citySlug) {
            throw new McpToolException('citySlug ist erforderlich.');
        }

        if (null !== $this->newCityCheck->findTakenSlug($citySlug)) {
            throw $this->takenSlug($citySlug);
        }

        $region = $this->newCityCheck->findRegion(trim((string) ($arguments['region'] ?? '')));

        if (null === $region) {
            throw new McpToolException('region muss der Slug einer vorhandenen Region sein.');
        }

        // Die Entity traegt Europe/Berlin als Vorgabe, eine fehlende Angabe faellt spaeter nicht mehr auf.
        if (!\is_array($arguments['city'] ?? null) || !isset($arguments['city']['timezone'])) {
            throw new McpToolException('city.timezone ist erforderlich, z. B. America/New_York.');
        }

        /** @var City $city */
        $city = $this->deserialize($arguments['city'], City::class);

        if (!$city->getTitle()) {
            $city->setTitle(sprintf('Critical Mass %s', $city->getCity()));
        }

        $city
            ->setRegion($region)
            ->setUser($this->actor->user())
            ->setCreatedAt(new \DateTime());

        $this->validateEntity($city);

        try {
            $this->cityCreator->create($city);
        } catch (CitySlugException $exception) {
            throw null === $exception->takenSlug ? new McpToolException($exception->getMessage()) : $this->takenSlug($exception->takenSlug);
        }

        return $this->serializer->serialize($city, 'json', ['groups' => ['ride-list']]);
    }

    private function takenSlug(string $slug): McpToolException
    {
        return new McpToolException(sprintf('Eine Stadt mit dem Slug "%s" existiert bereits.', $slug));
    }
}
