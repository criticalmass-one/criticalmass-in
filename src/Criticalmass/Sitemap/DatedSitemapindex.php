<?php declare(strict_types=1);

namespace App\Criticalmass\Sitemap;

use Presta\SitemapBundle\Sitemap\Sitemapindex;
use Presta\SitemapBundle\Sitemap\Urlset;

/**
 * Der Index des Bundles nennt fuer jeden Abschnitt den Zeitpunkt des Aufbaus
 * als lastmod; nach jedem Neuaufbau saehe damit alles geaendert aus. Hier
 * steht das juengste Aenderungsdatum der Eintraege, oder gar keines.
 */
class DatedSitemapindex extends Sitemapindex
{
    protected function getSitemapXml(Urlset $urlset): string
    {
        $lastmod = $urlset instanceof DatedUrlset ? $urlset->getNewestEntry() : null;

        return '<sitemap><loc>' . $urlset->getLoc() . '</loc>'
            . (null === $lastmod ? '' : '<lastmod>' . $lastmod->format('c') . '</lastmod>')
            . '</sitemap>';
    }
}
