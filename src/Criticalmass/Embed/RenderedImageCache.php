<?php declare(strict_types=1);

namespace App\Criticalmass\Embed;

use App\Criticalmass\RateLimit\ClientNetwork;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Fertige Terminbilder und Jahresbilder der Staedte. Gezeichnet wird nur, was hier
 * fehlt, und das begrenzt je Client-Netz.
 */
class RenderedImageCache
{
    public function __construct(
        #[Autowire(service: 'cache.city_image')] private readonly CacheInterface $cache,
        #[Target] private readonly RateLimiterFactoryInterface $cityImageLimiter,
    ) {
    }

    /**
     * @param \Closure(): string $render
     *
     * @throws TooManyRequestsHttpException
     */
    public function get(Request $request, string $key, \Closure $render): string
    {
        return $this->cache->get(hash('sha256', $key), function () use ($request, $render): string {
            $limit = $this->cityImageLimiter->create(ClientNetwork::of($request))->consume();

            if (!$limit->isAccepted()) {
                throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many image requests.');
            }

            return $render();
        });
    }
}
