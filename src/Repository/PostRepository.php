<?php declare(strict_types=1);

namespace App\Repository;

use App\Criticalmass\Util\LikePattern;
use App\Criticalmass\Visibility\ContentPlace;
use App\Criticalmass\Util\NewsPeriod;
use App\Entity\City;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\Thread;
use App\Entity\User;
use App\Enum\PostKindEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

class PostRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Post::class);
    }

    /**
     * Freigegebene Beitraege zu Stadt, Tour oder Foto, neueste zuerst, wie
     * findBy() sie liefert, aber mit der Person gleich dabei: Jeder Beitrag
     * zeigt Avatar und Namen, sonst kaeme jede Person einzeln nach.
     *
     * @return list<Post>
     */
    public function findEnabledForList(?int $cityId = null, ?int $rideId = null, ?int $photoId = null): array
    {
        $builder = $this->createQueryBuilder('po')
            ->leftJoin('po.user', 'u')
            ->addSelect('u')
            ->where('po.enabled = :enabled')
            ->setParameter('enabled', true);

        if ($cityId) {
            $builder->andWhere('po.city = :city')->setParameter('city', $cityId);
        }

        if ($rideId) {
            $builder->andWhere('po.ride = :ride')->setParameter('ride', $rideId);
        }

        if ($photoId) {
            $builder->andWhere('po.photo = :photo')->setParameter('photo', $photoId);
        }

        return $builder
            ->orderBy('po.dateTime', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function getPostsForRide(Ride $ride): array
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            ->where($builder->expr()->eq('p.ride', ':ride'))
            ->setParameter('ride', $ride)
            ->andWhere($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->addOrderBy('p.dateTime', 'ASC');

        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }

    public function countPostsForCityRides(City $city): int
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('COUNT(p.id)')
            ->join('p.ride', 'ride')
            ->where($builder->expr()->eq('ride.city', ':city'))
            ->setParameter('city', $city);

        $query = $builder->getQuery();

        return (int) $query->getSingleScalarResult();
    }

    /**
     * Statusbeitraege aus allen aktiven Staedten, juengster zuerst — oder alle
     * eines Nutzers. Ohne Nutzer ist es die Neuigkeitenseite, die nur den
     * Zeitraum von NewsPeriod zeigt.
     */
    public function queryStatusPosts(?User $user = null): Query
    {
        $builder = $this->createQueryBuilder('p')
            ->join('p.city', 'c')
            ->addSelect('c')
            ->where('p.kind = :kind')
            ->andWhere('p.enabled = true')
            ->andWhere('c.enabled = true')
            ->setParameter('kind', PostKindEnum::STATUS)
            ->orderBy('p.dateTime', 'DESC')
            ->addOrderBy('p.id', 'DESC');

        if (null !== $user) {
            $builder
                ->andWhere('p.user = :user')
                ->setParameter('user', $user);
        } else {
            $builder
                ->andWhere('p.dateTime >= :newsStart')
                ->setParameter('newsStart', NewsPeriod::start());
        }

        return $builder->getQuery();
    }

    /**
     * @return Post[]
     */
    public function findForTimelineStatusPostCollector(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null
    ): array {
        $builder = $this->createQueryBuilder('p')
            ->join('p.city', 'c')
            ->addSelect('c')
            ->leftJoin('p.user', 'u')
            ->addSelect('u')
            ->where('p.kind = :kind')
            ->andWhere('p.enabled = true')
            ->andWhere('c.enabled = true')
            ->setParameter('kind', PostKindEnum::STATUS)
            ->orderBy('p.dateTime', 'DESC');

        if ($startDateTime) {
            $builder
                ->andWhere('p.dateTime >= :startDateTime')
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder
                ->andWhere('p.dateTime <= :endDateTime')
                ->setParameter('endDateTime', $endDateTime);
        }

        return $builder->getQuery()->getResult();
    }

    /**
     * Die neuesten Statusbeitraege einer Stadt aus dem Zeitraum von NewsPeriod,
     * juengster zuerst.
     *
     * @return Post[]
     */
    public function findStatusPostsForCity(City $city, int $limit = 10): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.city = :city')
            ->andWhere('p.kind = :kind')
            ->andWhere('p.enabled = true')
            ->andWhere('p.dateTime >= :newsStart')
            ->setParameter('city', $city)
            ->setParameter('kind', PostKindEnum::STATUS)
            ->setParameter('newsStart', NewsPeriod::start())
            ->orderBy('p.dateTime', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function getPostsForCityRides(City $city): array
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            ->join('p.ride', 'ride')
            ->where($builder->expr()->eq('ride.city', ':city'))
            ->setParameter('city', $city);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function countPostsForThread(Thread $thread): int
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('COUNT(p.id)')
            ->where($builder->expr()->eq('p.thread', ':thread'))
            ->setParameter('thread', $thread)
            ->andWhere($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true);

        return (int) $builder->getQuery()->getSingleScalarResult();
    }

    /**
     * Sucht in Forenbeitraegen: im Text des Beitrags und im Titel seines Themas.
     *
     * LIKE statt Volltextindex — dasselbe Verfahren wie die vorhandene Seitensuche.
     * Fuer die Groessenordnung dieses Forums reicht das; ein FULLTEXT-Index waere der
     * naechste Schritt, wenn die Beitragszahl das noetig macht.
     */
    /**
     * Die Forenbeitraege eines Nutzers, juengste zuerst.
     */
    public function queryForumPostsByUser(User $user): Query
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            ->innerJoin('p.thread', 't')
            ->where($builder->expr()->eq('p.user', ':user'))
            ->setParameter('user', $user)
            ->andWhere($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
            ->andWhere(ContentPlace::openCondition(Post::class, 'p'))
            ->orderBy('p.dateTime', 'DESC');

        return $builder->getQuery();
    }

    public function querySearchInForum(string $term): Query
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            ->innerJoin('p.thread', 't')
            ->where($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
            ->andWhere(ContentPlace::openCondition(Post::class, 'p'))
            // Beide Seiten kleingeschrieben: PostgreSQL vergleicht LIKE anders als
            // MySQL schreibungsempfindlich, eine Suche nach "fahrrad" faende dort
            // kein "Fahrrad".
            ->andWhere($builder->expr()->orX(
                $builder->expr()->like('LOWER(p.text)', ':term'),
                $builder->expr()->like('LOWER(t.title)', ':term')
            ))
            // % und _ sind LIKE-Platzhalter: "100%" wuerde sonst jeden Beitrag treffen.
            ->setParameter('term', LikePattern::contains($term))
            ->orderBy('p.dateTime', 'DESC');

        return $builder->getQuery();
    }

    public function findLatestPostForThread(Thread $thread, ?Post $exclude = null): ?Post
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            ->where($builder->expr()->eq('p.thread', ':thread'))
            ->setParameter('thread', $thread)
            ->andWhere($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->orderBy('p.dateTime', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults(1);

        if (null !== $exclude && null !== $exclude->getId()) {
            // Wie beim Thema: Der Beitrag wird gerade zurueckgezogen, steht aber noch
            // als aktiviert in der Datenbank. Nach where(), das die Klausel ersetzt.
            $builder
                ->andWhere($builder->expr()->neq('p.id', ':exclude'))
                ->setParameter('exclude', $exclude->getId());
        }

        return $builder->getQuery()->getOneOrNullResult();
    }

    public function findPostsForThread(Thread $thread): array
    {
        return $this->queryPostsForThread($thread)->getResult();
    }

    /**
     * Die Abfrage statt des Ergebnisses — der Paginator braucht sie, um selbst zu begrenzen.
     */
    public function queryPostsForThread(Thread $thread): Query
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            // Jeder Beitrag zeigt Avatar, Name und Rang seines Autors; ohne Fetch-Join
            // kostet jeder weitere Autor eine eigene Abfrage.
            ->select('p', 'u')
            ->leftJoin('p.user', 'u')
            ->where($builder->expr()->eq('p.thread', ':thread'))
            ->setParameter('thread', $thread)
            ->andWhere($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->addOrderBy('p.dateTime', 'ASC')
            // Gleiche Sekunde: ohne zweites Kriterium ist die Reihenfolge zufaellig,
            // und die Seitenzahl eines Dauerlinks stimmt dann nicht mehr.
            ->addOrderBy('p.id', 'ASC');

        return $builder->getQuery();
    }

    /**
     * Der wievielte Beitrag eines Themas ist das? Aus der Position folgt die Seite,
     * auf der ein Dauerlink wie #post-42 tatsaechlich zu finden ist.
     */
    public function findPositionInThread(Post $post): int
    {
        $thread = $post->getThread();

        if (null === $thread) {
            return 1;
        }

        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('COUNT(p.id)')
            ->where($builder->expr()->eq('p.thread', ':thread'))
            ->setParameter('thread', $thread)
            ->andWhere($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->orX(
                $builder->expr()->lt('p.dateTime', ':dateTime'),
                $builder->expr()->andX(
                    $builder->expr()->eq('p.dateTime', ':dateTime'),
                    $builder->expr()->lte('p.id', ':id')
                )
            ))
            ->setParameter('dateTime', $post->getDateTime())
            ->setParameter('id', $post->getId());

        return max(1, (int) $builder->getQuery()->getSingleScalarResult());
    }

    public function findForTimelineThreadPostCollector(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null,
        ?int $limit = null
    ): array {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            // Thread mit Stadt bzw. Forum fuer object_path(thread), dazu der Verfasser
            ->join('p.thread', 'thread')
            ->addSelect('thread')
            ->leftJoin('thread.city', 'tc')
            ->addSelect('tc')
            ->leftJoin('thread.board', 'tb')
            ->addSelect('tb')
            ->leftJoin('p.user', 'u')
            ->addSelect('u')
            ->where($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->isNotNull('p.thread'))
            ->andWhere($builder->expr()->neq('p', 'thread.firstPost'))
            // Antworten zurueckgezogener Themen bleiben draussen (F14, Post::isPubliclyVisible()).
            ->andWhere($builder->expr()->eq('thread.enabled', ':threadEnabled'))
            ->setParameter('threadEnabled', true)
            ->andWhere(ContentPlace::openCondition(Post::class, 'p'));

        if ($startDateTime) {
            $builder
                ->andWhere($builder->expr()->gte('p.dateTime', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder
                ->andWhere($builder->expr()->lte('p.dateTime', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        if ($limit) {
            $builder->setMaxResults($limit);
        }

        $builder->addOrderBy('p.dateTime', 'DESC');

        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }

    public function findForTimelineRideCommentCollector(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null,
        ?int $limit = null
    ): array {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            // Tour samt Stadt (Titel, object_path) und Verfasser liest jedes Timeline-Item
            ->join('p.ride', 'r')
            ->addSelect('r')
            ->leftJoin('r.city', 'rc')
            ->addSelect('rc')
            ->leftJoin('p.user', 'u')
            ->addSelect('u')
            ->where($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->isNotNull('p.ride'))
            ->andWhere(ContentPlace::openCondition(Post::class, 'p'));

        if ($startDateTime) {
            $builder
                ->andWhere($builder->expr()->gte('p.dateTime', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder
                ->andWhere($builder->expr()->lte('p.dateTime', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        if ($limit) {
            $builder->setMaxResults($limit);
        }

        $builder->addOrderBy('p.dateTime', 'DESC');

        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }

    public function findForTimelinePhotoCommentCollector(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null,
        ?int $limit = null
    ): array {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            // Foto, dessen Tour samt Stadt und den Verfasser braucht das Gruppieren und das Item
            ->join('p.photo', 'p2')
            ->addSelect('p2')
            ->leftJoin('p2.ride', 'pr')
            ->addSelect('pr')
            ->leftJoin('pr.city', 'prc')
            ->addSelect('prc')
            ->leftJoin('p.user', 'u')
            ->addSelect('u')
            ->where($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('p2.deleted', ':deleted'))
            ->setParameter('deleted', false)
            // Die Timeline ist fuer alle gleich und zeigt das Vorschaubild:
            // nur oeffentliche Fotos — deaktivierte und solche aus Touren mit
            // eingeschraenktem Fotozugriff bleiben draussen (F13, F27).
            ->andWhere($builder->expr()->eq('p2.enabled', ':photoEnabled'))
            ->setParameter('photoEnabled', true)
            ->andWhere('pr.id IS NULL OR pr.restrictedPhotoAccess = false OR pr.restrictedPhotoAccess IS NULL')
            ->andWhere(ContentPlace::openCondition(Post::class, 'p'));

        if ($startDateTime) {
            $builder
                ->andWhere($builder->expr()->gte('p.dateTime', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder
                ->andWhere($builder->expr()->lte('p.dateTime', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        if ($limit) {
            $builder->setMaxResults($limit);
        }

        $builder->addOrderBy('p.dateTime', 'DESC');

        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }
}
