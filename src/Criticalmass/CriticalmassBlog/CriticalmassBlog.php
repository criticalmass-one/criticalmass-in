<?php declare(strict_types=1);

namespace App\Criticalmass\CriticalmassBlog;

use App\Criticalmass\CriticalmassBlog\Model\BlogArticle;
use App\Criticalmass\Util\SafeUrl;

class CriticalmassBlog implements CriticalmassBlogInterface
{
    /**
     * Bewusst ohne LIBXML_NOENT: Damit setzte libxml externe Entitaeten ein, und
     * LIBXML_NONET sperrt nur das Netz, nicht file:// -- ein manipulierter Feed
     * haette lokale Dateien (etwa .env.local) in den Titel und damit in den
     * Footer jeder Seite holen koennen (Sicherheitsbericht F33).
     */
    public const int LIBXML_OPTIONS = LIBXML_NOCDATA | LIBXML_NONET;

    public function getArticles(): array
    {
        try {
            $xml = @simplexml_load_file(static::BLOG_FEED_URL, 'SimpleXMLElement', self::LIBXML_OPTIONS);
        } catch (\Exception $e) {
            return [];
        }

        return $xml ? $this->articlesFromXml($xml) : [];
    }

    /**
     * @return list<BlogArticle>
     */
    public function parseFeed(string $feed): array
    {
        try {
            $xml = @simplexml_load_string($feed, 'SimpleXMLElement', self::LIBXML_OPTIONS);
        } catch (\Exception $e) {
            return [];
        }

        return $xml ? $this->articlesFromXml($xml) : [];
    }

    /**
     * @return list<BlogArticle>
     */
    private function articlesFromXml(\SimpleXMLElement $xml): array
    {
        if (!isset($xml->channel->item)) {
            return [];
        }

        $articleList = [];

        foreach ($xml->channel->item as $entry) {
            // Der Link landet im Footer als href: nur http(s).
            $link = SafeUrl::sanitize((string) $entry->link);

            if (null === $link) {
                continue;
            }

            try {
                $pubDate = new \DateTime((string) $entry->pubDate);
            } catch (\Exception $e) {
                continue;
            }

            $articleList[] = new BlogArticle((string) $entry->title, $link, $pubDate);
        }

        return $articleList;
    }
}
