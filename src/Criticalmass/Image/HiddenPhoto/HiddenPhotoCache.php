<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Entity\Photo;
use App\Repository\PhotoRepository;
use Psr\Log\LoggerInterface;

/**
 * Haelt die Liip-Fassungen nicht oeffentlicher Fotos aus `public/media/cache`.
 *
 * nginx liefert `public/media/cache/<filter>/<name>` direkt aus, ohne die
 * Anwendung zu fragen. Eine Fassung, die dort liegt, bleibt also fuer jeden
 * abrufbar, egal ob das Foto inzwischen geloescht, deaktiviert oder einer Tour
 * mit eingeschraenktem Fotozugriff zugeordnet ist (Fund F16).
 *
 * Die Fassungen werden dabei nie geloescht, sondern in denselben Aufbau unter
 * dem privaten Verzeichnis verschoben (`<hidden>/media/cache/<filter>/<name>`):
 * Fuer rund 1.000 Fotos ist eine Liip-Fassung die einzige erhaltene Kopie des
 * Bildes, das Original fehlt in `public/photos`. Wird das Foto wieder
 * oeffentlich, wandern die Fassungen seines aktuellen Namens zurueck. Die
 * Fassungen einer abweichenden Sicherung (`backupName`) bleiben immer privat —
 * sie zeigen das unbearbeitete, womoeglich unzensierte Bild (F17).
 *
 * Verschoben wird per rename() — auf demselben Dateisystem atomar. Liegt das
 * private Verzeichnis auf einem anderen Dateisystem, wird erst unter einem
 * temporaeren Namen im Ziel kopiert, per rename() an den Endnamen gesetzt und
 * erst danach die Quelle entfernt; es gibt also keinen Moment, in dem keine
 * vollstaendige Kopie existiert.
 */
class HiddenPhotoCache
{
    private const string CACHE_PREFIX = 'media/cache';

    public function __construct(
        private readonly string $hiddenPhotoDirectory,
        private readonly string $projectDirectory,
        private readonly PhotoRepository $photoRepository,
        private readonly LoggerInterface $logger,
        private readonly PublicPhotoImages $publicPhotoImages,
    ) {
    }

    /**
     * Verschiebt die Fassungen des Fotos (aktueller Name und Sicherung), die
     * nicht oeffentlich liegen duerfen, ins private Verzeichnis: bei einem
     * oeffentlichen Foto, das vor Gaesten verschwimmt, alle ausser der
     * verschwommenen.
     *
     * @return int Anzahl verschobener Dateien
     */
    public function conceal(Photo $photo): int
    {
        $moved = 0;

        foreach ($this->names($photo) as $name) {
            $moved += $this->concealName($name, $photo);
        }

        if ($moved > 0) {
            $this->logger->notice('Photo renditions moved out of the public cache', [
                'photo' => $photo->getId(),
                'files' => $moved,
            ]);
        }

        return $moved;
    }

    /**
     * Verschiebt die oeffentlichen Fassungen eines Dateinamens ins private
     * Verzeichnis — es sei denn, ein oeffentliches Foto traegt genau diesen
     * Namen als aktuelles Bild und zeigt die Fassung auch Gaesten.
     *
     * @return int Anzahl verschobener Dateien
     */
    public function concealName(string $name, ?Photo $owner = null): int
    {
        if (null === self::safeName($name)) {
            return 0;
        }

        $moved = 0;

        foreach ($this->misplacedRenditions($name, $owner) as $filter => $source) {
            if ($this->move($source, $this->renditionPath($this->hiddenRoot(), $filter, $name))) {
                ++$moved;
            }
        }

        return $moved;
    }

    /**
     * Raeumt die oeffentlichen Fassungen eines abgeloesten Dateinamens weg,
     * die sich nicht loeschen liessen: Sie werden ins private Verzeichnis
     * verschoben. Traegt ein oeffentliches Foto den Namen als aktuelles Bild,
     * bleibt liegen, was es auch Gaesten zeigt.
     *
     * @return list<string> Dateien, die weiterhin oeffentlich liegen, obwohl sie es nicht duerften
     */
    public function concealStaleName(string $name): array
    {
        if (null === self::safeName($name)) {
            return [];
        }

        foreach ($this->misplacedRenditions($name, null) as $filter => $source) {
            $this->move($source, $this->renditionPath($this->hiddenRoot(), $filter, $name));
        }

        $left = array_values($this->misplacedRenditions($name, null));

        if ([] !== $left) {
            $this->logger->critical('Outdated photo renditions are still public and could neither be removed nor moved', ['files' => $left]);
        }

        return $left;
    }

    /**
     * Verschiebt eine einzelne oeffentliche Fassung ins private Verzeichnis,
     * ohne Rueckfrage an die Datenbank — der Aufrufer hat geprueft, dass sie
     * nicht oeffentlich liegen darf (PublicPhotoImages, ClosedPlaceImages).
     *
     * @param bool $dryRun nur melden, ob es etwas zu verschieben gibt
     */
    public function concealRendition(string $filter, string $name, bool $dryRun = false): bool
    {
        if (null === self::safeName($filter) || null === self::safeName($name)) {
            return false;
        }

        $source = $this->renditionPath($this->publicRoot(), $filter, $name);

        if (!is_file($source) || is_link($source)) {
            return false;
        }

        if ($dryRun) {
            return true;
        }

        $target = $this->renditionPath($this->hiddenRoot(), $filter, $name);

        return $this->move($source, $target) && $this->keepUnlessPurged($target, $name);
    }

    /**
     * Holt eine private Fassung zurueck nach public/media/cache, sofern dort
     * keine liegt. Der Aufrufer hat geprueft, dass sie oeffentlich liegen darf
     * (PublicPhotoImages, ClosedPlaceImages).
     *
     * @param bool $dryRun nur melden, ob es etwas zu verschieben gibt
     */
    public function revealRendition(string $filter, string $name, bool $dryRun = false): bool
    {
        if (null === self::safeName($filter) || null === self::safeName($name)) {
            return false;
        }

        $source = $this->renditionPath($this->hiddenRoot(), $filter, $name);
        $target = $this->renditionPath($this->publicRoot(), $filter, $name);

        if (!is_file($source) || is_link($source) || file_exists($target)) {
            return false;
        }

        return $dryRun || $this->move($source, $target);
    }

    /**
     * Die Verzeichnisse der Galerie-Filter im privaten Verzeichnis.
     *
     * @return array<string, string> Filter => Verzeichnis
     */
    public function privateGalleryFilterDirectories(): array
    {
        $directories = [];

        foreach (glob(sprintf('%s/%s/gallery_photo_*', $this->hiddenRoot(), self::CACHE_PREFIX), GLOB_ONLYDIR) ?: [] as $directory) {
            $directories[basename($directory)] = $directory;
        }

        ksort($directories);

        return $directories;
    }

    /**
     * Die Verzeichnisse der Galerie-Filter unter public/media/cache.
     *
     * @return array<string, string> Filter => Verzeichnis
     */
    public function publicGalleryFilterDirectories(): array
    {
        $directories = [];

        foreach (glob(sprintf('%s/%s/gallery_photo_*', $this->publicRoot(), self::CACHE_PREFIX), GLOB_ONLYDIR) ?: [] as $directory) {
            $directories[basename($directory)] = $directory;
        }

        ksort($directories);

        return $directories;
    }

    /**
     * Holt die privaten Fassungen des aktuellen Bildes zurueck nach
     * `public/media/cache`, soweit Gaeste sie sehen duerfen. Eine
     * Fassung, die dort inzwischen neu entstanden ist, wird nicht ueberschrieben;
     * die private Kopie bleibt dann liegen.
     *
     * Nach dem Verschieben zaehlt noch einmal der Stand der Datenbank: Hat eine andere
     * Anfrage das Foto inzwischen ausgeblendet, wandert die Fassung sofort zurueck.
     * Kommt deren Commit erst nach der Abfrage, raeumt ihr eigener Durchgang die Datei weg.
     *
     * @return int Anzahl zurueckverschobener Dateien
     */
    public function reveal(Photo $photo): int
    {
        if (!$photo->isPubliclyVisible()) {
            return 0;
        }

        $name = self::safeName($photo->getImageName());

        // Auch wenn imageName == backupName (Altbestand, nie bearbeitet): Dann
        // gibt es keine abweichende, unzensierte Sicherung, und die Fassungen
        // zeigen genau das oeffentliche Bild. Fuer Fotos ohne Original sind sie
        // zudem die einzige Kopie und entstehen nicht neu.
        if (null === $name) {
            return 0;
        }

        $moved = 0;

        foreach ($this->renditions($this->hiddenRoot(), $name) as $filter => $source) {
            if (!$photo->isRenditionPublic($filter)) {
                continue;
            }

            $target = $this->renditionPath($this->publicRoot(), $filter, $name);

            if (file_exists($target)) {
                $this->logger->info('Public rendition already exists, private copy kept', ['photo' => $photo->getId(), 'file' => $target]);

                continue;
            }

            if (!$this->move($source, $target)) {
                continue;
            }

            if ($this->publicPhotoImages->contains($name, $filter)) {
                ++$moved;
            } else {
                $this->move($target, $source);
            }
        }

        if ($moved > 0) {
            $this->logger->notice('Photo renditions moved back into the public cache', [
                'photo' => $photo->getId(),
                'files' => $moved,
            ]);
        }

        return $moved;
    }

    /**
     * Entfernt die privaten Fassungen des aktuellen Bildes, nachdem das
     * Original gerade neu geschrieben wurde (Drehen, Zensieren). Sie zeigen den
     * Stand davor; da das Original eben geschrieben wurde, ist keine von ihnen
     * die letzte Kopie.
     *
     * @return int Anzahl geloeschter Dateien
     */
    public function discardPrivateRenditions(Photo $photo): int
    {
        return $this->discardPrivateRenditionsOfName((string) $photo->getImageName(), $photo);
    }

    /**
     * Entfernt die privaten Fassungen eines Dateinamens, dessen Datei gerade
     * neu geschrieben oder geloescht wurde.
     *
     * @return int Anzahl geloeschter Dateien
     */
    public function discardPrivateRenditionsOfName(string $name, ?Photo $photo = null): int
    {
        $name = self::safeName($name);

        if (null === $name) {
            return 0;
        }

        $removed = 0;

        foreach ($this->renditions($this->hiddenRoot(), $name) as $file) {
            if (@unlink($file)) {
                ++$removed;
            } else {
                $this->logger->error('Outdated private photo rendition could not be removed', ['photo' => $photo?->getId(), 'file' => $file]);
            }
        }

        return $removed;
    }

    /**
     * Die oeffentlichen Fassungen eines Fotos (aktueller Name und Sicherung).
     *
     * @return list<string>
     */
    public function publicRenditions(Photo $photo): array
    {
        $files = [];

        foreach ($this->names($photo) as $name) {
            $files = [...$files, ...array_values($this->renditions($this->publicRoot(), $name))];
        }

        return $files;
    }

    /**
     * Die beste vorhandene unverschwommene Fassung, privat oder oeffentlich:
     * Ersatz fuer ein Original, das nicht mehr vorliegt.
     */
    public function largestRendition(string $name): ?string
    {
        if (null === self::safeName($name)) {
            return null;
        }

        foreach (['gallery_photo_large', 'gallery_photo_standard', 'gallery_photo_thumb'] as $filter) {
            foreach ([$this->hiddenRoot(), $this->publicRoot()] as $root) {
                $file = $this->renditionPath($root, $filter, $name);

                if (is_file($file) && !is_link($file)) {
                    return $file;
                }
            }
        }

        return null;
    }

    public function privateRenditionPath(string $filter, string $name): ?string
    {
        if (null === self::safeName($filter) || null === self::safeName($name)) {
            return null;
        }

        return $this->renditionPath($this->hiddenRoot(), $filter, $name);
    }

    /**
     * Schreibt eine privat berechnete Fassung, erst unter temporaerem Namen,
     * dann per rename() an den Endnamen.
     */
    public function storePrivateRendition(string $filter, string $name, string $content): ?string
    {
        $target = $this->privateRenditionPath($filter, $name);

        if (null === $target || !$this->ensureDirectory(\dirname($target))) {
            return null;
        }

        $temporary = sprintf('%s.%s.tmp', $target, bin2hex(random_bytes(6)));

        if (false === @file_put_contents($temporary, $content) || !@rename($temporary, $target)) {
            @unlink($temporary);
            $this->logger->error('Private photo rendition could not be written', ['file' => $target]);

            return null;
        }

        return $this->keepUnlessPurged($target, $name) ? $target : null;
    }

    /**
     * Wurden die Dateien des Fotos endgueltig geloescht, waehrend diese Fassung noch
     * entstand, faellt sie gleich wieder weg.
     */
    private function keepUnlessPurged(string $file, string $name): bool
    {
        if (!$this->publicPhotoImages->isPurged($name)) {
            return true;
        }

        if (!@unlink($file)) {
            $this->logger->error('Rendition of a purged photo could not be removed', ['file' => $file]);
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function names(Photo $photo): array
    {
        return array_values(array_unique(array_filter([
            self::safeName($photo->getImageName()),
            self::safeName($photo->getBackupName()),
        ])));
    }

    /**
     * @return array<string, string> Filter => Datei
     */
    private function renditions(string $root, string $name): array
    {
        $files = [];

        foreach (glob(sprintf('%s/%s/*/%s', $root, self::CACHE_PREFIX, $name), GLOB_NOSORT) ?: [] as $file) {
            if (is_file($file) && !is_link($file)) {
                $files[basename(\dirname($file))] = $file;
            }
        }

        return $files;
    }

    /**
     * Fassungen dieses Namens unter public/, die dort nicht liegen duerfen.
     *
     * @return array<string, string> Filter => Datei
     */
    private function misplacedRenditions(string $name, ?Photo $owner): array
    {
        $files = $this->renditions($this->publicRoot(), $name);

        if ([] === $files) {
            return [];
        }

        /** @var list<Photo> $photos */
        $photos = $this->photoRepository->findBy(['imageName' => $name], null, 5);

        if (null !== $owner) {
            // Die eigene Sicht zaehlt, nicht der womoeglich noch alte Stand
            // derselben Zeile aus einer anderen Abfrage.
            $photos = array_filter($photos, static fn (Photo $photo): bool => $photo->getId() !== $owner->getId());

            if ($owner->getImageName() === $name) {
                $photos[] = $owner;
            }
        }

        return array_filter(
            $files,
            static fn (string $filter): bool => !array_any($photos, static fn (Photo $photo): bool => $photo->isRenditionPublic($filter)),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function move(string $source, string $target): bool
    {
        if (!$this->ensureDirectory(\dirname($target))) {
            return false;
        }

        if (@rename($source, $target)) {
            return true;
        }

        // Anderes Dateisystem: erst vollstaendig kopieren, dann umbenennen,
        // erst danach die Quelle entfernen.
        $temporary = sprintf('%s.%s.tmp', $target, bin2hex(random_bytes(6)));

        if (!@copy($source, $temporary) || filesize($temporary) !== filesize($source)) {
            @unlink($temporary);
            $this->logger->error('Photo rendition could not be copied', ['source' => $source, 'target' => $target]);

            return false;
        }

        if (!@rename($temporary, $target)) {
            @unlink($temporary);
            $this->logger->error('Photo rendition could not be moved into place', ['source' => $source, 'target' => $target]);

            return false;
        }

        if (!@unlink($source)) {
            $this->logger->error('Photo rendition was copied but the source could not be removed', ['source' => $source, 'target' => $target]);

            return false;
        }

        return true;
    }

    private function ensureDirectory(string $directory): bool
    {
        if (is_dir($directory) || @mkdir($directory, 0775, true) || is_dir($directory)) {
            return true;
        }

        $this->logger->error('Directory for photo renditions could not be created', ['directory' => $directory]);

        return false;
    }

    private function renditionPath(string $root, string $filter, string $name): string
    {
        return sprintf('%s/%s/%s/%s', $root, self::CACHE_PREFIX, $filter, $name);
    }

    private function publicRoot(): string
    {
        return $this->projectDirectory . '/public';
    }

    private function hiddenRoot(): string
    {
        return rtrim($this->hiddenPhotoDirectory, '/');
    }

    /** Nur ein schlichter Dateiname, nie ein Pfad oder ein Glob-Muster. */
    private static function safeName(?string $name): ?string
    {
        if (null === $name || '' === $name || '.' === $name || '..' === $name || basename($name) !== $name || 1 === preg_match('/[*?\[\]\\\\\x00]/', $name)) {
            return null;
        }

        return $name;
    }
}
