<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Imagine\Filter\FilterConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Entfernt die Bildfassungen eines ersetzten Profil-, Stadt- oder Tourbilds.
 *
 * Fotos (Photo) gehoeren nicht hierher und duerfen es nie: Fuer rund 1.000 von
 * ihnen ist die Fassung die einzige Kopie. Deshalb geht es immer um genau einen
 * Dateinamen in genau den Filtern, die aus dem Speicher der Entitaet laden, und
 * ein Name, den irgendein Foto traegt, bleibt unberuehrt.
 */
class ReplacedImageRenditions
{
    /** Loader (liip_imagine.yaml) je Entitaet. */
    public const array LOADERS = [
        User::class => 'user_photo_guarded_loader',
        City::class => 'city_image_guarded_loader',
        Ride::class => 'ride_image_guarded_loader',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CacheManager $cacheManager,
        #[Autowire(service: 'liip_imagine.filter.configuration')]
        private readonly FilterConfiguration $filterConfiguration,
        private readonly HiddenPhotoCache $hiddenPhotoCache,
    ) {
    }

    /**
     * @return class-string|null die Entitaet, unter der ihre Bilder gefuehrt werden
     */
    public static function imageClassOf(object $entity): ?string
    {
        foreach (array_keys(self::LOADERS) as $class) {
            if ($entity instanceof $class) {
                return $class;
            }
        }

        return null;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    public function filtersOf(string $class): array
    {
        $loader = self::LOADERS[$class] ?? null;

        if (null === $loader) {
            return [];
        }

        return array_keys(array_filter(
            $this->filterConfiguration->all(),
            static fn (array $filterSet): bool => $loader === ($filterSet['data_loader'] ?? null),
        ));
    }

    /**
     * @param class-string $class
     *
     * @return bool false, wenn der Name noch in Gebrauch ist oder kein schlichter Dateiname
     */
    public function remove(string $class, string $name): bool
    {
        $filters = $this->filtersOf($class);

        // Ohne Pfad oder ohne Filter loescht Liip ganze Verzeichnisse.
        if ([] === $filters || !self::isPlainName($name) || $this->isInUse($class, $name)) {
            return false;
        }

        $this->cacheManager->remove([$name], $filters);
        // Bei abgeschalteter Stadt liegen sie im privaten Verzeichnis (ClosedPlaceImages).
        $this->hiddenPhotoCache->discardPrivateRenditionsOfName($name);

        return true;
    }

    /**
     * @param class-string $class
     */
    private function isInUse(string $class, string $name): bool
    {
        return $this->entityManager->getRepository($class)->count(['imageName' => $name]) > 0
            || $this->entityManager->getRepository(Photo::class)->count(['imageName' => $name]) > 0
            || $this->entityManager->getRepository(Photo::class)->count(['backupName' => $name]) > 0;
    }

    private static function isPlainName(string $name): bool
    {
        return !in_array(trim($name), ['', '0', '.', '..'], true) && 1 !== preg_match('/[\/\\\\\x00]/', $name);
    }
}
