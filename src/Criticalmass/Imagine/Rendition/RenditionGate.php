<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

use Imagine\Exception\RuntimeException as ImagineRuntimeException;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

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
 */
class RenditionGate
{
    private const int LOCK_TTL = 120;

    public function __construct(
        #[Autowire(service: 'cache.image_failures')]
        private readonly CacheItemPoolInterface $failures,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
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
     * @param callable(): T $render
     *
     * @return T
     *
     * @throws NotLoadableException wenn die Fassung schon einmal gescheitert ist
     */
    public function render(string $filter, string $path, callable $render, bool $retryFailed = false): mixed
    {
        if (!$retryFailed && $this->hasFailed($filter, $path)) {
            throw new NotLoadableException(sprintf('Rendering "%s" with filter "%s" failed before.', $path, $filter));
        }

        $lock = $this->lockFactory->createLock('rendition-' . self::key($filter, $path), self::LOCK_TTL);
        $lock->acquire(true);

        try {
            $result = $render();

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
     * Nur Fehler, die am Bild liegen. Eine fehlende Datenbank oder ein voller
     * Datentraeger soll beim naechsten Aufruf wieder versucht werden.
     */
    private static function isImageFailure(\Throwable $exception): bool
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof NotLoadableException || $current instanceof ImagineRuntimeException) {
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
