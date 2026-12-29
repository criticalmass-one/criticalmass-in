<?php declare(strict_types=1);

namespace Tests\ValueResolver;

use App\ValueResolver\RequestParameterTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RequestParameterTraitTest extends TestCase
{
    private function lookup(Request $request, string $key): mixed
    {
        $subject = new class {
            use RequestParameterTrait;

            public function get(Request $request, string $key): mixed
            {
                return $this->getRequestParameter($request, $key);
            }
        };

        return $subject->get($request, $key);
    }

    #[Test]
    public function routeAttributeWinsOverQueryAndBody(): void
    {
        $request = Request::create('/?citySlug=query', 'POST', ['citySlug' => 'body']);
        $request->attributes->set('citySlug', 'attribute');

        self::assertSame('attribute', $this->lookup($request, 'citySlug'));
    }

    #[Test]
    public function queryStringWinsOverBody(): void
    {
        $request = Request::create('/?citySlug=query', 'POST', ['citySlug' => 'body']);

        self::assertSame('query', $this->lookup($request, 'citySlug'));
    }

    #[Test]
    public function bodyIsUsedWhenNothingElseMatches(): void
    {
        $request = Request::create('/', 'POST', ['citySlug' => 'body']);

        self::assertSame('body', $this->lookup($request, 'citySlug'));
    }

    #[Test]
    public function missingKeyGivesNull(): void
    {
        self::assertNull($this->lookup(Request::create('/'), 'missing'));
    }

    #[Test]
    public function emptyStringInQueryIsStillReturned(): void
    {
        self::assertSame('', $this->lookup(Request::create('/?citySlug='), 'citySlug'));
    }

    #[Test]
    public function arrayQueryParametersAreReturnedAsArrays(): void
    {
        self::assertSame(['1', '2'], $this->lookup(Request::create('/?ids[]=1&ids[]=2'), 'ids'));
    }
}
