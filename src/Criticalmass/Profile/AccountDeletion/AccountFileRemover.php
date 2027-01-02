<?php declare(strict_types=1);

namespace App\Criticalmass\Profile\AccountDeletion;

use App\Criticalmass\Activity\ActivityAnalysisProvider;
use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoFileLocator;
use App\Criticalmass\Imagine\Rendition\ReplacedImageRenditions;
use App\Criticalmass\TrackAnalysis\TrackAnalysisProvider;
use App\Entity\User;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Die Dateien eines Kontos: gesammelt vor dem Loeschen, entfernt nach dem Commit.
 *
 * Dann ist das Konto schon weg. Ein Fehler wird deshalb protokolliert und haelt die
 * uebrigen Dateien nicht auf.
 */
class AccountFileRemover
{
    public function __construct(
        private readonly Connection $connection,
        private readonly HiddenPhotoFileLocator $photoFileLocator,
        private readonly ReplacedImageRenditions $replacedImageRenditions,
        private readonly TrackAnalysisProvider $trackAnalysisProvider,
        private readonly ActivityAnalysisProvider $activityAnalysisProvider,
        private readonly FilesystemOperator $trackFilesystem,
        private readonly FilesystemOperator $photoCandidateFilesystem,
        private readonly FilesystemOperator $activityFilesystem,
        #[Autowire(service: 'oneup_flysystem.flysystem_user_photo_filesystem')]
        private readonly FilesystemOperator $userPhotoFilesystem,
        private readonly string $uploadDestinationPhoto,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Innerhalb der Transaktion aufrufen, bevor etwas geaendert ist. Leert bei sichtbaren
     * Fotos den Verweis auf die Sicherungskopie, die dann mit geloescht wird.
     */
    public function collect(int $userId, ?string $profilePhoto): AccountFiles
    {
        $user = ['user' => $userId];
        $photoNames = [];
        $withoutBackup = [];

        // Gesperrt, damit eine laufende Bearbeitung bis zum Commit keinen neuen Dateinamen eintraegt.
        foreach ($this->connection->fetchAllAssociative('SELECT id, imagename, backupname, enabled AND NOT deleted AS visible FROM photo WHERE user_id = :user ORDER BY id FOR UPDATE', $user) as $photo) {
            $hasBackup = null !== $photo['backupname'] && '' !== $photo['backupname'] && $photo['backupname'] !== $photo['imagename'];

            if (!$photo['visible']) {
                $photoNames[] = $photo['imagename'];
            } elseif (!$hasBackup || !is_file($this->uploadDestinationPhoto . '/' . $photo['imagename'])) {
                // Fehlt das veroeffentlichte Bild, ist die Sicherung womoeglich die letzte Kopie.
                continue;
            } else {
                $withoutBackup[] = $photo['id'];
            }

            if ($hasBackup) {
                $photoNames[] = $photo['backupname'];
            }
        }

        if ([] !== $withoutBackup) {
            $this->connection->executeStatement(
                'UPDATE photo SET backupname = NULL, backupsize = NULL, backupmimetype = NULL WHERE id IN (:ids)',
                ['ids' => $withoutBackup],
                ['ids' => ArrayParameterType::INTEGER],
            );
        }

        /** @var list<string> $trackFiles */
        $trackFiles = $this->connection->fetchFirstColumn(
            "SELECT trackfilename FROM track WHERE user_id = :user AND trackfilename <> ''
             UNION SELECT trackfilename FROM track_candidate WHERE user_id = :user AND trackfilename <> ''",
            $user,
        );
        /** @var list<string> $photoCandidates */
        $photoCandidates = $this->connection->fetchFirstColumn("SELECT DISTINCT stagedfilename FROM photo_candidate WHERE user_id = :user AND stagedfilename <> ''", $user);
        /** @var list<array{id: int|string, updatedat: ?string, startpoint: ?int, endpoint: ?int, trackfilename: ?string}> $tracks */
        $tracks = $this->connection->fetchAllAssociative('SELECT id, updatedat, startpoint, endpoint, trackfilename FROM track WHERE user_id = :user', $user);
        /** @var list<array{id: int|string, filehash: string}> $activities */
        $activities = $this->connection->fetchAllAssociative('SELECT id, filehash FROM activity WHERE user_id = :user', $user);

        return new AccountFiles($userId, $profilePhoto, $photoNames, $trackFiles, $photoCandidates, $tracks, $activities);
    }

    public function remove(AccountFiles $files): void
    {
        if (null !== $files->profilePhoto && '' !== $files->profilePhoto) {
            $this->attempt('profile photo', fn () => $this->userPhotoFilesystem->delete($files->profilePhoto));
            $this->attempt('profile photo renditions', fn () => $this->replacedImageRenditions->remove(User::class, $files->profilePhoto));
        }

        foreach ($this->unused($files->photoNames, 'SELECT imagename FROM photo WHERE imagename IN (:names) AND deleted = false UNION SELECT backupname FROM photo WHERE backupname IN (:names) AND deleted = false') as $name) {
            foreach ($this->photoFileLocator->filesNamed([$name]) as $file) {
                $this->attempt('photo', static fn () => @unlink($file) ?: throw new \RuntimeException('unlink failed'));
            }
        }

        // Vor den Dateien: Der Punktindex findet sich nur ueber sie.
        foreach ($files->tracks as $track) {
            $updatedAt = null !== $track['updatedat'] ? new \DateTimeImmutable($track['updatedat'], new \DateTimeZone('UTC')) : null;
            $this->attempt('track analysis', fn () => $this->trackAnalysisProvider->forget((int) $track['id'], $updatedAt, $track['startpoint'], $track['endpoint'], $track['trackfilename']));
        }

        foreach ($this->unused($files->trackFiles, 'SELECT trackfilename FROM track WHERE trackfilename IN (:names) UNION SELECT trackfilename FROM track_candidate WHERE trackfilename IN (:names)') as $name) {
            $this->attempt('track', fn () => $this->trackFilesystem->delete($name));
        }

        foreach ($this->unused($files->photoCandidates, 'SELECT stagedfilename FROM photo_candidate WHERE stagedfilename IN (:names)') as $name) {
            $this->attempt('staged photo', fn () => $this->photoCandidateFilesystem->delete($name));
        }

        // Je Konto ein Verzeichnis (ActivityFileStorage).
        if ($files->userId > 0) {
            $this->attempt('activities', fn () => $this->activityFilesystem->deleteDirectory((string) $files->userId));
        }

        foreach ($files->activities as $activity) {
            $this->attempt('activity analysis', fn () => $this->activityAnalysisProvider->forget((int) $activity['id'], $activity['filehash']));
        }
    }

    /**
     * Ohne die Namen, die noch eine Zeile benutzt; aeltere Uploads teilen sich teils
     * eine Datei.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function unused(array $names, string $usedNamesSql): array
    {
        $unused = [];

        foreach (array_chunk(array_values(array_unique($names)), 1000) as $chunk) {
            $used = $this->connection->fetchFirstColumn($usedNamesSql, ['names' => $chunk], ['names' => ArrayParameterType::STRING]);
            $unused = [...$unused, ...array_values(array_diff($chunk, $used))];
        }

        return $unused;
    }

    /**
     * @param \Closure(): mixed $removal
     */
    private function attempt(string $kind, \Closure $removal): void
    {
        try {
            $removal();
        } catch (\Throwable $exception) {
            $this->logger->error('A file of a deleted account could not be removed', ['kind' => $kind, 'exception' => $exception]);
        }
    }
}
