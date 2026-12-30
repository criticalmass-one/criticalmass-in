<?php declare(strict_types=1);

namespace App\Criticalmass\OpenStreetMap\NominatimCityBridge;

use App\Criticalmass\RateLimit\ClientNetwork;
use App\Entity\City;
use App\Entity\Region;
use App\Repository\RegionRepository;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

class NominatimCityBridge extends AbstractNominatimCityBridge
{
    /**
     * Laender, die im Verzeichnis anders heissen als in der englischen Liste von ICU.
     * Polen gibt es dort doppelt; die Woiwodschaften liegen unter Polska.
     */
    private const array COUNTRY_NAMES = [
        'BA' => 'Bosnia and Herzegovina',
        'CD' => 'DR Congo',
        'CI' => 'Ivory Coast',
        'CZ' => 'Czech Republic',
        'MK' => 'Macedonia',
        'MM' => 'Myanmar',
        'PL' => 'Polska',
        'TR' => 'Turkey',
        'TT' => 'Trinidad and Tobago',
    ];

    /** Teile von Pfaden, die Scanner abklappern und die nie eine Stadt sind. */
    private const array SCANNERWOERTER = [
        'admin', 'administrator', 'wp', 'wordpress', 'phpmyadmin', 'pma', 'php', 'cgi', 'bin', 'xmlrpc',
        'login', 'backup', 'config', 'env', 'git', 'api', 'vendor', 'shell', 'console', 'debug', 'test',
        'sitemap', 'robots', 'favicon', 'autodiscover', 'owa', 'ecp', 'actuator', 'solr', 'jenkins',
    ];

    /**
     * Schlaegt eine Stadt bei Nominatim nach -- hoechstens.
     *
     * Die Route /{citySlug} faengt **jeden** unbekannten Pfad ab. Wer
     * criticalmass.in/work-here aufruft, loest damit eine Anfrage an
     * OpenStreetMap aus, und ein Crawler, der Karriereseiten sucht, loest
     * hunderte aus. Am 12.09.2026 kam von dort dreimal ein 429 zurueck --
     * und weil die Ausnahme niemand auffing, wurde aus der Abfuhr eines
     * fremden Dienstes ein Serverfehler auf unserer Seite.
     *
     * Drei Dinge halten das jetzt in Schranken, und jedes fuer sich reicht,
     * damit die Seite steht:
     *
     *   Der Ratenbegrenzer deckelt, was **wir** nach draussen schicken, auf
     *   Nominatims Hoechstmass von einer Anfrage je Sekunde. Ist der Eimer
     *   leer, unterbleibt die Anfrage.
     *
     *   Der Zwischenspeicher merkt sich auch die leeren Antworten. Derselbe
     *   unsinnige Pfad fragt sonst jedes Mal neu nach. Abgelehnte oder
     *   gescheiterte Anfragen merkt er sich dagegen nicht.
     *
     *   Seit Fund G12 (21.12.2026) zusaetzlich: Gefragt wird nur nach
     *   Pfaden, die wie ein Ortsname aussehen, in normalisierter Schreibweise
     *   (/Hamburg, /hamburg und /hamburg- teilen sich einen Eintrag). Vor dem
     *   globalen Eimer steht einer je Besucher, damit ein einzelner Crawler
     *   mit Zufallspfaden nicht das ganze Kontingent der Server-IP leert.
     *
     *   Und scheitert es doch -- 429, Zeitueberschreitung, Wartung --, gibt
     *   es null statt einer Ausnahme. Die Vorlage kennt diesen Fall laengst
     *   und schreibt dann "wir konnten keine Stadt zu deiner Suche finden",
     *   was die ehrlichere Auskunft ist als ein 500er.
     */
    public function lookupCity(string $citySlug): ?City
    {
        $citySlug = self::normalisieren($citySlug);

        if (null === $citySlug) {
            return null;
        }

        $rohdaten = $this->rohdatenHolen($citySlug);

        return null === $rohdaten ? null : $this->createCity($rohdaten);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function rohdatenHolen(string $citySlug): ?array
    {
        // Der Schluessel muss die Anfrage eindeutig beschreiben und darf die
        // Zeichen nicht enthalten, die PSR-6 verbietet.
        $schluessel = 'nominatim_city_' . hash('xxh128', $citySlug);

        try {
            $gemerkt = $this->cache->get($schluessel, function () use ($citySlug): array|false {
                // false statt null: Der Zwischenspeicher unterscheidet "nichts
                // gefunden" sonst nicht von "noch nicht gefragt" und liefe fuer
                // jeden unbekannten Pfad ins Leere.
                return $this->beiNominatimFragen($citySlug) ?? false;
            });
        } catch (NominatimUnavailableException) {
            // Abgelehnt oder gescheitert: nichts merken. Sonst gaelte eine
            // echte Stadt nach einem einzigen 429 eine Woche lang als
            // unbekannt.
            return null;
        }

        return false === $gemerkt ? null : $gemerkt;
    }

    /**
     * Liefert null nur, wenn Nominatim wirklich nichts gefunden hat.
     *
     * @return array<string, mixed>|null
     *
     * @throws NominatimUnavailableException wenn nicht gefragt oder keine Antwort kam
     */
    private function beiNominatimFragen(string $citySlug): ?array
    {
        $request = $this->requestStack?->getMainRequest();

        if (null !== $request && null !== $this->nominatimClientLimiter
            && !$this->nominatimClientLimiter->create(ClientNetwork::of($request))->consume()->isAccepted()) {
            $this->logger->info('Nominatim nicht gefragt: Kontingent dieses Besuchers erschoepft.', [
                'stadt' => $citySlug,
            ]);

            throw new NominatimUnavailableException('Nominatim-Kontingent des Besuchers erschoepft.');
        }

        if (!$this->nominatimLimiter->create()->consume()->isAccepted()) {
            $this->logger->warning('Nominatim nicht gefragt: eigenes Kontingent erschoepft.', [
                'stadt' => $citySlug,
            ]);

            throw new NominatimUnavailableException('Nominatim-Kontingent erschoepft.');
        }

        try {
            $response = $this->httpClient->request('GET', self::NOMINATIM_URL . 'search', [
                'query' => [
                    'city' => $citySlug,
                    'format' => 'json',
                    'addressdetails' => 1,
                ],
                'headers' => [
                    // Nominatim verlangt eine Kennung, unter der man erreichbar
                    // ist. "criticalmass.in/1.0" allein erfuellt das nicht.
                    'User-Agent' => 'criticalmass.in (https://criticalmass.in/)',
                ],
                'timeout' => 5,
            ]);

            $result = $response->toArray();
        } catch (HttpClientException $ausnahme) {
            $this->logger->warning('Nominatim hat nicht geantwortet.', [
                'stadt' => $citySlug,
                'grund' => $ausnahme->getMessage(),
            ]);

            throw new NominatimUnavailableException('Nominatim hat nicht geantwortet.', 0, $ausnahme);
        }

        $erster = array_shift($result);

        return is_array($erster) ? $erster : null;
    }

    /**
     * Ortsnamenartige Schreibweise eines Pfades, sonst null.
     *
     * Erlaubt sind Buchstaben (auch Umlaute und Akzente), Leerzeichen,
     * Bindestriche, Unterstriche, Punkte und Apostrophe, hoechstens 60
     * Zeichen und fuenf Woerter. Ziffern und typische Scannerpfade
     * (wp-admin, phpmyadmin, …) loesen keine Anfrage aus.
     */
    public static function normalisieren(string $citySlug): ?string
    {
        $name = mb_strtolower(trim(rawurldecode($citySlug)));
        $name = (string) preg_replace('/[\s_\-+]+/u', ' ', $name);
        $name = trim($name, " .'");

        if ('' === $name || mb_strlen($name) < 2 || mb_strlen($name) > 60) {
            return null;
        }

        if (1 !== preg_match("/^\\p{L}[\\p{L}\\p{M} .']*$/u", $name)) {
            return null;
        }

        $woerter = explode(' ', $name);

        if (\count($woerter) > 5) {
            return null;
        }

        foreach ($woerter as $wort) {
            if (\in_array($wort, self::SCANNERWOERTER, true)) {
                return null;
            }
        }

        return $name;
    }

    /**
     * Die Region fehlt, wenn die Adresse zu keiner im Verzeichnis passt. Portugal etwa
     * ist dort in Norte, Centro, … geteilt, Nominatim nennt nur den Distrikt (#923).
     * Dann waehlt sie, wer die Stadt anlegt.
     *
     * @param array<string, mixed> $result
     */
    protected function createCity(array $result): ?City
    {
        $cityName = $this->getCityNameFromResult($result);

        if (!$cityName) {
            return null;
        }

        /** @var RegionRepository $regionRepository */
        $regionRepository = $this->doctrine->getRepository(Region::class);
        $region = $regionRepository->findForAddress(
            $this->getStateNamesFromResult($result),
            $this->getCountryNamesFromResult($result),
        );

        $this->cityFactory
            ->withLatitude((float) $result['lat'])
            ->withLongitude((float) $result['lon'])
            ->withName($cityName)
            ->withTitle(sprintf('Critical Mass %s', $cityName))
        ;

        if (null !== $region) {
            $this->cityFactory->withRegion($region);
        }

        return $this->cityFactory->build();
    }

    /**
     * Je nach Land nennt Nominatim die Ebene unter dem Land anders: Canberra liegt in
     * einem "territory", Dublin in einer "region".
     *
     * @param array<string, mixed> $result
     *
     * @return list<string>
     */
    private function getStateNamesFromResult(array $result): array
    {
        $address = $result['address'];

        return array_values(array_filter([
            $address['state'] ?? $this->getCityStateFromResult($result),
            $address['territory'] ?? null,
            $address['province'] ?? null,
            $address['region'] ?? null,
        ], is_string(...)));
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return list<string>
     */
    private function getCountryNamesFromResult(array $result): array
    {
        $code = strtoupper((string) ($result['address']['country_code'] ?? ''));

        if (1 !== preg_match('/^[A-Z]{2}$/', $code)) {
            return [];
        }

        return [self::COUNTRY_NAMES[$code] ?? \Locale::getDisplayRegion('-' . $code, 'en')];
    }

    /**
     * Stadtstaaten wie Berlin, Hamburg oder Wien nennt Nominatim ohne "state": Dort ist
     * die Stadt selbst die oberste Verwaltungseinheit und traegt deren ISO-Kennung.
     *
     * @param array<string, mixed> $result
     */
    private function getCityStateFromResult(array $result): ?string
    {
        return isset($result['address']['ISO3166-2-lvl4']) ? $result['address']['city'] ?? null : null;
    }

    /**
     * @param array<string, mixed> $result
     */
    protected function getCityNameFromResult(array $result): ?string
    {
        // Wer nach einem Stadtteil sucht, meint ihn und nicht die Stadt, in der er liegt.
        $type = $result['addresstype'] ?? null;

        if (in_array($type, ['borough', 'city_district', 'suburb'], true) && isset($result['address'][$type])) {
            return $result['address'][$type];
        }

        $propertyOrder = ['city', 'town', 'village', 'suburb'];

        foreach ($propertyOrder as $property) {
            if (array_key_exists($property, $result['address'])) {
                return $result['address'][$property];
            }
        }

        return null;
    }
}
