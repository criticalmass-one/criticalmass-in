<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\Criticalmass\SeoPage\SeoPageInterface;
use App\EventSubscriber\KernelEventSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class KernelEventSubscriberTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function canonicalProvider(): iterable
    {
        yield 'https bleibt https' => ['https://criticalmass.in/hamburg', 'https://criticalmass.in/hamburg'];
        yield 'http wird https' => ['http://criticalmass.in/hamburg', 'https://criticalmass.in/hamburg'];
        yield 'www faellt weg' => ['https://www.criticalmass.in/', 'https://criticalmass.in/'];
        yield 'http und www' => ['http://www.criticalmass.in/calendar', 'https://criticalmass.in/calendar'];
        yield 'http im Pfad bleibt' => ['https://criticalmass.in/search?q=http-www.test', 'https://criticalmass.in/search?q=http-www.test'];
    }

    #[DataProvider('canonicalProvider')]
    public function testCanonicalLink(string $uri, string $expected): void
    {
        $seoPage = $this->createMock(SeoPageInterface::class);
        $seoPage->expects(self::once())->method('setCanonicalLink')->with($expected);

        $event = new ControllerEvent(
            $this->createMock(HttpKernelInterface::class),
            static fn () => null,
            Request::create($uri),
            HttpKernelInterface::MAIN_REQUEST,
        );

        (new KernelEventSubscriber($seoPage))->onController($event);
    }
}
