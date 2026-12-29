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
     * Ohne Region samt Land und Kontinent laesst sich eine Stadt auf der Webseite nicht bearbeiten.
     */
    public function findRegion(string $slug): ?Region
    {
        $region = $this->regionRepository->findOneBySlugWithParents($slug);

        return null === $region?->getParent()?->getParent()?->getParent() ? null : $region;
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
