<?php declare(strict_types=1);

namespace App\Criticalmass\Sitemap;

use Presta\SitemapBundle\Sitemap\Url\Url;
use Presta\SitemapBundle\Sitemap\Url\UrlConcrete;
use Presta\SitemapBundle\Sitemap\Url\UrlDecorator;
use Presta\SitemapBundle\Sitemap\Urlset;

/**
 * Ein Abschnitt, der sich das juengste Aenderungsdatum seiner Eintraege merkt.
 * Das Urlset des Bundles kennt nur den Zeitpunkt, zu dem es angelegt wurde.
 */
class DatedUrlset extends Urlset
{
    private ?\DateTimeInterface $newestEntry = null;

    public function addUrl(Url $url): void
    {
        parent::addUrl($url);

        while ($url instanceof UrlDecorator) {
            $url = $url->getUrlDecorated();
        }

        $lastmod = $url instanceof UrlConcrete ? $url->getLastmod() : null;

        if (null !== $lastmod && (null === $this->newestEntry || $lastmod > $this->newestEntry)) {
            $this->newestEntry = $lastmod;
        }
    }

    /** Null, wenn kein Eintrag ein Aenderungsdatum traegt. */
    public function getNewestEntry(): ?\DateTimeInterface
    {
        return $this->newestEntry;
    }
}
