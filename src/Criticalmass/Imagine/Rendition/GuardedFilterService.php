<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;

/**
 * Liips FilterService hinter dem RenditionGate: kein erneutes Rechnen einer
 * gescheiterten Fassung, und je Filter und Datei rechnet nur eine Anfrage
 * gleichzeitig (Fund G2).
 *
 * Eine vorhandene Fassung geht an alldem vorbei: kein Warten, kein Zaehlen.
 * Nur was erst berechnet werden muss, prueft der VisitorRenditionGuard.
 *
 * Liips Controller verlangt die Klasse FilterService, deshalb erbt der
 * Dekorierer, statt eine Schnittstelle umzusetzen. Den Elternkonstruktor ruft
 * er bewusst nicht auf: Jede oeffentliche Methode geht an den inneren Dienst.
 */
class GuardedFilterService extends FilterService
{
    public function __construct(
        private readonly FilterService $inner,
        private readonly RenditionGate $gate,
        private readonly CacheManager $cacheManager,
        private readonly VisitorRenditionGuard $visitorGuard,
    ) {
    }

    public function bustCache($path, $filter)
    {
        $this->gate->forget((string) $filter, (string) $path);

        return $this->inner->bustCache($path, $filter);
    }

    public function warmUpCache(string $path, string $filter, ?string $resolver = null, bool $forced = false): bool
    {
        // Wer neu rechnen laesst (gedrehtes oder zensiertes Foto), will es auch nach
        // einem frueheren Fehlschlag noch einmal versuchen.
        return $this->gate->render($filter, $path, fn (): bool => $this->inner->warmUpCache($path, $filter, $resolver, $forced), $forced);
    }

    public function getUrlOfFilteredImage($path, $filter, $resolver = null, bool $webpSupported = false)
    {
        $render = fn () => $this->inner->getUrlOfFilteredImage($path, $filter, $resolver, $webpSupported);
        $isStored = fn (): bool => (bool) $this->cacheManager->isStored($path, $filter, $resolver);

        if ($isStored()) {
            return $render();
        }

        $this->visitorGuard->assertMayRender((string) $filter, (string) $path, $resolver);

        return $this->gate->render((string) $filter, (string) $path, $render, isStored: $isStored, client: $this->visitorGuard->clientNetwork());
    }

    /**
     * @param array<mixed> $runtimeFilters
     */
    public function getUrlOfFilteredImageWithRuntimeFilters($path, $filter, array $runtimeFilters = [], $resolver = null, bool $webpSupported = false)
    {
        $render = fn () => $this->inner->getUrlOfFilteredImageWithRuntimeFilters($path, $filter, $runtimeFilters, $resolver, $webpSupported);
        $isStored = fn (): bool => (bool) $this->cacheManager->isStored($this->cacheManager->getRuntimePath($path, $runtimeFilters), $filter, $resolver);

        if ($isStored()) {
            return $render();
        }

        $this->visitorGuard->assertMayRender((string) $filter, (string) $path, $resolver);

        $key = (string) $path . '?' . md5(serialize($runtimeFilters));

        return $this->gate->render((string) $filter, $key, $render, isStored: $isStored, client: $this->visitorGuard->clientNetwork());
    }
}
