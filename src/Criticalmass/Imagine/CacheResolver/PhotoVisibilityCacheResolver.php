<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\CacheResolver;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Imagine\Cache\Resolver\ResolverInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Prueft nach dem Ablegen einer Galerie-Fassung noch einmal, ob das Foto
 * oeffentlich ist, und verschiebt sie sonst sofort ins private Verzeichnis.
 *
 * Der Liip-Loader prueft die Sichtbarkeit vor dem Rendern. Mit Imagick und
 * Wasserzeichen dauert das Rendern aber bis zu einigen Sekunden; wird das Foto
 * in dieser Zeit ausgeblendet, laufen PhotoVisibilityListener und sein zweiter
 * Durchgang womoeglich, bevor die Datei liegt. Ohne diese Pruefung bliebe die
 * Fassung dann dauerhaft unter public/media/cache (F16).
 *
 * Gefragt wird per DBAL, nicht ueber das ORM: Dessen Identity Map haelt im
 * selben Request den Stand vor dem Ausblenden. Weil die Datei vor der Abfrage
 * geschrieben ist, gibt es keine Luecke: Sieht die Abfrage das Foto noch
 * oeffentlich, war das Ausblenden noch nicht committet, und der Listener findet
 * die Datei nach dem Commit.
 */
#[AsDecorator(decorates: 'liip_imagine.cache.resolver.default')]
final class PhotoVisibilityCacheResolver implements ResolverInterface
{
    private const string GALLERY_FILTER_PREFIX = 'gallery_photo_';

    public function __construct(
        #[AutowireDecorated]
        private readonly ResolverInterface $inner,
        private readonly Connection $connection,
        private readonly HiddenPhotoCache $hiddenPhotoCache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isStored($path, $filter): bool
    {
        return $this->inner->isStored($path, $filter);
    }

    public function resolve($path, $filter): string
    {
        return $this->inner->resolve($path, $filter);
    }

    public function store(BinaryInterface $binary, $path, $filter): void
    {
        $this->inner->store($binary, $path, $filter);

        if (!str_starts_with((string) $filter, self::GALLERY_FILTER_PREFIX)) {
            return;
        }

        $name = ltrim((string) $path, '/');

        if ('' === $name || str_contains($name, '/')) {
            return;
        }

        try {
            if (!$this->isCurrentImageOfAPublicPhoto($name)) {
                $this->hiddenPhotoCache->concealRendition((string) $filter, $name);
                $this->logger->notice('Rendition of a non-public photo moved out of the public cache right after rendering', ['filter' => $filter, 'name' => $name]);
            }
        } catch (\Throwable $exception) {
            $this->logger->error('Visibility of a freshly rendered photo could not be checked', ['filter' => $filter, 'name' => $name, 'exception' => $exception]);
        }
    }

    public function remove(array $paths, array $filters): void
    {
        $this->inner->remove($paths, $filters);
    }

    private function isCurrentImageOfAPublicPhoto(string $name): bool
    {
        $found = $this->connection->fetchOne(
            'SELECT 1 FROM photo p LEFT JOIN ride r ON r.id = p.ride_id
             WHERE p.imagename = :name AND p.enabled = :yes AND p.deleted = :no
               AND (r.id IS NULL OR r.restrictedphotoaccess IS NULL OR r.restrictedphotoaccess = :no)',
            ['name' => $name, 'yes' => true, 'no' => false],
            ['yes' => ParameterType::BOOLEAN, 'no' => ParameterType::BOOLEAN],
        );

        return false !== $found;
    }
}
