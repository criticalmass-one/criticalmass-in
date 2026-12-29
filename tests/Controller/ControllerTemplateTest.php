<?php declare(strict_types=1);

namespace Tests\Controller;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Zwei Aktionen riefen jahrelang Templates auf, die es nicht mehr gab. Ohne
 * Route fiel das nie auf.
 */
final class ControllerTemplateTest extends TestCase
{
    public function testEveryTemplateNamedInAControllerExists(): void
    {
        $projectDir = \dirname(__DIR__, 2);
        $checked = 0;
        $missing = [];

        foreach ((new Finder())->files()->in($projectDir . '/src/Controller')->name('*.php') as $file) {
            preg_match_all('/[\'"]([\w:.\/-]+\.html\.twig)[\'"]/', $file->getContents(), $matches);

            foreach ($matches[1] as $template) {
                ++$checked;

                if (!is_file($projectDir . '/templates/' . $template)) {
                    $missing[] = sprintf('%s in %s', $template, $file->getRelativePathname());
                }
            }
        }

        self::assertGreaterThan(0, $checked);
        self::assertSame([], $missing);
    }
}
