<?php declare(strict_types=1);

namespace App\Criticalmass\DataQuery\Query;

use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Thread;
use Doctrine\ORM\QueryBuilder;
use MalteHuebner\DataQueryBundle\Query\AbstractQuery;
use MalteHuebner\DataQueryBundle\Query\OrmQueryInterface;

/**
 * Nimmt Beitraege aus zurueckgezogenen Themen und Kommentare an nicht
 * oeffentlichen Fotos schon in der Abfrage heraus (F14), wie Post::isPubliclyVisible().
 *
 * `enabled` des Beitrags selbst filtert DataQuery ueber DefaultBooleanValue.
 * Ohne Request-Parameter ist die Abfrage immer gueltig und haengt an jeder
 * DataQuery-Abfrage, wirkt aber nur auf Post.
 */
class VisiblePostQuery extends AbstractQuery implements OrmQueryInterface
{
    public function createOrmQuery(QueryBuilder $queryBuilder): QueryBuilder
    {
        if (Post::class !== $this->entityFqcn) {
            return $queryBuilder;
        }

        $alias = $queryBuilder->getRootAliases()[0];

        $queryBuilder
            ->andWhere(sprintf(
                'NOT EXISTS (SELECT visible_post_thread.id FROM %s visible_post_thread WHERE visible_post_thread.id = IDENTITY(%s.thread) AND visible_post_thread.enabled = false)',
                Thread::class,
                $alias,
            ))
            ->andWhere(sprintf(
                'NOT EXISTS (SELECT visible_post_photo.id FROM %s visible_post_photo LEFT JOIN visible_post_photo.ride visible_post_photo_ride WHERE visible_post_photo.id = IDENTITY(%s.photo) AND (visible_post_photo.enabled = false OR visible_post_photo.deleted = true OR visible_post_photo_ride.restrictedPhotoAccess = true))',
                Photo::class,
                $alias,
            ));

        return $queryBuilder;
    }
}
