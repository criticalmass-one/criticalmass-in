<?php declare(strict_types=1);

namespace App\Criticalmass\City;

use App\Criticalmass\CitySlug\Handler\CitySlugHandler;
use App\Entity\City;
use App\Entity\CitySlug;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Speichert eine neue, bereits gepruefte Stadt samt ihren Slugs, gemeinsam fuer
 * Webseite, API und MCP. Jeder Slug gehoert genau einer Stadt und ist nie leer.
 */
class CityCreator
{
    /** Laenge der Spalte cityslug.slug. */
    private const int MAX_LENGTH = 50;

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly NewCityCheck $newCityCheck,
    ) {
    }

    /**
     * @throws CitySlugException die Stadt bleibt dann ungespeichert und ohne Slugs
     */
    public function create(City $city): void
    {
        /** @var list<CitySlug> $citySlugs */
        $citySlugs = array_values(CitySlugHandler::createSlugsForCity($city));

        try {
            $slugs = array_map(static fn (CitySlug $citySlug): string => $citySlug->getSlug(), $citySlugs);
            $this->assertUsable($slugs);

            $manager = $this->registry->getManager();

            foreach ($citySlugs as $citySlug) {
                $manager->persist($citySlug);
            }

            $manager->persist($city);

            try {
                $manager->flush();
            } catch (UniqueConstraintViolationException $exception) {
                // Dieselbe Stadt kam zwischen Pruefung und Speichern ein zweites Mal an.
                throw CitySlugException::taken($slugs[0], $exception);
            }
        } catch (CitySlugException $exception) {
            $city->setMainSlug(null);

            foreach ($citySlugs as $citySlug) {
                $city->removeSlug($citySlug);
            }

            throw $exception;
        }
    }

    /**
     * @param list<string> $slugs
     */
    private function assertUsable(array $slugs): void
    {
        foreach ($slugs as $slug) {
            if ('' === $slug || mb_strlen($slug) > self::MAX_LENGTH) {
                throw CitySlugException::unusable();
            }
        }

        if (null !== $taken = $this->newCityCheck->findTakenSlug(...$slugs)) {
            throw CitySlugException::taken($taken);
        }
    }
}
