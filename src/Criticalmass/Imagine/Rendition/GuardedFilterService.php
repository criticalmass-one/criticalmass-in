<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

use Liip\ImagineBundle\Service\FilterService;

/**
 * Liips FilterService hinter dem RenditionGate: kein erneutes Rechnen einer
 * gescheiterten Fassung, und je Filter und Datei rechnet nur eine Anfrage
 * gleichzeitig (Fund G2).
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
        return $this->gate->render((string) $filter, (string) $path, fn () => $this->inner->getUrlOfFilteredImage($path, $filter, $resolver, $webpSupported));
    }

    /**
     * @param array<mixed> $runtimeFilters
     */
    public function getUrlOfFilteredImageWithRuntimeFilters($path, $filter, array $runtimeFilters = [], $resolver = null, bool $webpSupported = false)
    {
        $key = (string) $path . '?' . md5(serialize($runtimeFilters));

        return $this->gate->render((string) $filter, $key, fn () => $this->inner->getUrlOfFilteredImageWithRuntimeFilters($path, $filter, $runtimeFilters, $resolver, $webpSupported));
    }
}
