<?php declare(strict_types=1);

namespace App\Criticalmass\DataExport;

use App\Entity\ApiToken;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Participation;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Packt alles, was criticalmass.in zu einem Nutzer speichert, in ein ZIP:
 * Profil, Teilnahmen, Tracks samt GPX-Dateien und eine Liste der Fotos.
 * Die Originalfotos selbst liegen nicht bei — bei manchen Konten wären das
 * Gigabytes —, die Liste verlinkt sie.
 */
class UserDataExporter
{
    private const string UTF8_BOM = "\xEF\xBB\xBF";

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ObjectRouterInterface $objectRouter,
        private readonly string $uploadDestinationTrack,
    ) {
    }

    /**
     * Schreibt das ZIP in eine temporäre Datei und gibt ihren Pfad zurück. Der
     * Aufrufer löscht sie nach dem Ausliefern.
     */
    public function export(User $user): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cm-export-');

        if (false === $path) {
            throw new \RuntimeException('Could not create a temporary file for the export.');
        }

        $zip = new \ZipArchive();

        if (true !== $zip->open($path, \ZipArchive::OVERWRITE)) {
            throw new \RuntimeException('Could not open the export archive.');
        }

        $zip->addFromString('profil.json', (string) json_encode($this->profile($user), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        $zip->addFromString('teilnahmen.csv', $this->participations($user));
        $zip->addFromString('fotos.csv', $this->photos($user));

        [$tracksCsv, $gpxFiles] = $this->tracks($user);
        $zip->addFromString('tracks.csv', $tracksCsv);

        foreach ($gpxFiles as $name => $file) {
            $zip->addFile($file, 'tracks/' . $name);
        }

        $zip->close();

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(User $user): array
    {
        return [
            'benutzername' => $user->getUsername(),
            'email' => $user->getEmail(),
            'angelegt' => $user->getCreatedAt()?->format(\DATE_ATOM),
            'farbe' => sprintf('#%02x%02x%02x', $user->getColorRed(), $user->getColorGreen(), $user->getColorBlue()),
            'api_tokens' => array_map(static fn (ApiToken $apiToken): array => [
                'name' => $apiToken->getName(),
                'zweck' => $apiToken->getPurpose(),
                'zugang' => $apiToken->getVariant()->label(),
                'angelegt' => $apiToken->getCreatedAt()->format(\DATE_ATOM),
                'zuletzt_benutzt' => $apiToken->getLastUsedAt()?->format(\DATE_ATOM),
                'widerrufen' => $apiToken->getRevokedAt()?->format(\DATE_ATOM),
            ], $this->entityManager->getRepository(ApiToken::class)->findBy(['user' => $user], ['id' => 'ASC'])),
        ];
    }

    private function participations(User $user): string
    {
        /** @var list<Participation> $participations */
        $participations = $this->entityManager->createQueryBuilder()
            ->select('p', 'r', 'c')
            ->from(Participation::class, 'p')
            ->join('p.ride', 'r')
            ->join('r.city', 'c')
            ->where('p.user = :user')
            ->setParameter('user', $user)
            ->orderBy('r.dateTime', 'ASC')
            ->getQuery()
            ->getResult();

        $rows = [['datum', 'uhrzeit', 'stadt', 'tour', 'antwort', 'adresse']];

        foreach ($participations as $participation) {
            $ride = $participation->getRide();
            $answer = match (true) {
                $participation->getGoingYes() => 'ja',
                $participation->getGoingMaybe() => 'vielleicht',
                default => 'nein',
            };

            $rows[] = [...$this->rideColumns($ride), $answer, $ride ? $this->objectRouter->generate($ride, null, [], UrlGeneratorInterface::ABSOLUTE_URL) : ''];
        }

        return $this->csv($rows);
    }

    /**
     * @return array{string, array<string, string>} CSV und GPX-Dateien (Name im ZIP → Pfad)
     */
    private function tracks(User $user): array
    {
        /** @var list<Track> $tracks */
        $tracks = $this->entityManager->getRepository(Track::class)->findBy(['user' => $user], ['id' => 'ASC']);

        $rows = [['datum', 'uhrzeit', 'stadt', 'tour', 'km', 'start', 'ende', 'status', 'datei']];
        $files = [];

        foreach ($tracks as $track) {
            $file = $track->getTrackFilename() ? sprintf('%s/%s', $this->uploadDestinationTrack, $track->getTrackFilename()) : null;
            $name = '';

            if ($file && is_file($file) && is_readable($file)) {
                $name = sprintf('%d.gpx', $track->getId());
                $files[$name] = $file;
            }

            $rows[] = [
                ...$this->rideColumns($track->getRide()),
                null !== $track->getDistance() ? number_format($track->getDistance(), 2, '.', '') : '',
                $track->getStartDateTime()?->format(\DATE_ATOM) ?? '',
                $track->getEndDateTime()?->format(\DATE_ATOM) ?? '',
                $this->status($track->getEnabled(), $track->getDeleted()),
                $name ? 'tracks/' . $name : '',
            ];
        }

        return [$this->csv($rows), $files];
    }

    private function photos(User $user): string
    {
        /** @var list<Photo> $photos */
        $photos = $this->entityManager->getRepository(Photo::class)->findBy(['user' => $user], ['id' => 'ASC']);

        $rows = [['datum', 'uhrzeit', 'stadt', 'tour', 'beschreibung', 'status', 'seite', 'original']];

        foreach ($photos as $photo) {
            $visible = $photo->isEnabled() && !$photo->isDeleted();

            $rows[] = [
                ...$this->rideColumns($photo->getRide()),
                (string) $photo->getDescription(),
                $this->status($photo->isEnabled(), $photo->isDeleted()),
                $visible ? $this->objectRouter->generate($photo, null, [], UrlGeneratorInterface::ABSOLUTE_URL) : '',
                $visible && $photo->getImageName() ? $this->objectRouter->generate($photo, 'caldera_criticalmass_photo_download', [], UrlGeneratorInterface::ABSOLUTE_URL) : '',
            ];
        }

        return $this->csv($rows);
    }

    /**
     * @return array{string, string, string, string} Datum und Uhrzeit in Ortszeit, Stadt, Tourtitel
     */
    private function rideColumns(?Ride $ride): array
    {
        if (null === $ride || null === $ride->getDateTime()) {
            return ['', '', '', ''];
        }

        $local = \DateTimeImmutable::createFromInterface($ride->getDateTime())
            ->setTimezone(new \DateTimeZone($ride->getCity()?->getTimezone() ?: 'Europe/Berlin'));

        return [$local->format('Y-m-d'), $local->format('H:i'), (string) $ride->getCity()?->getCity(), (string) $ride->getTitle()];
    }

    private function status(bool $enabled, bool $deleted): string
    {
        return match (true) {
            $deleted => 'gelöscht',
            !$enabled => 'deaktiviert',
            default => 'sichtbar',
        };
    }

    /**
     * @param list<list<string>> $rows
     */
    private function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');

        if (false === $handle) {
            throw new \RuntimeException('Could not open a temporary stream.');
        }

        foreach ($rows as $row) {
            fputcsv($handle, $row, ';', '"', '');
        }

        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return self::UTF8_BOM . $content;
    }
}
