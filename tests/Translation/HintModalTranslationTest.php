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
            preg_match_all("/'(hint_modal\.[a-z_.]+)'\s*\|\s*trans/", $file->getContents(), $matches);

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
}
