<?php declare(strict_types=1);

namespace App\Criticalmass\Upload;

use App\Criticalmass\MassTrackImport\ExistingTracks\ExistingTrackFinder;
use App\Criticalmass\MassTrackImport\FileTrackImporter\FileTrackImporterInterface;
use App\Criticalmass\MassTrackImport\Matching\TrackPoint;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\NoRecordingTimeException;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\TrackFileFormat;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\UploadedTrackCandidateFactory;
use App\Criticalmass\PhotoImport\PhotoCandidate\PhotoCandidateFactory;
use App\Criticalmass\PhotoImport\PhotoCandidateImporter\PhotoCandidateImporterInterface;
use App\Entity\Photo;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use App\Repository\PhotoImportCandidateRepository;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;

/**
 * Upload auf der Tourseite: Die Tour steht fest, also wird nichts zugeordnet und nichts
 * geparkt — ein Foto oder Track hängt nach dem Aufruf an der Tour und ist sichtbar.
 *
 * Die Datei läuft dabei durch dieselbe Aufbereitung wie beim gemeinsamen Upload
 * (HEIC → JPEG, FIT/TCX/.gz → GPX) und wird über die Kandidaten-Importer übernommen,
 * damit Anreicherung, Strava-Ersatz und Aufräumen an genau einer Stelle bleiben.
 */
class RideUploader implements RideUploaderInterface
{
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif'];

    private const TRACK_CANDIDATE_DIRECTORY = 'candidates';

    public function __construct(
        private readonly UploadedTrackCandidateFactory $trackCandidateFactory,
        private readonly PhotoCandidateFactory $photoCandidateFactory,
        private readonly FileTrackImporterInterface $fileTrackImporter,
        private readonly PhotoCandidateImporterInterface $photoCandidateImporter,
        private readonly ExistingTrackFinder $existingTrackFinder,
        private readonly PhotoImportCandidateRepository $photoCandidateRepository,
        private readonly FilesystemOperator $trackFilesystem,
        private readonly FilesystemOperator $photoCandidateFilesystem,
        private readonly ManagerRegistry $registry,
        private readonly string $uploadDestinationPhoto,
    ) {
    }

    public function upload(string $filePath, string $originalName, User $user, Ride $ride): UploadResult
    {
        // time() statt new DateTime(): Die Tests stellen die Uhr über ClockMock.
        if ($ride->getDateTime()->getTimestamp() > time()) {
            throw new \RuntimeException('Die Tour hat noch nicht stattgefunden.');
        }

        if (null !== TrackFileFormat::detect($originalName)) {
            return $this->uploadTrack($filePath, $originalName, $user, $ride);
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (in_array($extension, self::IMAGE_EXTENSIONS, true)) {
            return $this->uploadPhoto($filePath, $originalName, $user, $ride);
        }

        throw new \RuntimeException(sprintf(
            'Das Dateiformat „.%s“ wird nicht unterstützt — erlaubt sind GPX-/FIT-/TCX-Tracks (auch als .gz) und Bilddateien (JPG, PNG, WebP, GIF, HEIC).',
            $extension,
        ));
    }

    private function uploadTrack(string $filePath, string $originalName, User $user, Ride $ride): UploadResult
    {
        try {
            $parsed = $this->trackCandidateFactory->createFromUpload($filePath, $originalName, $user);
        } catch (NoRecordingTimeException) {
            throw new \RuntimeException('Die Datei enthält keine Aufzeichnungszeit.');
        }

        $this->assertRecordedOnRideDay($parsed->getPoints(), $ride);

        if ($this->existingTrackFinder->find($user, $ride)->hasOwnFile()) {
            return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_DUPLICATE, 'Zu dieser Tour hast du schon einen Track.');
        }

        $manager = $this->registry->getManager();
        $fileHash = (string) $parsed->getCandidate()->getFileHash();

        // Dieselbe Datei kann vom gemeinsamen Upload noch zur Prüfung liegen — dann wird
        // dieser Kandidat übernommen statt eines zweiten angelegt.
        $candidate = $manager->getRepository(TrackImportCandidate::class)->findOneBy(['user' => $user, 'fileHash' => $fileHash])
            ?? $parsed->getCandidate();

        $storagePath = $candidate->getTrackFilename() ?? sprintf('%s/%s.gpx', self::TRACK_CANDIDATE_DIRECTORY, $fileHash);

        if (!$this->trackFilesystem->fileExists($storagePath)) {
            $this->trackFilesystem->write($storagePath, $parsed->getGpxXml());
        }

        $candidate->setTrackFilename($storagePath);
        $candidate->setRide($ride);

        $manager->persist($candidate);
        $manager->flush();

        $this->fileTrackImporter->importCandidate($candidate);

        return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_PUBLISHED, 'Track hinzugefügt.');
    }

    private function uploadPhoto(string $filePath, string $originalName, User $user, Ride $ride): UploadResult
    {
        $parsed = $this->photoCandidateFactory->createFromUpload($filePath, $originalName, $user);
        $bytes = $parsed->getImageBytes();

        if (false === @getimagesizefromstring($bytes)) {
            throw new \RuntimeException('Die Datei ist kein gültiges Bild und konnte nicht verarbeitet werden.');
        }

        if ($this->photoAlreadyOnRide($user, $ride, $bytes)) {
            return new UploadResult(UploadResult::KIND_PHOTO, UploadResult::STATUS_DUPLICATE, 'Dieses Foto hast du zu dieser Tour schon hochgeladen.');
        }

        $manager = $this->registry->getManager();
        $fileHash = (string) $parsed->getCandidate()->getFileHash();

        $candidate = $this->photoCandidateRepository->findOneByUserAndFileHash($user, $fileHash) ?? $parsed->getCandidate();
        $storagePath = (string) $candidate->getStagedFilename();

        if (!$this->photoCandidateFilesystem->fileExists($storagePath)) {
            $this->photoCandidateFilesystem->write($storagePath, $bytes);
        }

        $manager->persist($candidate);
        $manager->flush();

        if ([] === $this->photoCandidateImporter->importGallery([$candidate], $ride)) {
            throw new \RuntimeException('Das Foto konnte nicht gespeichert werden.');
        }

        return new UploadResult(UploadResult::KIND_PHOTO, UploadResult::STATUS_PUBLISHED, 'Foto hinzugefügt.');
    }

    /**
     * Ein Track gehört zur Tour, wenn die Aufzeichnung den Tag der Tour berührt — gerechnet
     * in der Zeitzone der Stadt, damit auch eine Fahrt über Mitternacht zählt.
     *
     * @param list<TrackPoint> $points
     */
    private function assertRecordedOnRideDay(array $points, Ride $ride): void
    {
        $timezone = new \DateTimeZone($ride->getCity()?->getTimezone() ?: 'UTC');

        $dayStart = \DateTimeImmutable::createFromInterface($ride->getDateTime())->setTimezone($timezone)->setTime(0, 0);
        $dayEnd = $dayStart->modify('+1 day');

        $first = $points[0]->timestamp;
        $last = $points[count($points) - 1]->timestamp;

        if ($first < $dayEnd->getTimestamp() && $last >= $dayStart->getTimestamp()) {
            return;
        }

        throw new \RuntimeException(sprintf(
            'Die Aufzeichnung ist vom %s, die Tour war am %s.',
            (new \DateTimeImmutable('@' . $first))->setTimezone($timezone)->format('d.m.Y'),
            $dayStart->format('d.m.Y'),
        ));
    }

    /**
     * Fotos tragen keinen Hash. Dieselbe Datei hat dieselbe Größe; ob sie es wirklich ist,
     * entscheidet der Vergleich mit der gespeicherten Datei.
     */
    private function photoAlreadyOnRide(User $user, Ride $ride, string $bytes): bool
    {
        $sameSize = $this->registry->getRepository(Photo::class)->findBy([
            'user' => $user,
            'ride' => $ride,
            'imageSize' => strlen($bytes),
            'deleted' => false,
        ]);

        $hash = sha1($bytes);

        foreach ($sameSize as $photo) {
            $path = sprintf('%s/%s', $this->uploadDestinationPhoto, $photo->getImageName());

            if (is_file($path) && sha1_file($path) === $hash) {
                return true;
            }
        }

        return false;
    }
}
