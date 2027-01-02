<?php declare(strict_types=1);

namespace App\Repository;

use App\Criticalmass\Visibility\ContentPlace;
use App\Criticalmass\SocialNetwork\FeedFetcher\FetchInfo;
use App\Entity\City;
use App\Entity\SocialNetworkProfile;
use App\EntityInterface\SocialNetworkProfileAble;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use MalteHuebner\DataQueryBundle\PaginatedResult\PaginatedResult;

class SocialNetworkProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SocialNetworkProfile::class);
    }

    protected function getProfileAbleQueryBuilder(bool $enabled = true): QueryBuilder
    {
        $builder = $this->createQueryBuilder('snp');

        if ($enabled) {
            $builder
                ->where($builder->expr()->eq('snp.enabled', ':enabled'))
                ->setParameter('enabled', $enabled);
        }

        return $builder;
    }

    public function findByProperties(?string $networkIdentifier = null, ?bool $autoFetch = null, ?City $city = null, array $entityClassNames = []): array
    {
        $builder = $this->createQueryBuilder('snp');

        $builder
            ->where($builder->expr()->eq('snp.enabled', ':enabled'))
            ->setParameter('enabled', true);

        if ($networkIdentifier) {
            $builder
                ->andWhere($builder->expr()->eq('snp.network', ':network'))
                ->setParameter('network', $networkIdentifier);
        }

        if ($autoFetch) {
            $builder
                ->andWhere($builder->expr()->eq('snp.autoFetch', ':autoFetch'))
                ->setParameter('autoFetch', $autoFetch);
        }

        if ($city) {
            $builder
                ->andWhere($builder->expr()->eq('snp.city', ':city'))
                ->setParameter('city', $city);
        }

        $allowedEntityFields = ['city', 'ride', 'subride', 'user'];

        foreach ($entityClassNames as $entityClassName) {
            if (!in_array($entityClassName, $allowedEntityFields, true)) {
                continue;
            }

            $builder->andWhere($builder->expr()->isNotNull(sprintf('snp.%s', $entityClassName)));
        }

        $builder->orderBy('snp.createdAt');

        return $builder->getQuery()->getResult();
    }

    /**
     * @param array<string> $entityClassNames
     */
    public function findPaginatedByProperties(int $page, int $size, ?string $networkIdentifier = null, ?bool $autoFetch = null, ?City $city = null, array $entityClassNames = []): PaginatedResult
    {
        $builder = $this->createQueryBuilder('snp');

        $builder
            ->where($builder->expr()->eq('snp.enabled', ':enabled'))
            ->setParameter('enabled', true);

        if ($networkIdentifier) {
            $builder
                ->andWhere($builder->expr()->eq('snp.network', ':network'))
                ->setParameter('network', $networkIdentifier);
        }

        if ($autoFetch) {
            $builder
                ->andWhere($builder->expr()->eq('snp.autoFetch', ':autoFetch'))
                ->setParameter('autoFetch', $autoFetch);
        }

        if ($city) {
            $builder
                ->andWhere($builder->expr()->eq('snp.city', ':city'))
                ->setParameter('city', $city);
        } else {
            // Ohne genannte Stadt keine Profile abgeschalteter Staedte.
            $builder->andWhere(ContentPlace::openCondition(SocialNetworkProfile::class, 'snp'));
        }

        $allowedEntityFields = ['city', 'ride', 'subride', 'user'];

        foreach ($entityClassNames as $entityClassName) {
            if (!in_array($entityClassName, $allowedEntityFields, true)) {
                continue;
            }

            $builder->andWhere($builder->expr()->isNotNull(sprintf('snp.%s', $entityClassName)));
        }

        $builder->orderBy('snp.createdAt');

        $builder
            ->setFirstResult($page * $size)
            ->setMaxResults($size);

        $paginator = new Paginator($builder->getQuery());
        $totalItems = count($paginator);

        return new PaginatedResult(iterator_to_array($paginator), $page, $size, $totalItems);
    }

    /**
     * Ausdruecklich statt ueber __call(), damit Tests die Methode ohne das mit
     * PHPUnit 12 entfallende MockBuilder::addMethods() doubeln koennen.
     *
     * @return array<SocialNetworkProfile>
     */
    public function findByCity(City $city): array
    {
        return $this->findByProfileable($city);
    }

    public function findByProfileable(SocialNetworkProfileAble $profileAble): array
    {
        $reflection = new \ReflectionClass($profileAble);
        $lcEntityClassname = lcfirst($reflection->getShortName());

        $joinColumnName = sprintf('snp.%s', $lcEntityClassname);

        $queryBuilder = $this->getProfileAbleQueryBuilder();

        $queryBuilder
            ->andWhere($queryBuilder->expr()->eq($joinColumnName, ':profileAble'))
            ->setParameter('profileAble', $profileAble);

        return $queryBuilder->getQuery()->getResult();
    }

    public function findByFetchInfo(FetchInfo $fetchInfo): array
    {
        $queryBuilder = $this->createQueryBuilder('snp');

        $queryBuilder
            ->where($queryBuilder->expr()->eq('snp.autoFetch', ':autoFetch'))
            ->setParameter('autoFetch', true);

        if ($fetchInfo->hasNetworkList()) {
            $queryBuilder->andWhere($queryBuilder->expr()->in('snp.network', $fetchInfo->getNetworkList()));
        }

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Every city that has at least one profile registered with the Feeds API —
     * the set worth warming a cache for.
     *
     * @return list<City>
     */
    public function findCitiesWithFeedsProfiles(): array
    {
        $builder = $this->getEntityManager()->createQueryBuilder();

        // City is the root here rather than the profile: selecting a joined
        // alias without its root is a semantical error in DQL, and an EXISTS
        // gives us each city once without a GROUP BY over all of its columns.
        $subQuery = $this->createQueryBuilder('snp')
            ->select('1')
            ->where('snp.city = c')
            ->andWhere($builder->expr()->isNotNull('snp.feedsProfileId'))
            ->andWhere($builder->expr()->eq('snp.enabled', ':enabled'))
            ->getDQL();

        return $builder
            ->select('c')
            ->from(City::class, 'c')
            ->where($builder->expr()->exists($subQuery))
            ->andWhere(ContentPlace::openCondition(City::class, 'c'))
            ->setParameter('enabled', true)
            ->orderBy('c.city', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Maps feeds profile ids to the network identifier they were registered
     * under, so feed items coming back from the Feeds API (which only carries
     * the profile id) can be attributed to a network again.
     *
     * Only enabled profiles count, and none of a disabled city: what is missing
     * here must not show up in the timeline.
     *
     * @param list<int> $feedsProfileIds
     * @return array<int, string>
     */
    public function findNetworkIdentifiersByFeedsProfileIds(array $feedsProfileIds): array
    {
        if (!$feedsProfileIds) {
            return [];
        }

        $builder = $this->createQueryBuilder('snp');

        $rows = $builder
            ->select('snp.feedsProfileId', 'snp.network')
            ->where($builder->expr()->in('snp.feedsProfileId', ':feedsProfileIds'))
            ->andWhere('snp.enabled = true')
            ->andWhere(ContentPlace::openCondition(SocialNetworkProfile::class, 'snp'))
            ->setParameter('feedsProfileIds', $feedsProfileIds)
            ->getQuery()
            ->getArrayResult();

        $networkIdentifiers = [];

        foreach ($rows as $row) {
            $networkIdentifiers[(int) $row['feedsProfileId']] = $row['network'];
        }

        return $networkIdentifiers;
    }

    /**
     * Abgeschaltete Profile, deren Loesen bei feeds noch aussteht.
     *
     * @return list<SocialNetworkProfile>
     */
    public function findDisabledWithFeedsProfileId(): array
    {
        return $this->createQueryBuilder('snp')
            ->where('snp.enabled = false')
            ->andWhere('snp.feedsProfileId IS NOT NULL')
            ->orderBy('snp.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * feeds legt je Netzwerk und Kennung nur ein Profil an; tragen zwei Profile
     * hier dieselbe Adresse, teilen sie sich die Feeds-ID. Zaehlt die anderen
     * aktiven Profile mit dieser ID, damit niemand mit dem Loesen seines eigenen
     * Profils das einer Stadt mit abhaengt.
     */
    public function countOtherEnabledWithFeedsProfileId(int $feedsProfileId, SocialNetworkProfile $except): int
    {
        $builder = $this->createQueryBuilder('snp')
            ->select('COUNT(snp.id)')
            ->where('snp.feedsProfileId = :feedsProfileId')
            ->andWhere('snp.enabled = :enabled')
            ->setParameter('feedsProfileId', $feedsProfileId)
            ->setParameter('enabled', true);

        if (null !== $except->getId()) {
            $builder
                ->andWhere('snp.id <> :except')
                ->setParameter('except', $except->getId());
        }

        return (int) $builder->getQuery()->getSingleScalarResult();
    }

    /**
     * @param string $method
     * @param array $arguments
     */
    public function __call($method, $arguments): array
    {
        $methodPrefix = 'findBy';
        $entityNamespace = 'App\\Entity';

        if (0 === strpos($method, $methodPrefix)) {
            $entityClassname = substr($method, 6);

            $fqcn = sprintf('%s\\%s', $entityNamespace, $entityClassname);
            $class = new $fqcn;

            if ($class instanceof SocialNetworkProfileAble) {
                return $this->findByProfileable($arguments[0]);
            }
        }

        return parent::__call($method, $arguments);
    }
}
