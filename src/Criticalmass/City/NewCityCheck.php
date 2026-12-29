<?php declare(strict_types=1);

namespace App\Criticalmass\City;

use App\Entity\CitySlug;
use App\Entity\Region;
use App\Repository\RegionRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Was vor dem Anlegen einer Stadt geprueft wird, gemeinsam fuer API und MCP.
 */
class NewCityCheck
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly RegionRepository $regionRepository,
    ) {
    }

    /**
     * Eine Region, in der Staedte angelegt werden duerfen, sonst null.
     */
    public function findRegion(string $slug, ?string $parentSlug = null): ?Region
    {
        $region = $this->regionRepository->findOneBySlugWithParents($slug, $parentSlug);

        return null !== $region && $this->acceptsCities($region) ? $region : null;
    }

    /**
     * Staedte gehoeren in die unterste Ebene: in ein Bundesland oder, wo ein Land im
     * Verzeichnis keine Unterregionen hat, in das Land selbst. Die Welt nimmt keine auf.
     * Dieselbe Regel steht als Abfrage in RegionRepository::createCityRegionQueryBuilder().
     */
    public function acceptsCities(Region $region): bool
    {
        if (null === $region->getParent()) {
            return false;
        }

        return null !== $region->getParent()->getParent()?->getParent()
            || 0 === $this->regionRepository->countChildren($region);
    }

    /**
     * @return string|null der erste schon vergebene Slug
     */
    public function findTakenSlug(string ...$slugs): ?string
    {
        foreach ($slugs as $slug) {
            if (null !== $this->registry->getRepository(CitySlug::class)->findOneBy(['slug' => $slug])) {
                return $slug;
            }
        }

        return null;
    }
}
