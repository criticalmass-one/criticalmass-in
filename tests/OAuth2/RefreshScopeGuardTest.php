<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\OAuth2\RefreshScopeGuard;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RefreshScopeGuardTest extends KernelTestCase
{
    public function testRefreshWithEmptyScopesIsRefused(): void
    {
        $inner = $this->createMock(ScopeRepositoryInterface::class);
        $inner->expects(self::never())->method('finalizeScopes');

        $this->expectException(OAuthServerException::class);

        (new RefreshScopeGuard($inner))->finalizeScopes([], 'refresh_token', $this->createStub(ClientEntityInterface::class), 'user@example.org');
    }

    public function testOtherGrantsAreHandedThrough(): void
    {
        $inner = $this->createMock(ScopeRepositoryInterface::class);
        $inner->expects(self::once())->method('finalizeScopes')->willReturn([]);

        self::assertSame([], (new RefreshScopeGuard($inner))->finalizeScopes([], 'authorization_code', $this->createStub(ClientEntityInterface::class)));
    }

    public function testTheGuardIsWiredIntoTheAuthorizationServer(): void
    {
        self::bootKernel();

        self::assertInstanceOf(RefreshScopeGuard::class, self::getContainer()->get(ScopeRepositoryInterface::class));
    }
}
