<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Imagine\DataLoader\ImageRejectedException;
use Imagine\Exception\RuntimeException as ImagineRuntimeException;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Schuetzt das Berechnen einer Bildfassung (Fund G2 der Sicherheitspruefung
 * vom 21.12.2026).
 *
 * Die Resolve-Route /media/cache/resolve/{filter}/{path} ist anonym. Zwei
 * Dinge machten sie zum Hebel:
 *
 *   Scheiterte eine Fassung (Bildbombe, von ImageMagick abgelehnt), legte
 *   Liip nichts ab, und jede weitere Anfrage rechnete neu. Jetzt merkt sich
 *   der Pool cache.image_failures den Fehlschlag einen Tag lang, und die
 *   Anfrage endet sofort mit 404.
 *
 *   Fragten viele gleichzeitig nach einer noch nicht berechneten Fassung,
 *   rechnete jede Anfrage dasselbe Bild. Jetzt rechnet je Filter und Datei
 *   nur eine; die anderen warten auf die Sperre und finden danach die
 *   fertige Datei im Cache.
 *
 *   Verschiedene Fassungen rechneten unbegrenzt parallel, jede mit den vollen
 *   ImageMagick-Grenzen. Jetzt rechnen hoechstens MAX_PARALLEL_RENDERS
 *   gleichzeitig (benannte Sperren als Plaetze); wer binnen WAIT_SECONDS
 *   keinen Platz bekommt, erhaelt 503 mit Retry-After, statt einen
 *   FPM-Prozess unbegrenzt zu blockieren. Warten schon MAX_WAITING
 *   Anfragen, kommt die 503 sofort. Rechnende und wartende Anfragen zusammen
 *   bleiben damit bei hoechstens der Haelfte des FPM-Pools, und
 *   ein einzelnes Client-Netz belegt davon hoechstens MAX_PER_CLIENT und
 *   rechnet mit hoechstens MAX_RENDERS_PER_CLIENT: Ein Rechenplatz bleibt
 *   immer fuer andere.
 *
 * Damit eine frisch hochgeladene Galerie trotzdem vollstaendig erscheint,
 * berechnet der UploadedPhotoThumbnailListener ihre Vorschaubilder vorab.
 *
 * Gemerkt werden nur Fehler, die am Bild liegen (ImageRejectedException,
 * Imagine/ImageMagick). Eine Ablehnung durch die Zugriffsregel, ein
 * Phantasiepfad oder ein fehlendes Original nicht: Sonst bekaeme ein wieder
 * eingeblendetes Foto einen Tag lang keine Fassung, und jeder Zufallspfad
 * legte eine Datei im Pool an.
 */
class RenditionGate
{
    private const int LOCK_TTL = 120;

    /** So viele Fassungen rechnen gleichzeitig, ueber alle FPM-Prozesse hinweg. */
    public const int MAX_PARALLEL_RENDERS = 4;

    /** So lange wartet eine Anfrage hoechstens auf einen Platz oder auf dieselbe Fassung. */
    public const float WAIT_SECONDS = 5.0;

    /** So viele Anfragen warten gleichzeitig, ueber alle FPM-Prozesse hinweg. */
    public const int MAX_WAITING = 6;

    /** So viele Anfragen eines Client-Netzes rechnen oder warten gleichzeitig. */
    public const int MAX_PER_CLIENT = 6;

    /** So viele Fassungen rechnen gleichzeitig fuer ein Client-Netz; weniger als MAX_PARALLEL_RENDERS. */
    public const int MAX_RENDERS_PER_CLIENT = 3;

    private const int POLL_MICROSECONDS = 100_000;

    public function __construct(
        #[Autowire(service: 'cache.image_failures')]
        private readonly CacheItemPoolInterface $failures,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        private readonly int $slots = self::MAX_PARALLEL_RENDERS,
        private readonly float $waitSeconds = self::WAIT_SECONDS,
        private readonly int $maxWaiting = self::MAX_WAITING,
        private readonly int $maxPerClient = self::MAX_PER_CLIENT,
        private readonly int $maxRendersPerClient = self::MAX_RENDERS_PER_CLIENT,
    ) {
    }

    public function hasFailed(string $filter, string $path): bool
    {
        return $this->failures->getItem(self::key($filter, $path))->isHit();
    }

    public function forget(string $filter, string $path): void
    {
        $this->failures->deleteItem(self::key($filter, $path));
    }

    /**
     * @template T
     *
     * @param callable(): T           $render
     * @param (callable(): bool)|null $isStored liegt die Fassung inzwischen vor? Dann braucht $render keinen Rechenplatz.
     * @param string|null             $client   Client-Netz des Besuchers; null fuer Konsole und Hintergrundarbeit
     *
     * @return T
     *
     * @throws NotLoadableException   wenn die Fassung schon einmal gescheitert ist
     * @throws RenditionBusyException wenn binnen WAIT_SECONDS kein Platz frei wird oder schon zu viele warten
     */
    public function render(string $filter, string $path, callable $render, bool $retryFailed = false, ?callable $isStored = null, ?string $client = null): mixed
    {
        if (!$retryFailed && $this->hasFailed($filter, $path)) {
            throw new NotLoadableException(sprintf('Rendering "%s" with filter "%s" failed before.', $path, $filter));
        }

        if (null === $client) {
            return $this->renderInTurn($filter, $path, $render, $retryFailed, $isStored, null);
        }

        $clientPlace = $this->takePlace('rendition-client-' . hash('xxh128', $client) . '-', $this->maxPerClient);

        if (null === $clientPlace) {
            throw new RenditionBusyException('Zu viele gleichzeitige Anfragen nach neuen Bildfassungen.');
        }

        try {
            return $this->renderInTurn($filter, $path, $render, $retryFailed, $isStored, $client);
        } finally {
            $clientPlace->release();
        }
    }

    /**
     * @template T
     *
     * @param callable(): T           $render
     * @param (callable(): bool)|null $isStored
     *
     * @return T
     */
    private function renderInTurn(string $filter, string $path, callable $render, bool $retryFailed, ?callable $isStored, ?string $client): mixed
    {
        $deadline = microtime(true) + $this->waitSeconds;

        $lock = $this->lockFactory->createLock('rendition-' . self::key($filter, $path), self::LOCK_TTL);
        $this->waitFor(static fn (): bool => $lock->acquire(false), $deadline, 'Diese Bildfassung wird gerade berechnet.');

        try {
            // Hat die Anfrage vor uns dieselbe Fassung inzwischen aufgegeben, nicht noch einmal rechnen.
            if (!$retryFailed && $this->hasFailed($filter, $path)) {
                throw new NotLoadableException(sprintf('Rendering "%s" with filter "%s" failed before.', $path, $filter));
            }

            if (null !== $isStored && $isStored()) {
                return $render();
            }

            $slots = [];
            $this->waitFor(function () use (&$slots, $client): bool {
                $slots = $this->takeRenderSlots($client);

                return [] !== $slots;
            }, $deadline, 'Alle Plaetze fuer Bildfassungen sind belegt.');

            try {
                $result = $render();
            } finally {
                foreach ($slots as $slot) {
                    $slot->release();
                }
            }

            if ($retryFailed) {
                $this->forget($filter, $path);
            }

            return $result;
        } catch (\Throwable $exception) {
            if (self::isImageFailure($exception)) {
                $this->remember($filter, $path, $exception);
            }

            throw $exception;
        } finally {
            $lock->release();
        }
    }

    /**
     * Ein Rechenplatz und, fuer Besucher, dazu einer aus dem Anteil ihres Netzes.
     *
     * @return list<SharedLockInterface> leer, wenn einer von beiden fehlt
     */
    private function takeRenderSlots(?string $client): array
    {
        $share = null;

        if (null !== $client) {
            $share = $this->takePlace('rendition-client-slot-' . hash('xxh128', $client) . '-', $this->maxRendersPerClient);

            if (null === $share) {
                return [];
            }
        }

        $slot = $this->takePlace('rendition-slot-', $this->slots);

        if (null === $slot) {
            $share?->release();

            return [];
        }

        return null === $share ? [$slot] : [$slot, $share];
    }

    private function takePlace(string $prefix, int $places): ?SharedLockInterface
    {
        for ($place = 0; $place < $places; ++$place) {
            $lock = $this->lockFactory->createLock($prefix . $place, self::LOCK_TTL);

            if ($lock->acquire(false)) {
                return $lock;
            }
        }

        return null;
    }

    /**
     * @param callable(): bool $attempt
     */
    private function waitFor(callable $attempt, float $deadline, string $message): void
    {
        $seat = null;

        try {
            while (!$attempt()) {
                if (microtime(true) >= $deadline) {
                    throw new RenditionBusyException($message);
                }

                $seat ??= $this->takePlace('rendition-wait-', $this->maxWaiting);

                if (null === $seat) {
                    throw new RenditionBusyException('Zu viele Anfragen warten auf eine Bildfassung.');
                }

                usleep(self::POLL_MICROSECONDS);
            }
        } finally {
            $seat?->release();
        }
    }

    private function remember(string $filter, string $path, \Throwable $exception): void
    {
        $item = $this->failures->getItem(self::key($filter, $path));
        $item->set(true);
        $this->failures->save($item);

        $this->logger->warning('Bildfassung gescheitert, wird einen Tag lang nicht neu berechnet.', [
            'filter' => $filter,
            'pfad' => $path,
            'grund' => $exception->getMessage(),
        ]);
    }

    /**
     * Nur Fehler, die am Bild liegen. Eine fehlende Datenbank, ein voller
     * Datentraeger, eine abgelehnte Zugriffsregel oder ein fehlendes Original
     * sollen beim naechsten Aufruf wieder versucht werden.
     */
    private static function isImageFailure(\Throwable $exception): bool
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof ImageRejectedException || $current instanceof ImagineRuntimeException) {
                return true;
            }

            if (class_exists(\ImagickException::class, false) && $current instanceof \ImagickException) {
                return true;
            }
        }

        return false;
    }

    private static function key(string $filter, string $path): string
    {
        return hash('xxh128', $filter . "\0" . ltrim($path, '/'));
    }
}
