<?php declare(strict_types=1);

namespace App\Criticalmass\DataExport;

use App\Criticalmass\PlannedRoute\PlannedRouteGpxWriter;
use App\Criticalmass\RideRoute\RideRouteGpx;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\ApiAccessLog;
use App\Entity\ApiToken;
use App\Entity\ForumSubscription;
use App\Entity\McpWriteLog;
use App\Entity\Participation;
use App\Entity\Photo;
use App\Entity\PhotoImportCandidate;
use App\Entity\PlannedRoute;
use App\Entity\Post;
use App\Entity\PostReport;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\RideRoute;
use App\Entity\SocialNetworkProfile;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use App\Entity\WebauthnCredential;
use App\OAuth2\ConnectedApp;
use App\OAuth2\ConnectedApps;
use App\Security\ApiToken\ApiScope;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Packt in ein ZIP, was criticalmass.in zu einem Nutzer speichert: Profil samt
 * Passkeys, API-Tokens und verbundenen Apps, Teilnahmen, Tracks, Routen und
 * Routenverläufe samt GPX-Dateien, Beiträge, Schätzungen, Abos, Meldungen,
 * Social-Media-Profile, offene Uploads samt GPX-Dateien der Tracks, Zugriffsprotokolle
 * und eine Liste der Fotos mit Aufnahmedaten.
 *
 * Die Originalfotos selbst (auch die offener Uploads) liegen nicht bei — bei manchen Konten wären das
 * Gigabytes —, die Liste verlinkt sie. Zugangsgeheimnisse (Token-Hashes,
 * Schlüssel, Zugriffstokens der Anbieter) stehen nie im Export. Es fehlen die
 * privaten Aktivitäten ({@see \App\Entity\Activity}) und die Angabe, welche
 * Städte, Touren und Zyklen jemand angelegt oder zuletzt bearbeitet hat.
 */
class UserDataExporter
{
    private const string UTF8_BOM = "\xEF\xBB\xBF";

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ObjectRouterInterface $objectRouter,
        private readonly ConnectedApps $connectedApps,
        private readonly PlannedRouteGpxWriter $plannedRouteGpxWriter,
        private readonly RideRouteGpx $rideRouteGpx,
        private readonly string $uploadDestinationTrack,
    ) {
    }

    /**
     * Schreibt das ZIP in eine temporäre Datei und gibt ihren Pfad zurück. Der
     * Aufrufer löscht sie nach dem Ausliefern.
     */
    public function export(User $user): string
    {
        $path = $this->temporaryFile();
        $apiAccesses = $this->temporaryFile();

        try {
            $this->writeArchive($user, $path, $apiAccesses);
        } finally {
            unlink($apiAccesses);
        }

        return $path;
    }

    /**
     * @param string $apiAccesses Hilfsdatei für das Zugriffsprotokoll; ZipArchive liest sie erst beim Schließen
     */
    private function writeArchive(User $user, string $path, string $apiAccesses): void
    {
        $zip = new \ZipArchive();

        if (true !== $zip->open($path, \ZipArchive::OVERWRITE)) {
            throw new \RuntimeException('Could not open the export archive.');
        }

        $zip->addFromString('profil.json', (string) json_encode($this->profile($user), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        $zip->addFromString('teilnahmen.csv', $this->participations($user));
        $zip->addFromString('fotos.csv', $this->photos($user));

        [$tracksCsv, $gpxFiles] = $this->tracks($user);
        $zip->addFromString('tracks.csv', $tracksCsv);

        [$uploadsCsv, $uploadFiles] = $this->uploadCandidates($user);

        foreach ($gpxFiles + $uploadFiles as $name => $file) {
            $zip->addFile($file, $name);
        }

        $zip->addFromString('beitraege.csv', $this->posts($user));
        $zip->addFromString('schaetzungen.csv', $this->estimates($user));
        $zip->addFromString('forum-abos.csv', $this->subscriptions($user));
        $zip->addFromString('meldungen.csv', $this->reports($user));
        $zip->addFromString('social-media-profile.csv', $this->socialNetworkProfiles($user));
        $zip->addFromString('offene-uploads.csv', $uploadsCsv);

        $this->writeApiAccesses($user, $apiAccesses);
        $zip->addFile($apiAccesses, 'api-zugriffe.csv');

        $zip->addFromString('app-schreibzugriffe.csv', $this->appWrites($user));

        foreach ([...$this->plannedRoutes($user), ...$this->rideRoutes($user)] as $name => $content) {
            $zip->addFromString($name, $content);
        }

        if (!$zip->close()) {
            throw new \RuntimeException('Could not write the export archive.');
        }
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
            'letzter_login' => $user->getLastLogin()?->format(\DATE_ATOM),
            'facebook_id' => $user->getFacebookId(),
            'strava_id' => $user->getStravaId(),
            'profilfoto' => $user->getImageName(),
            'galerien_verschwommen' => $user->getBlurGalleries(),
            'forum_benachrichtigungen' => $user->wantsForumNotifications(),
            'farbe' => sprintf('#%02x%02x%02x', $user->getColorRed(), $user->getColorGreen(), $user->getColorBlue()),
            'api_tokens' => array_map(static fn (ApiToken $apiToken): array => [
                'name' => $apiToken->getName(),
                'zweck' => $apiToken->getPurpose(),
                'zugang' => $apiToken->getVariant()->label(),
                'rechte' => array_map(static fn (ApiScope $scope): string => $scope->value, $apiToken->getGrantedScopes()),
                'angelegt' => $apiToken->getCreatedAt()->format(\DATE_ATOM),
                'zuletzt_benutzt' => $apiToken->getLastUsedAt()?->format(\DATE_ATOM),
                'widerrufen' => $apiToken->getRevokedAt()?->format(\DATE_ATOM),
            ], $this->entityManager->getRepository(ApiToken::class)->findBy(['user' => $user], ['id' => 'ASC'])),
            'passkeys' => array_map(static fn (WebauthnCredential $credential): array => [
                'name' => $credential->getName(),
                'angelegt' => $credential->getCreatedAt()?->format(\DATE_ATOM),
                'zuletzt_benutzt' => $credential->getLastUsedAt()?->format(\DATE_ATOM),
            ], $this->entityManager->getRepository(WebauthnCredential::class)->findBy(['user' => $user], ['id' => 'ASC'])),
            'verbundene_apps' => array_map(static fn (ConnectedApp $app): array => [
                'name' => $app->name,
                'rechte' => $app->scopeLabels,
                'gueltig_bis' => $app->validUntil->format(\DATE_ATOM),
            ], $this->connectedApps->findForUser($user)),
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
            $file = $this->trackFile($track->getTrackFilename());
            $name = '';

            if (null !== $file) {
                $name = sprintf('tracks/%d.gpx', $track->getId());
                $files[$name] = $file;
            }

            $rows[] = [
                ...$this->rideColumns($track->getRide()),
                null !== $track->getDistance() ? number_format($track->getDistance(), 2, '.', '') : '',
                $track->getStartDateTime()?->format(\DATE_ATOM) ?? '',
                $track->getEndDateTime()?->format(\DATE_ATOM) ?? '',
                $this->status($track->getEnabled(), $track->getDeleted()),
                $name,
            ];
        }

        return [$this->csv($rows), $files];
    }

    private function photos(User $user): string
    {
        /** @var list<Photo> $photos */
        $photos = $this->entityManager->getRepository(Photo::class)->findBy(['user' => $user], ['id' => 'ASC']);

        $rows = [['datum', 'uhrzeit', 'stadt', 'tour', 'beschreibung', 'status', 'seite', 'original', 'aufgenommen', 'hochgeladen', 'breitengrad', 'laengengrad', 'ort', 'kamera', 'belichtung', 'blende', 'iso', 'brennweite']];

        foreach ($photos as $photo) {
            $visible = $photo->isEnabled() && !$photo->isDeleted();

            $rows[] = [
                ...$this->rideColumns($photo->getRide()),
                (string) $photo->getDescription(),
                $this->status($photo->isEnabled(), $photo->isDeleted()),
                $visible ? $this->objectRouter->generate($photo, null, [], UrlGeneratorInterface::ABSOLUTE_URL) : '',
                $visible && $photo->getImageName() ? $this->objectRouter->generate($photo, 'caldera_criticalmass_photo_download', [], UrlGeneratorInterface::ABSOLUTE_URL) : '',
                $this->time($photo->getExifCreationDate()),
                $this->time($photo->getCreationDateTime()),
                (string) $photo->getLatitude(),
                (string) $photo->getLongitude(),
                (string) $photo->getLocation(),
                (string) $photo->getExifCamera(),
                (string) $photo->getExifExposure(),
                (string) $photo->getExifAperture(),
                (string) $photo->getExifIso(),
                (string) $photo->getExifFocalLength(),
            ];
        }

        return $this->csv($rows);
    }

    /**
     * Forenbeiträge, Kommentare und Statusbeiträge, auch ausgeblendete.
     */
    private function posts(User $user): string
    {
        // Die Zeit einzeln: Der Getter verträgt keine alten Zeilen ohne Datum.
        /** @var list<array{0: Post, writtenAt: ?\DateTime}> $posts */
        $posts = $this->entityManager->createQueryBuilder()
            ->select('p', 't', 'r', 'c', 'rc', 'p.dateTime AS writtenAt')
            ->from(Post::class, 'p')
            ->leftJoin('p.thread', 't')
            ->leftJoin('p.city', 'c')
            ->leftJoin('p.ride', 'r')
            ->leftJoin('r.city', 'rc')
            ->where('p.user = :user')
            ->setParameter('user', $user)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();

        $rows = [['geschrieben', 'bearbeitet', 'art', 'thema', 'stadt', 'tour', 'foto', 'breitengrad', 'laengengrad', 'status', 'text']];

        foreach ($posts as ['0' => $post, 'writtenAt' => $writtenAt]) {
            $rows[] = [
                $this->time($writtenAt),
                $this->time($post->getUpdatedAt()),
                $post->getKind()->label(),
                (string) $post->getThread()?->getTitle(),
                (string) ($post->getCity() ?? $post->getRide()?->getCity())?->getCity(),
                (string) $post->getRide()?->getTitle(),
                (string) $post->getPhotoId(),
                (string) $post->getLatitude(),
                (string) $post->getLongitude(),
                $this->status($post->getEnabled(), false),
                (string) $post->getText(),
            ];
        }

        return $this->csv($rows);
    }

    private function estimates(User $user): string
    {
        /** @var list<array{0: RideEstimate, estimatedAt: ?\DateTime}> $estimates */
        $estimates = $this->entityManager->createQueryBuilder()
            ->select('e', 'r', 'c', 'e.dateTime AS estimatedAt')
            ->from(RideEstimate::class, 'e')
            ->leftJoin('e.ride', 'r')
            ->leftJoin('r.city', 'c')
            ->where('e.user = :user')
            ->setParameter('user', $user)
            ->orderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();

        $rows = [['datum', 'uhrzeit', 'stadt', 'tour', 'teilnehmer', 'km', 'stunden', 'breitengrad', 'laengengrad', 'abgegeben', 'quelle']];

        foreach ($estimates as ['0' => $estimate, 'estimatedAt' => $estimatedAt]) {
            $rows[] = [
                ...$this->rideColumns($estimate->getRide()),
                (string) $estimate->getEstimatedParticipants(),
                (string) $estimate->getEstimatedDistance(),
                (string) $estimate->getEstimatedDuration(),
                (string) $estimate->getLatitude(),
                (string) $estimate->getLongitude(),
                $this->time($estimatedAt),
                (string) $estimate->getSource(),
            ];
        }

        return $this->csv($rows);
    }

    private function subscriptions(User $user): string
    {
        $rows = [['abonniert', 'angelegt']];

        foreach ($this->entityManager->getRepository(ForumSubscription::class)->findBy(['user' => $user], ['id' => 'ASC']) as $subscription) {
            $rows[] = [$subscription->getLabel(), $this->time($subscription->getCreatedAt())];
        }

        return $this->csv($rows);
    }

    /**
     * Meldungen, die der Nutzer abgegeben hat — ohne den gemeldeten Text und die
     * Notiz der Moderation, beides stammt von anderen.
     */
    private function reports(User $user): string
    {
        $rows = [['gemeldet', 'beitrag', 'grund', 'erklaerung', 'stand']];

        foreach ($this->entityManager->getRepository(PostReport::class)->findBy(['reporter' => $user], ['id' => 'ASC']) as $report) {
            $rows[] = [
                $this->time($report->getCreatedAt()),
                (string) $report->getPost()->getId(),
                (string) $report->getReason()?->label(),
                (string) $report->getExplanation(),
                $report->getStatus()->label(),
            ];
        }

        return $this->csv($rows);
    }

    private function socialNetworkProfiles(User $user): string
    {
        /** @var list<SocialNetworkProfile> $profiles */
        $profiles = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(SocialNetworkProfile::class, 'p')
            ->where('p.createdBy = :user OR p.user = :user')
            ->setParameter('user', $user)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();

        $rows = [['angelegt', 'netzwerk', 'adresse', 'stadt', 'status']];

        foreach ($profiles as $profile) {
            $rows[] = [
                $this->time($profile->getCreatedAt()),
                (string) $profile->getNetwork(),
                (string) $profile->getIdentifier(),
                (string) ($profile->getCity() ?? $profile->getRide()?->getCity())?->getCity(),
                $this->status($profile->isEnabled(), false),
            ];
        }

        return $this->csv($rows);
    }

    /**
     * Hochgeladene Tracks und Fotos, die noch keiner Tour bestätigt zugeordnet sind.
     * Der Verlauf steht als Polyline dabei, weil nicht jeder Track eine Datei hat.
     *
     * @return array{string, array<string, string>} CSV und GPX-Dateien (Name im ZIP → Pfad)
     */
    private function uploadCandidates(User $user): array
    {
        $rows = [['hochgeladen', 'art', 'name', 'aufgenommen', 'breitengrad', 'laengengrad', 'verworfen', 'ende_breitengrad', 'ende_laengengrad', 'verlauf', 'datei']];
        $files = [];

        foreach ($this->entityManager->getRepository(TrackImportCandidate::class)->findBy(['user' => $user], ['id' => 'ASC']) as $track) {
            $file = $this->trackFile($track->getTrackFilename());
            $name = '';

            if (null !== $file) {
                $name = sprintf('offene-uploads/%d.gpx', $track->getId());
                $files[$name] = $file;
            }

            $rows[] = [
                $this->time($track->getCreatedAt()),
                'Track',
                $track->getOriginalName() ?? $track->getName(),
                $this->time($track->getStartDateTime()),
                (string) $track->getStartLatitude(),
                (string) $track->getStartLongitude(),
                $track->isRejected() ? 'ja' : 'nein',
                (string) $track->getEndLatitude(),
                (string) $track->getEndLongitude(),
                $track->getPolyline(),
                $name,
            ];
        }

        foreach ($this->entityManager->getRepository(PhotoImportCandidate::class)->findBy(['user' => $user], ['id' => 'ASC']) as $photo) {
            $rows[] = [
                $this->time($photo->getCreatedAt()),
                'Foto',
                (string) $photo->getOriginalName(),
                $this->time($photo->getExifCreationDate()),
                (string) $photo->getLatitude(),
                (string) $photo->getLongitude(),
                $photo->isRejected() ? 'ja' : 'nein',
                '',
                '',
                '',
                '',
            ];
        }

        return [$this->csv($rows), $files];
    }

    /**
     * Zugriffe mit den API-Tokens des Kontos. Das Protokoll hat keine Frist, deshalb
     * Zeile für Zeile in eine Datei und ohne Entities.
     */
    private function writeApiAccesses(User $user, string $path): void
    {
        /** @var iterable<array{createdAt: \DateTimeImmutable, name: string, method: string, path: string, status: int, ip: string}> $accesses */
        $accesses = $this->entityManager->createQueryBuilder()
            ->select('l.createdAt', 't.name', 'l.method', 'l.path', 'l.status', 'l.ip')
            ->from(ApiAccessLog::class, 'l')
            ->join('l.apiToken', 't')
            ->where('t.user = :user')
            ->setParameter('user', $user)
            ->orderBy('l.id', 'ASC')
            ->getQuery()
            ->toIterable([], AbstractQuery::HYDRATE_ARRAY);

        $handle = fopen($path, 'w');

        if (false === $handle) {
            throw new \RuntimeException('Could not open a temporary file for the access log.');
        }

        fwrite($handle, self::UTF8_BOM);
        $this->writeRow($handle, ['zeit', 'token', 'methode', 'pfad', 'status', 'ip']);

        foreach ($accesses as $access) {
            $this->writeRow($handle, [$this->time($access['createdAt']), $access['name'], $access['method'], $access['path'], (string) $access['status'], $access['ip']]);
        }

        fclose($handle);
    }

    /**
     * Schreibzugriffe verbundener Apps im Namen des Kontos.
     */
    private function appWrites(User $user): string
    {
        $rows = [['zeit', 'app', 'werkzeug', 'ziel', 'erfolgreich']];

        foreach ($this->entityManager->getRepository(McpWriteLog::class)->findBy(['user' => $user], ['id' => 'ASC']) as $write) {
            $rows[] = [
                $this->time($write->getCreatedAt()),
                (string) $write->getClientId(),
                $write->getTool(),
                $write->getTarget(),
                $write->isSuccess() ? 'ja' : 'nein',
            ];
        }

        return $this->csv($rows);
    }

    /**
     * Private geplante Routen.
     *
     * @return array<string, string> Name im ZIP → Inhalt
     */
    private function plannedRoutes(User $user): array
    {
        $rows = [['name', 'km', 'hoehenmeter', 'angelegt', 'geaendert', 'datei']];
        $files = [];

        foreach ($this->entityManager->getRepository(PlannedRoute::class)->findBy(['user' => $user], ['id' => 'ASC']) as $route) {
            $name = sprintf('routen/%d.gpx', $route->getId());
            $files[$name] = $this->plannedRouteGpxWriter->write($route);
            $rows[] = [
                $route->getTitle(),
                $this->kilometers($route->getDistance()),
                $this->meters($route->getElevationGain()),
                $this->time($route->getCreatedAt()),
                $this->time($route->getUpdatedAt()),
                $name,
            ];
        }

        return ['routen.csv' => $this->csv($rows), ...$files];
    }

    /**
     * Routenverläufe, die der Nutzer an Touren gehängt hat, auch ersetzte und entfernte.
     *
     * @return array<string, string> Name im ZIP → Inhalt
     */
    private function rideRoutes(User $user): array
    {
        $rows = [['datum', 'uhrzeit', 'stadt', 'tour', 'km', 'hoehenmeter', 'gesetzt', 'status', 'datei']];
        $files = [];

        foreach ($this->entityManager->getRepository(RideRoute::class)->findBy(['user' => $user], ['id' => 'ASC']) as $rideRoute) {
            $name = '';

            // Geleerte Verlaeufe haben keinen Inhalt mehr, nur die Zeile steht noch.
            if ('' !== $rideRoute->getPolyline()) {
                $name = sprintf('tourverlaeufe/%d.gpx', $rideRoute->getId());
                $files[$name] = $this->rideRouteGpx->write($rideRoute->getRide(), $rideRoute);
            }

            $rows[] = [
                ...$this->rideColumns($rideRoute->getRide()),
                $this->kilometers($rideRoute->getDistance()),
                $this->meters($rideRoute->getElevationGain()),
                $this->time($rideRoute->getCreatedAt()),
                $this->status($rideRoute->isEnabled(), false),
                $name,
            ];
        }

        return ['tourverlaeufe.csv' => $this->csv($rows), ...$files];
    }

    private function temporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cm-export-');

        if (false === $path) {
            throw new \RuntimeException('Could not create a temporary file for the export.');
        }

        return $path;
    }

    /**
     * Pfad einer gespeicherten Track-Datei, null, wenn es keine lesbare gibt.
     */
    private function trackFile(?string $filename): ?string
    {
        if (null === $filename || '' === $filename) {
            return null;
        }

        $file = sprintf('%s/%s', $this->uploadDestinationTrack, $filename);

        return is_file($file) && is_readable($file) ? $file : null;
    }

    private function time(?\DateTimeInterface $dateTime): string
    {
        return $dateTime?->format(\DATE_ATOM) ?? '';
    }

    private function kilometers(float $kilometers): string
    {
        return number_format($kilometers, 2, '.', '');
    }

    private function meters(?float $meters): string
    {
        return null !== $meters ? number_format($meters, 0, '.', '') : '';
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
            $this->writeRow($handle, $row);
        }

        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return self::UTF8_BOM . $content;
    }

    /**
     * Tabellenprogramme rechnen Zellen, die mit einem dieser Zeichen beginnen. Ein
     * Hochkomma davor macht sie zu Text; Zahlen bleiben Zahlen.
     *
     * @param resource     $handle
     * @param list<string> $row
     */
    private function writeRow($handle, array $row): void
    {
        $row = array_map(
            static fn (string $cell): string => 1 === preg_match('/\A[=+\-@\t\r\n]/', $cell) && !is_numeric($cell) ? "'" . $cell : $cell,
            $row,
        );

        fputcsv($handle, $row, ';', '"', '');
    }
}
