<?php declare(strict_types=1);

namespace App\Criticalmass\Router\DelegatedRouter;

use App\Entity\Region;
use App\EntityInterface\RouteableInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class RegionRouter extends AbstractDelegatedRouter
{
    /** Deepest level that has a route (caldera_criticalmass_region_world_region_1 … _3). */
    private const int MAX_DEPTH = 3;

    /** @var array<int, string> Stadt anlegen, je Tiefe der Region */
    private const array CITY_ADD_ROUTES = [
        1 => 'caldera_criticalmass_city_add_region_1',
        2 => 'caldera_criticalmass_city_add_region_2',
        3 => 'caldera_criticalmass_city_add',
    ];

    protected static function getEntityFqcn(): string
    {
        return Region::class;
    }

    /** @param Region $region */
    public function generate(
        RouteableInterface $region,
        ?string $routeName = null,
        array $parameters = [],
        int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH
    ): string {
        $slugs = [];
        $current = $region;

        while ($current->getParent() !== null) {
            array_unshift($slugs, $current->getSlug());
            $current = $current->getParent();

            // No route exists below level 3; stopping here also guards against cyclic parents.
            if (count($slugs) > self::MAX_DEPTH) {
                return '';
            }
        }

        $depth = count($slugs);

        if ($depth === 0) {
            return $this->router->generate('caldera_criticalmass_region_world', [], $referenceType);
        }

        $routeName = in_array($routeName, self::CITY_ADD_ROUTES, true)
            ? self::CITY_ADD_ROUTES[$depth]
            : sprintf('caldera_criticalmass_region_world_region_%d', $depth);
        $routeParameters = [];

        foreach ($slugs as $index => $slug) {
            $routeParameters[sprintf('slug%d', $index + 1)] = $slug;
        }

        return $this->router->generate($routeName, $routeParameters, $referenceType);
    }
}
