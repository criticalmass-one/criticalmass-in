<?php declare(strict_types=1);

namespace Tests\Criticalmass\Util;

use App\Criticalmass\Util\PageNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class PageNumberTest extends TestCase
{
    #[DataProvider('pageProvider')]
    public function testPageNumberStaysInRange(string $query, int $expected): void
    {
        self::assertSame($expected, PageNumber::fromRequest(Request::create('/list' . $query)));
    }

    /** @return iterable<string, array{string, int}> */
    public static function pageProvider(): iterable
    {
        yield 'missing' => ['', 1];
        yield 'usual' => ['?page=3', 3];
        yield 'zero' => ['?page=0', 1];
        yield 'negative' => ['?page=-5', 1];
        yield 'very large' => ['?page=9223372036854775807', PageNumber::MAX];
    }

    /**
     * Neue Listen nehmen ebenfalls PageNumber, sonst endet `?page=0` dort im 500er.
     */
    public function testNoControllerPassesThePageNumberUncheckedToThePaginator(): void
    {
        $unchecked = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../../src/Controller', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_contains((string) file_get_contents($file->getPathname()), "getInt('page', 1)")) {
                $unchecked[] = $file->getFilename();
            }
        }

        self::assertSame([], $unchecked);
    }
}
