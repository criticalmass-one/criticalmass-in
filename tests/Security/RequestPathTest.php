<?php declare(strict_types=1);

namespace Tests\Security;

use App\Security\RequestPath;
use App\Security\ServiceToken\ServiceTokenRequestMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RequestPathTest extends TestCase
{
    #[DataProvider('paths')]
    public function testComparesTheDecodedPath(string $path, bool $isApi): void
    {
        self::assertSame($isApi, RequestPath::isApi(Request::create($path)));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function paths(): iterable
    {
        yield 'plain' => ['/api/ride', true];
        yield 'encoded letter' => ['/%61pi/ride', true];
        yield 'encoded slash' => ['/api%2Fride', true];
        yield 'encoded twice' => ['/%2561pi/ride', false];
        yield 'longer segment' => ['/apiary', false];
        yield 'other page' => ['/hamburg', false];
    }

    public function testServiceTokenMatcherAcceptsEncodedPaths(): void
    {
        $request = Request::create('/%61pi/ride', 'POST');
        $request->headers->set('X-Criticalmass-Token', 'token');

        self::assertTrue((new ServiceTokenRequestMatcher())->matches($request));
    }
}
