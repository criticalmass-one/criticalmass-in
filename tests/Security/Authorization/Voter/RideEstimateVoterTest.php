<?php declare(strict_types=1);

namespace Tests\Security\Authorization\Voter;

use App\Entity\RideEstimate;
use App\Entity\User;
use App\Security\Authorization\Voter\RideEstimateVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class RideEstimateVoterTest extends TestCase
{
    private function token(?User $user): TokenInterface
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $token->method('getRoleNames')->willReturn($user instanceof User ? $user->getRoles() : []);

        return $token;
    }

    /**
     * @param list<string> $roles
     */
    private function user(array $roles = []): User
    {
        return (new User())->setRoles($roles);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function attributeProvider(): iterable
    {
        yield 'edit' => ['edit'];
        yield 'delete' => ['delete'];
    }

    #[DataProvider('attributeProvider')]
    public function testOwnerIsGranted(string $attribute): void
    {
        $owner = $this->user();
        $estimate = (new RideEstimate())->setUser($owner);

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            (new RideEstimateVoter())->vote($this->token($owner), $estimate, [$attribute])
        );
    }

    #[DataProvider('attributeProvider')]
    public function testStrangerIsDenied(string $attribute): void
    {
        $estimate = (new RideEstimate())->setUser($this->user());

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            (new RideEstimateVoter())->vote($this->token($this->user()), $estimate, [$attribute])
        );
    }

    #[DataProvider('attributeProvider')]
    public function testAdminIsGranted(string $attribute): void
    {
        $estimate = (new RideEstimate())->setUser($this->user());

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            (new RideEstimateVoter())->vote($this->token($this->user(['ROLE_ADMIN'])), $estimate, [$attribute])
        );
    }

    #[DataProvider('attributeProvider')]
    public function testAnonymousVisitorIsDenied(string $attribute): void
    {
        $estimate = (new RideEstimate())->setUser($this->user());

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            (new RideEstimateVoter())->vote($this->token(null), $estimate, [$attribute])
        );
    }

    #[DataProvider('attributeProvider')]
    public function testEstimateWithoutUserIsOnlyEditableByAdmins(string $attribute): void
    {
        $estimate = new RideEstimate();

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            (new RideEstimateVoter())->vote($this->token($this->user()), $estimate, [$attribute])
        );
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            (new RideEstimateVoter())->vote($this->token($this->user(['ROLE_ADMIN'])), $estimate, [$attribute])
        );
    }

    public function testUnsupportedAttributeAbstains(): void
    {
        $owner = $this->user();
        $estimate = (new RideEstimate())->setUser($owner);

        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            (new RideEstimateVoter())->vote($this->token($owner), $estimate, ['view'])
        );
    }
}
