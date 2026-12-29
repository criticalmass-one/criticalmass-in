<?php declare(strict_types=1);

namespace App\Criticalmass\Sitemap;

use Presta\SitemapBundle\Service\Generator;
use Presta\SitemapBundle\Sitemap\XmlConstraint;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Der Generator des Bundles gibt je Aufruf eine Datei heraus und wirft den
 * Rest weg; fuer den Index fuellt er dabei alle Abschnitte. Diese Fassung
 * gibt nach einem Durchlauf alles zurueck, damit der Aufbau nur einmal laeuft.
 */
class SitemapGenerator extends Generator
{
    public const string ROOT = 'root';

    public function __construct(EventDispatcherInterface $dispatcher, UrlGeneratorInterface $router, ?int $itemsBySet = null)
    {
        parent::__construct($dispatcher, $router, $itemsBySet);

        // Kein pauschales "jetzt", keine pauschale Wichtigkeit: Ein Eintrag
        // traegt nur, was der Subscriber ihm ausdruecklich mitgibt.
        $this->setDefaults(['priority' => null, 'changefreq' => null, 'lastmod' => null]);
    }

    /**
     * Index (Schluessel "root") und alle Abschnitte, auch die bei Ueberlauf
     * entstandenen (ride_0, ride_1, ...).
     *
     * @return array<string, XmlConstraint>
     */
    public function fetchAll(): array
    {
        try {
            $this->populate();

            return [self::ROOT => $this->getRoot()] + $this->urlsets;
        } finally {
            $this->reset();
        }
    }
}
