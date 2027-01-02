<?php declare(strict_types=1);

namespace Tests\Command;

use PHPUnit\Framework\TestCase;

/**
 * Gespeicherte Texte gehen in den Befehlen nur ueber ConsoleText in die Konsole.
 */
final class ConsoleTextUsageTest extends TestCase
{
    private const string TEXT_GETTERS = 'getTitle|getUsername|getEmail|getLocation|getOriginalName|getIdentifier|getNetwork|getDescription|getText|getSlug|getCity\(\)\??->getCity|getName|getMessage';

    public function testStoredTextsAreEscaped(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src/Command', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $source = (string) file_get_contents($file->getPathname());

            // $detectedNetwork ist eine Klasse aus dem Code, kein gespeicherter Text.
            foreach ($this->statements($source) as $line => $statement) {
                if (!preg_match('/->(?:writeln|write|table|addRow|addRows|section|title|text|listing|ask|askQuestion|confirm|success|error|warning|note|info|caution|comment|setMessage)\(|\$rows\[\]|new (?:Question|ConfirmationQuestion)\(|addRow/', $statement)) {
                    continue;
                }

                $rest = preg_replace('/ConsoleText::(?:plain|escaped)(\((?:[^()]++|(?1))*\))/', '', $statement);

                if (preg_match('/(?<!detectedNetwork)->(?:' . self::TEXT_GETTERS . ')\(\)/', (string) $rest, $match)) {
                    $found[] = sprintf('%s:%d %s', $file->getFilename(), $line, $match[0]);
                }
            }
        }

        self::assertSame([], $found);
    }

    /**
     * @return array<int, string> Zeilennummer => Anweisung
     */
    private function statements(string $source): array
    {
        $statements = [];
        $current = '';
        $start = 1;
        $line = 1;

        foreach (\PhpToken::tokenize($source) as $token) {
            if ('' === trim($current)) {
                $start = $token->line;
                $current = '';
            }

            if (!$token->is([T_COMMENT, T_DOC_COMMENT])) {
                $current .= $token->text;
            }

            if (in_array($token->text, [';', '{', '}'], true)) {
                $statements[$start . '.' . ++$line] = $current;
                $current = '';
            }
        }

        return array_combine(array_map(intval(...), array_keys($statements)), $statements);
    }
}
