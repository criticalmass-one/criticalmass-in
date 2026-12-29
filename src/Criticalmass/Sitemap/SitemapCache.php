<?php declare(strict_types=1);

namespace App\Criticalmass\Sitemap;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Haelt die fertigen Sitemap-Dateien vor. Das Bundle selbst merkt sich nichts;
 * ohne diesen Speicher liefe bei jedem Abruf die Abfrage ueber alle Touren.
 *
 * Aufgebaut wird immer alles in einem Durchlauf und immer im Rueckruf des
 * Schluessels "index": Dessen Sperre sorgt dafuer, dass gleichzeitige Abrufe
 * nicht nebeneinander bauen.
 */
class SitemapCache
{
    private const string INDEX = 'index';
    private const string SECTION_PREFIX = 'section.';

    /**
     * Abschnitte leben etwas laenger als der Index. So laeuft immer der Index
     * zuerst ab, und dessen Neuaufbau ueberschreibt die Abschnitte.
     */
    private const int SECTION_GRACE = 300;

    /**
     * @param string $baseUrl Schema und Host aller Adressen, etwa
     *                        https://criticalmass.in. Leer: der Host der Anfrage.
     */
    public function __construct(
        private readonly SitemapGenerator $generator,
        #[Autowire(service: 'cache.sitemap')]
        private readonly CacheInterface&CacheItemPoolInterface $cache,
        private readonly RouterInterface $router,
        #[Autowire(env: 'SITEMAP_BASE_URL')]
        private readonly string $baseUrl,
        #[Autowire(param: 'presta_sitemap.timetolive')]
        private readonly int $ttl,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function index(): string
    {
        return $this->load()['xml'];
    }

    public function section(string $name): ?string
    {
        if (!\in_array($name, $this->load()['sections'], true)) {
            return null;
        }

        $item = $this->cache->getItem(self::SECTION_PREFIX . $name);

        if ($item->isHit()) {
            return $item->get();
        }

        // Der Index kennt den Abschnitt, der Eintrag fehlt (geleert, verloren).
        // Der Aufbau kann ihn auch nicht mehr enthalten, etwa wenn ein
        // Ueberlauf-Abschnitt weggefallen ist.
        if (!\in_array($name, $this->load($name)['sections'], true)) {
            return null;
        }

        $item = $this->cache->getItem(self::SECTION_PREFIX . $name);

        return $item->isHit() ? $item->get() : null;
    }

    /**
     * @param string|null $missingSection erzwingt den Neuaufbau, weil dieser Abschnitt fehlt
     *
     * @return array{xml: string, sections: list<string>}
     */
    private function load(?string $missingSection = null): array
    {
        return $this->cache->get(self::INDEX, function (ItemInterface $item, bool &$save) use ($missingSection): array {
            if (null !== $missingSection) {
                // Hat inzwischen ein anderer Abruf gebaut, waehrend dieser auf
                // die Sperre wartete, genuegt dessen Ergebnis.
                $current = $this->cache->getItem(self::INDEX);

                if ($current->isHit() && $this->cache->getItem(self::SECTION_PREFIX . $missingSection)->isHit()) {
                    $save = false;

                    return $current->get();
                }
            }

            $item->expiresAfter($this->ttl);

            return $this->build();
        }, null === $missingSection ? null : \INF);
    }

    /** @return array{xml: string, sections: list<string>} */
    private function build(): array
    {
        $originalContext = $this->router->getContext();

        if ('' !== $this->baseUrl) {
            $this->router->setContext(RequestContext::fromUri($this->baseUrl));
        }

        try {
            $files = $this->generator->fetchAll();
        } finally {
            $this->router->setContext($originalContext);
        }

        $sections = [];
        $urls = 0;

        foreach ($files as $name => $file) {
            if (SitemapGenerator::ROOT === $name) {
                continue;
            }

            $item = $this->cache->getItem(self::SECTION_PREFIX . $name);
            $item->set($file->toXml());
            $item->expiresAfter($this->ttl + self::SECTION_GRACE);
            $this->cache->save($item);

            $sections[] = $name;
            $urls += \count($file);
        }

        $this->logger->info('Sitemap built: {sections} sections, {urls} URLs.', [
            'sections' => \count($sections),
            'urls' => $urls,
        ]);

        return ['xml' => $files[SitemapGenerator::ROOT]->toXml(), 'sections' => $sections];
    }
}
