<?php declare(strict_types=1);

namespace Tests\Translation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Jeder feste Uebersetzungsschluessel der Domaene "messages", den ein Template
 * nennt, braucht einen Text in messages.de.yml. Fehlt er, steht der Schluessel
 * selbst auf der Seite, ohne dass ein Fehler faellt.
 *
 * Erfasst sind {% trans %}schluessel{% endtrans %} sowie 'schluessel'|trans
 * und 'schluessel'|hint_trans. Nicht erfasst sind zusammengesetzte Schluessel
 * (cycle.event_date.*), Schluessel aus PHP und Aufrufe mit eigener Domaene
 * (KnpPaginatorBundle, FOSOAuthServerBundle).
 */
final class TemplateTranslationKeysTest extends TestCase
{
    private const string KEY = '[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)+';

    public function testEveryFixedMessageKeyInTemplatesIsTranslated(): void
    {
        $projectDir = dirname(__DIR__, 2);
        $messages = Yaml::parseFile($projectDir.'/translations/messages.de.yml');

        $keys = [];

        foreach ((new Finder())->files()->in($projectDir.'/templates')->name('*.twig') as $file) {
            foreach (self::messageKeys($file->getContents()) as $key) {
                $keys[$key] = $file->getRelativePathname();
            }
        }

        self::assertNotEmpty($keys, 'Keine Uebersetzungsschluessel in den Templates gefunden.');

        foreach ($keys as $key => $template) {
            $value = $messages;

            foreach (explode('.', $key) as $part) {
                $value = is_array($value) ? ($value[$part] ?? null) : null;
            }

            self::assertIsString($value, sprintf('"%s" (in %s) fehlt in translations/messages.de.yml.', $key, $template));
            self::assertNotSame('', trim($value), sprintf('"%s" ist leer.', $key));
        }
    }

    public function testKeysOfOtherDomainsAreLeftOut(): void
    {
        $template = <<<'TWIG'
            {{ 'label_previous'|trans([], 'KnpPaginatorBundle') }}
            {{ 'authorize.accept'|trans({}, 'FOSOAuthServerBundle') }}
            {{ 'paginator.next'|trans({'%page%': 2}, 'KnpPaginatorBundle') }}
            {{ 'track_privacy.hint_link'|trans }}
            {{ 'hint_modal.ride.edit_button.text'|hint_trans({'%city%': city.city}) }}
            {{ ('cycle.event_date.day.' ~ cycle.dayOfWeek)|trans }}
            {% trans %}criticalmass.logoname{% endtrans %}
            {% trans from 'KnpPaginatorBundle' %}label.next{% endtrans %}
            TWIG;

        self::assertSame([
            'criticalmass.logoname',
            'hint_modal.ride.edit_button.text',
            'track_privacy.hint_link',
        ], self::messageKeys($template));
    }

    /** @return list<string> */
    private static function messageKeys(string $template): array
    {
        $keys = [];

        preg_match_all('/\{%-?\s*trans\s*-?%\}\s*('.self::KEY.')\s*\{%-?\s*endtrans\s*-?%\}/', $template, $tags);

        foreach ($tags[1] as $key) {
            $keys[] = $key;
        }

        // Der Rest des Aufrufs bis zur schliessenden Klammer entscheidet ueber
        // die Domaene: Das zweite Argument von trans() nennt sie.
        preg_match_all("/'(".self::KEY.")'\s*\|\s*(?:hint_)?trans\b(\s*\((?:[^()]|\([^()]*\))*\))?/", $template, $filters, PREG_SET_ORDER);

        foreach ($filters as $filter) {
            $arguments = $filter[2] ?? '';

            if (preg_match('/[\]}]\s*,\s*[\'"]/', $arguments)) {
                continue;
            }

            $keys[] = $filter[1];
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }
}
