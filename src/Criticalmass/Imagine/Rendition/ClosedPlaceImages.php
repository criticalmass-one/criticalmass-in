<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Imagine\DataLoader\AccessPolicy\RegisteredImageAccessPolicy;
use App\Entity\City;
use App\Entity\Ride;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Liip\ImagineBundle\Imagine\Filter\FilterConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Haelt die Fassungen von Stadt- und Tourbildern dort, wo sie hingehoeren:
 * unter public/media/cache, solange die Stadt offen ist (ContentPlace), sonst im
 * privaten Verzeichnis der Fotos. Verschoben wird, geloescht nie.
 */
class ClosedPlaceImages
{
    /** @var list<class-string> */
    public const array CLASSES = [City::class, Ride::class];

    public function __construct(
        private readonly ManagerRegistry $registry,
        #[Autowire(service: 'liip_imagine.filter.configuration')]
        private readonly FilterConfiguration $filterConfiguration,
        private readonly HiddenPhotoCache $hiddenPhotoCache,
    ) {
    }

    /**
     * Gefragt wird die Datenbank, nicht das geladene Objekt.
     *
     * @param class-string $class
     *
     * @return int Anzahl verschobener Dateien, im Probelauf die der falsch liegenden
     */
    public function sync(string $class, string $name, bool $dryRun = false): int
    {
        if (!\in_array($class, self::CLASSES, true)) {
            return 0;
        }

        $open = (new RegisteredImageAccessPolicy($this->registry, $class))->isLoadable($name);
        $moved = 0;

        foreach ($this->filterConfiguration->all() as $filter => $filterSet) {
            if (ReplacedImageRenditions::LOADERS[$class] !== ($filterSet['data_loader'] ?? null)) {
                continue;
            }

            $done = $open
                ? $this->hiddenPhotoCache->revealRendition((string) $filter, $name, $dryRun)
                : $this->hiddenPhotoCache->concealRendition((string) $filter, $name, $dryRun);
            $moved += $done ? 1 : 0;
        }

        return $moved;
    }

    /**
     * Alle Stadt- und Tourbilder, auf Wunsch nur die einer Stadt.
     *
     * @return int Anzahl verschobener Dateien, im Probelauf die der falsch liegenden
     */
    public function syncAll(?City $city = null, bool $dryRun = false): int
    {
        $moved = 0;

        foreach (self::CLASSES as $class) {
            foreach ($this->names($class, $city) as $name) {
                $moved += $this->sync($class, $name, $dryRun);
            }
        }

        return $moved;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function names(string $class, ?City $city): array
    {
        $manager = $this->registry->getManagerForClass($class);

        if (!$manager instanceof EntityManagerInterface) {
            return [];
        }

        $builder = $manager->createQueryBuilder()
            ->select('DISTINCT e.imageName')
            ->from($class, 'e')
            ->where("e.imageName IS NOT NULL AND e.imageName <> ''");

        if (null !== $city) {
            $builder
                ->andWhere(City::class === $class ? 'e.id = :city' : 'IDENTITY(e.city) = :city')
                ->setParameter('city', $city->getId());
        }

        return array_values($builder->getQuery()->getSingleColumnResult());
    }
}
