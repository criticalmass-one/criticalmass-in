<?php declare(strict_types=1);

namespace Tests\Criticalmass\RateLimit;

use App\Criticalmass\RateLimit\CreationLimit;
use App\Entity\Subride;
use App\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class CreationLimitTest extends TestCase
{
    private function limit(?User $user): CreationLimit
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $limiter = new RateLimiterFactory(['id' => 'test', 'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 day'], new InMemoryStorage());

        return new CreationLimit($security, $limiter, $limiter, $limiter, $limiter);
    }

    public function testServicesWithoutAnAccountAreExempt(): void
    {
        $this->expectNotToPerformAssertions();
        $limit = $this->limit(null);

        for ($i = 0; $i < 10; ++$i) {
            $limit->denyIfExhausted(new Subride());
        }
    }

    public function testCopyingCountsEveryEntry(): void
    {
        $limit = $this->limit(new User());
        $limit->denyIfExhausted(new Subride(), 2);

        $this->expectException(TooManyRequestsHttpException::class);
        $limit->denyIfExhausted(new Subride(), 2);
    }

    public function testMoreThanTheWholeLimitAtOnceIsPossibleOnce(): void
    {
        $limit = $this->limit(new User());
        $limit->denyIfExhausted(new Subride(), 100);

        $this->expectException(TooManyRequestsHttpException::class);
        $limit->denyIfExhausted(new Subride());
    }
}
