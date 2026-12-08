<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\City;
use App\OAuth2\OAuthScope;
use App\Repository\CityRepository;
use App\Serializer\CriticalSerializerInterface;
use MalteHuebner\DataQueryBundle\DataQueryManager\DataQueryManagerInterface;

/**
 * Read-Tool: spiegelt GET /api/city (gefilterte Städte-Liste).
 */
final class CityListTool extends AbstractDataQueryTool
{
    public function __construct(
        DataQueryManagerInterface $dataQueryManager,
        CriticalSerializerInterface $serializer,
        private readonly CityRepository $cityRepository,
    ) {
        parent::__construct($dataQueryManager, $serializer);
    }

    public function name(): string
    {
        return 'list_cities';
    }

    public function description(): string
    {
        return 'Listet Städte mit Critical-Mass-Aktivität, gefiltert nach Name, Region oder Geo-Umkreis.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'Filter nach Stadtname.'],
                'regionSlug' => ['type' => 'string', 'description' => 'Slug der Region.'],
                'extended' => ['type' => 'boolean', 'description' => 'Erweiterte Felder einbeziehen.'],
                ...self::geoProperties(),
                ...self::commonListProperties(),
            ],
        ];
    }

    public function requiredScope(): OAuthScope
    {
        return OAuthScope::CityRead;
    }

    protected function entityClass(): string
    {
        return City::class;
    }

    protected function afterQuery(array $result): void
    {
        /** @var array<City> $result */
        $this->cityRepository->prefetchSlugs($result);
    }

    protected function groups(array $arguments): array
    {
        $groups = ['ride-list'];

        if (true === ($arguments['extended'] ?? false)) {
            $groups[] = 'extended-ride-list';
        }

        return $groups;
    }
}
