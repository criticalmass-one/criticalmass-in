<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\CacheResolver;

use App\Criticalmass\Imagine\Rendition\ClosedPlaceImages;
use App\Criticalmass\Imagine\Rendition\ReplacedImageRenditions;
use App\Entity\City;
use App\Entity\Ride;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Imagine\Cache\Resolver\ResolverInterface;
use Liip\ImagineBundle\Imagine\Filter\FilterConfiguration;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Prueft nach dem Ablegen der Fassung eines Profil-, Stadt- oder Tourbilds, ob
 * das Bild noch eingetragen ist, und entfernt sonst genau diese Datei wieder.
 *
 * Wird das Bild waehrend des Rechnens ersetzt, laufen beide Durchgaenge des
 * ReplacedImageListener womoeglich, bevor die Datei liegt. Wie im
 * PhotoVisibilityCacheResolver wird per DBAL gefragt, weil die Identity Map des
 * ORM den Stand vor dem Ersetzen haelt.
 *
 * Wird die Stadt waehrenddessen abgeschaltet, wandert die Datei ins private
 * Verzeichnis (ClosedPlaceImages).
 *
 * Fassungen von Fotos laufen hier unveraendert durch: Ihr Loader steht nicht in
 * ReplacedImageRenditions::LOADERS.
 */
#[AsDecorator(decorates: 'liip_imagine.cache.resolver.default')]
final class ReplacedImageCacheResolver implements ResolverInterface
{
    private const array TABLES = [
        User::class => 'app_user',
        City::class => 'city',
        Ride::class => 'ride',
    ];

    public function __construct(
        #[AutowireDecorated]
        private readonly ResolverInterface $inner,
        private readonly Connection $connection,
        #[Autowire(service: 'liip_imagine.filter.configuration')]
        private readonly FilterConfiguration $filterConfiguration,
        private readonly LoggerInterface $logger,
        private readonly ClosedPlaceImages $closedPlaceImages,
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

        $name = ltrim((string) $path, '/');

        if ('' === $name || str_contains($name, '/')) {
            return;
        }

        try {
            $class = $this->classOf((string) $filter);

            if (null === $class) {
                return;
            }

            if (false === $this->connection->fetchOne(sprintf('SELECT 1 FROM %s WHERE imagename = :name LIMIT 1', self::TABLES[$class]), ['name' => $name])) {
                $this->inner->remove([$name], [(string) $filter]);

                return;
            }

            $this->closedPlaceImages->sync($class, $name);
        } catch (\Throwable $exception) {
            $this->logger->error('A freshly rendered image could not be checked for being replaced', ['filter' => $filter, 'name' => $name, 'exception' => $exception]);
        }
    }

    public function remove(array $paths, array $filters): void
    {
        $this->inner->remove($paths, $filters);
    }

    /**
     * @return key-of<self::TABLES>|null
     */
    private function classOf(string $filter): ?string
    {
        $class = array_search($this->filterConfiguration->get($filter)['data_loader'] ?? null, ReplacedImageRenditions::LOADERS, true);

        return false === $class ? null : $class;
    }
}
