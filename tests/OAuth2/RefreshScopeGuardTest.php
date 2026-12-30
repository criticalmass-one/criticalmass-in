<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\OAuth2\RefreshScopeGuard;
use App\OAuth2\TokenSubject;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class RefreshScopeGuardTest extends KernelTestCase
{
    public function testRefreshWithEmptyScopesIsRefused(): void
    {
        $inner = $this->createMock(ScopeRepositoryInterface::class);
        $inner->expects(self::never())->method('finalizeScopes');

        $this->expectException(OAuthServerException::class);

        $this->guard($inner)->finalizeScopes([], 'refresh_token', $this->createStub(ClientEntityInterface::class), 'user@example.org');
    }

    public function testOtherGrantsAreHandedThrough(): void
    {
        $inner = $this->createMock(ScopeRepositoryInterface::class);
        $inner->expects(self::once())->method('finalizeScopes')->willReturn([]);

        self::assertSame([], $this->guard($inner)->finalizeScopes([], 'authorization_code', $this->createStub(ClientEntityInterface::class)));
    }

    public function testTheGuardIsWiredIntoTheAuthorizationServer(): void
    {
        self::bootKernel();

        self::assertInstanceOf(RefreshScopeGuard::class, self::getContainer()->get(ScopeRepositoryInterface::class));
    }

    private function guard(ScopeRepositoryInterface $inner): RefreshScopeGuard
    {
        return new RefreshScopeGuard($inner, $this->createStub(TokenSubject::class), $this->createStub(RateLimiterFactoryInterface::class));
    }
}
