<?php declare(strict_types=1);

namespace Tests\Translation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Jeder Hinweis-Dialog braucht Titel und Text in messages.de.yml. Fehlt einer,
 * zeigt der Dialog den Schluessel selbst an (so lange bei "Optionen" auf der
 * Stadtseite und "Fotos hochladen" auf der Tourseite).
 */
final class HintModalTranslationTest extends TestCase
{
    public function testEveryHintModalKeyInTemplatesIsTranslated(): void
    {
        $projectDir = dirname(__DIR__, 2);
        $messages = Yaml::parseFile($projectDir.'/translations/messages.de.yml');

        $keys = [];

        foreach ((new Finder())->files()->in($projectDir.'/templates')->name('*.twig') as $file) {
            preg_match_all("/'(hint_modal\.[a-z_.]+)'\s*\|\s*(?:hint_)?trans/", $file->getContents(), $matches);

            foreach ($matches[1] as $key) {
                $keys[$key] = $file->getRelativePathname();
            }
        }

        self::assertNotEmpty($keys, 'Keine hint_modal-Schluessel in den Templates gefunden.');

        foreach ($keys as $key => $template) {
            $value = $messages;

            foreach (explode('.', $key) as $part) {
                $value = is_array($value) ? ($value[$part] ?? null) : null;
            }

            self::assertIsString($value, sprintf('"%s" (in %s) fehlt in translations/messages.de.yml.', $key, $template));
            self::assertNotSame('', trim($value), sprintf('"%s" ist leer.', $key));
        }
    }

    /**
     * Die Hinweistexte sind HTML und werden im Dialog als HTML ausgegeben. trans()
     * setzt Parameter (Stadtname!) roh ein -- deshalb muss jeder Text mit
     * Parametern ueber hint_trans laufen, das sie vorher maskiert
     * (Sicherheitsbericht F7).
     */
    public function testHintTextsWithParametersUseTheEscapingFilter(): void
    {
        $projectDir = dirname(__DIR__, 2);
        $offenders = [];

        foreach ((new Finder())->files()->in($projectDir.'/templates')->name('*.twig') as $file) {
            if (preg_match_all("/'(hint_modal\.[a-z_.]+\.text)'\s*\|\s*trans\s*\(/", $file->getContents(), $matches)) {
                foreach ($matches[1] as $key) {
                    $offenders[] = sprintf('%s in %s', $key, $file->getRelativePathname());
                }
            }
        }

        self::assertSame([], $offenders, 'Hinweistexte mit Parametern brauchen |hint_trans statt |trans.');
    }
}
