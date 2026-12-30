<?php declare(strict_types=1);

namespace App\Criticalmass\Profile\AccountDeletion;

use App\Criticalmass\Timeline\CachedTimeline;
use App\Entity\Photo;
use App\Entity\Track;
use App\Entity\User;
use App\Enum\PostReportStatusEnum;
use App\OAuth2\TokenSubject;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Loescht ein Konto auf Wunsch seines Inhabers (#1711).
 *
 * Persoenliches verschwindet: das Konto selbst, Passkeys, Tokens, verbundene Apps, Abos,
 * Teilnahmen, private Aktivitaeten und Routen, offene Uploads. Was die Person oeffentlich
 * beigetragen hat (Beitraege, Fotos, Tracks, Schaetzungen, Staedte, Touren, Zyklen), bleibt
 * ohne Verweis auf ein Konto stehen. Was davon nicht oeffentlich war (ausgeblendet,
 * geloescht, zurueckgezogen), wird geleert.
 *
 * Alles in der Datenbank geschieht in einer Transaktion; Dateien loescht danach der
 * {@see AccountFileRemover}. Eine neue Tabelle mit Verweis auf `app_user` muss hier
 * entschieden werden, sonst scheitert AccountDeleterTest.
 */
class AccountDeleter
{
    /** Verweise, die geleert werden: Der Datensatz bleibt, der Name faellt weg. */
    public const array ANONYMIZED = [
        'api_token' => ['decided_by_id'],
        'city' => ['user_id'],
        'city_cycle' => ['user_id'],
        'frontpage_teaser' => ['user_id'],
        'mcp_write_log' => ['user_id'],
        'photo' => ['user_id'],
        'post' => ['user_id', 'updated_by_user_id'],
        'post_report' => ['reporter_id', 'decided_by_id'],
        'ride' => ['user_id'],
        'ride_estimate' => ['user_id'],
        'ride_route' => ['user_id', 'disabled_by_id'],
        'social_network_profile' => ['createdby_id', 'user_id'],
        'subride' => ['user_id'],
        'track' => ['user_id'],
    ];

    /** Zeilen, die mit dem Konto verschwinden (je Spalte `user_id`). */
    public const array DELETED = [
        'activity',
        'api_token',
        'forum_subscription',
        'participation',
        'photo_candidate',
        'planned_route',
        'track_candidate',
        'webauthn_credential',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccountFileRemover $fileRemover,
    ) {
    }

    public function delete(User $user): void
    {
        $userId = (int) $user->getId();

        /** @var AccountFiles|null $files */
        $files = $this->entityManager->wrapInTransaction(function () use ($user, $userId): ?AccountFiles {
            $connection = $this->entityManager->getConnection();

            // Haelt alles an, was gerade noch etwas fuer dieses Konto speichern will: Jeder
            // Fremdschluessel auf die Zeile wartet und scheitert danach.
            $row = $connection->fetchAssociative('SELECT imagename FROM app_user WHERE id = :user FOR UPDATE', ['user' => $userId]);

            if (false === $row) {
                return null;
            }

            $files = $this->fileRemover->collect($userId, $row['imagename']);

            $this->clearHiddenContent($user);
            $this->clearPersonalFields($connection, $userId);
            $this->deleteAccess($connection, $user, $userId);

            foreach (self::ANONYMIZED as $table => $columns) {
                foreach ($columns as $column) {
                    $connection->executeStatement(sprintf('UPDATE %1$s SET %2$s = NULL WHERE %2$s = :user', $table, $column), ['user' => $userId]);
                }
            }

            $rideIds = $connection->fetchFirstColumn('SELECT DISTINCT ride_id FROM participation WHERE user_id = :user AND ride_id IS NOT NULL ORDER BY ride_id', ['user' => $userId]);

            foreach (self::DELETED as $table) {
                $connection->executeStatement(sprintf('DELETE FROM %s WHERE user_id = :user', $table), ['user' => $userId]);
            }

            $this->recountParticipations($connection, $rideIds);

            $connection->executeStatement('DELETE FROM app_user WHERE id = :user', ['user' => $userId]);

            return $files;
        });

        // Die geladenen Objekte kennen das Konto noch.
        $this->entityManager->clear();

        if (null === $files) {
            return;
        }

        $this->fileRemover->remove($files);
        CachedTimeline::clearCache();
    }

    /**
     * Ausgeblendete und geloeschte Tracks und Fotos waren schon vorher nicht mehr
     * oeffentlich; ohne Konto kann sie niemand wieder einblenden.
     */
    private function clearHiddenContent(User $user): void
    {
        foreach ($this->hiddenContentOf(Track::class, $user) as $track) {
            $track->clearRecording();
        }

        foreach ($this->hiddenContentOf(Photo::class, $user) as $photo) {
            $photo->clearCaptureData();
        }

        $this->entityManager->flush();
    }

    /**
     * @template T of Track|Photo
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function hiddenContentOf(string $class, User $user): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from($class, 'c')
            ->where('c.user = :user')
            ->andWhere('c.deleted = true OR c.enabled = false')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
    }

    private function clearPersonalFields(Connection $connection, int $userId): void
    {
        $parameters = ['user' => $userId];

        // Die Originaldatei enthaelt auch die abgeschnittenen Enden, Geraetenamen und Puls.
        // Oeffentlich war nur der Verlauf in track_polyline, und der bleibt.
        $connection->executeStatement(
            'UPDATE track SET username = NULL, stravaactitityid = NULL, app = NULL, trackfilename = NULL, tracksize = NULL, trackmimetype = NULL,
                startpoint = NULL, endpoint = NULL, latlnglist = NULL, linestring = NULL WHERE user_id = :user',
            $parameters,
        );

        // Wer seine Bilder vor Gaesten verschwimmen liess, meinte das auch ohne Konto.
        $connection->executeStatement(
            'UPDATE photo SET blurred_without_owner = true WHERE user_id = :user AND EXISTS (SELECT 1 FROM app_user u WHERE u.id = photo.user_id AND u.blurgalleries = true)',
            $parameters,
        );

        $connection->executeStatement('UPDATE photo SET description = NULL WHERE user_id = :user AND (deleted = true OR enabled = false)', $parameters);
        $connection->executeStatement('UPDATE ride_estimate SET latitude = NULL, longitude = NULL WHERE user_id = :user', $parameters);
        $connection->executeStatement('UPDATE post SET latitude = NULL, longitude = NULL WHERE user_id = :user', $parameters);

        // Zurueckgezogene Beitraege, auch die in zurueckgezogenen Themen, ausser es ist noch ueber eine Meldung zu entscheiden.
        $connection->executeStatement(
            "UPDATE post SET message = '' WHERE user_id = :user
                AND (enabled = false OR EXISTS (SELECT 1 FROM thread t WHERE t.id = post.thread_id AND t.enabled = false))
                AND NOT EXISTS (SELECT 1 FROM post_report r WHERE r.post_id = post.id AND r.status = :open)",
            [...$parameters, 'open' => PostReportStatusEnum::OPEN->value],
        );

        $connection->executeStatement('UPDATE post_report SET reporteremail = NULL WHERE reporter_id = :user', $parameters);
        $connection->executeStatement('UPDATE mcp_write_log SET client_id = NULL WHERE user_id = :user', $parameters);
        $connection->executeStatement("UPDATE ride_route SET polyline = '', elevations = NULL WHERE user_id = :user AND enabled = false", $parameters);

        // Eigene Profile der Person; die von Staedten und Touren bleiben.
        $connection->executeStatement(
            'DELETE FROM social_network_profile WHERE user_id = :user AND city_id IS NULL AND ride_id IS NULL AND subride_id IS NULL',
            $parameters,
        );
    }

    /**
     * Zugaenge ohne Fremdschluessel auf das Konto: Protokolle der API-Tokens und die
     * Tokens verbundener Apps.
     */
    private function deleteAccess(Connection $connection, User $user, int $userId): void
    {
        foreach (['api_access_log', 'api_access_daily'] as $table) {
            $connection->executeStatement(
                sprintf('DELETE FROM %s WHERE api_token_id IN (SELECT id FROM api_token WHERE user_id = :user)', $table),
                ['user' => $userId],
            );
        }

        $subjects = ['subjects' => TokenSubject::allOf($user)];
        $types = ['subjects' => ArrayParameterType::STRING];

        $connection->executeStatement(
            'DELETE FROM oauth2_refresh_token WHERE access_token IN (SELECT identifier FROM oauth2_access_token WHERE useridentifier IN (:subjects))',
            $subjects,
            $types,
        );
        $connection->executeStatement('DELETE FROM oauth2_access_token WHERE useridentifier IN (:subjects)', $subjects, $types);
        $connection->executeStatement('DELETE FROM oauth2_authorization_code WHERE useridentifier IN (:subjects)', $subjects, $types);
    }

    /**
     * Wie RideParticipationCalculator, aber fuer alle Touren auf einmal.
     *
     * @param list<int|string> $rideIds
     */
    private function recountParticipations(Connection $connection, array $rideIds): void
    {
        if ([] === $rideIds) {
            return;
        }

        $connection->executeStatement(
            'UPDATE ride SET
                participationsnumberyes = (SELECT COUNT(*) FROM participation p WHERE p.ride_id = ride.id AND p.duplicate = false AND p.goingyes = true AND p.goingmaybe = false AND p.goingno = false),
                participationsnumbermaybe = (SELECT COUNT(*) FROM participation p WHERE p.ride_id = ride.id AND p.duplicate = false AND p.goingyes = false AND p.goingmaybe = true AND p.goingno = false),
                participationsnumberno = (SELECT COUNT(*) FROM participation p WHERE p.ride_id = ride.id AND p.duplicate = false AND p.goingyes = false AND p.goingmaybe = false AND p.goingno = true)
            WHERE id IN (:rides)',
            ['rides' => $rideIds],
            ['rides' => ArrayParameterType::INTEGER],
        );
    }
}
