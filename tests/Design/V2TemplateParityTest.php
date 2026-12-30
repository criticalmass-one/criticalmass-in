<?php declare(strict_types=1);

namespace Tests\Design;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/** Schutzvorkehrungen der bisherigen Fassung, die in der neuen nicht fehlen duerfen. */
final class V2TemplateParityTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../templates/';

    /** @return iterable<string, array{string, string}> */
    public static function pairs(): iterable
    {
        foreach ((new Finder())->files()->in(self::TEMPLATES . 'v2')->name('*.twig') as $file) {
            $name = str_replace('\\', '/', $file->getRelativePathname());

            if (is_file(self::TEMPLATES . $name)) {
                yield $name => [(string) file_get_contents(self::TEMPLATES . $name), $file->getContents()];
            }
        }
    }

    #[DataProvider('pairs')]
    public function testNewVersionKeepsAnalyticsOff(string $old, string $new): void
    {
        $empty = '/\{%-?\s*block analytics\s*-?%\}\s*\{%-?\s*endblock/';

        self::assertSame((bool) preg_match($empty, $old), (bool) preg_match($empty, $new), 'Der Block analytics weicht von der bisherigen Fassung ab.');
    }

    #[DataProvider('pairs')]
    public function testNewVersionKeepsPagesOutOfSearchEngines(string $old, string $new): void
    {
        if (!preg_match('/name="robots"[^>]*noindex/', $old)) {
            $this->expectNotToPerformAssertions();

            return;
        }

        self::assertMatchesRegularExpression('/name="robots"[^>]*noindex/', $new);
    }
}
