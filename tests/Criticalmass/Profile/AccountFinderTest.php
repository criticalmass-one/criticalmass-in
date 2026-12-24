<?php declare(strict_types=1);

namespace Tests\Criticalmass\Profile;

use App\Criticalmass\Profile\AccountFinder;
use App\Criticalmass\Profile\AccountLookupException;
use App\Entity\User;
use App\Repository\UserRepository;
use PHPUnit\Framework\TestCase;

final class AccountFinderTest extends TestCase
{
    /**
     * @param array<int, string> $accounts Kontonummer => Benutzername
     */
    private function finder(array $accounts): AccountFinder
    {
        $users = [];

        foreach ($accounts as $id => $username) {
            $users[$id] = (new User())->setId($id)->setUsername($username);
        }

        $repository = $this->createStub(UserRepository::class);
        $repository->method('find')->willReturnCallback(static function (int $id) use ($users): ?User {
            self::assertLessThanOrEqual(2147483647, $id);

            return $users[$id] ?? null;
        });
        $repository->method('findBy')->willReturnCallback(static fn (array $criteria): array => array_values(array_filter(
            $users,
            static fn (User $user): bool => $user->getUsername() === $criteria['username'],
        )));

        return new AccountFinder($repository);
    }

    public function testDigitsFindAnAccountByNumberOrByUsername(): void
    {
        $finder = $this->finder([7 => 'malte', 9000 => '2015', 12 => '12']);

        self::assertSame(7, $finder->byIdOrUsername('7')->getId());
        self::assertSame(9000, $finder->byIdOrUsername('2015')->getId());
        self::assertSame(12, $finder->byIdOrUsername('12')->getId(), 'Nummer und Name desselben Kontos.');
        self::assertSame(7, $finder->byIdOrUsername('malte')->getId());
    }

    public function testDigitsThatFitTwoAccountsAreRejectedUnlessMarkedAsNumber(): void
    {
        $finder = $this->finder([2015 => 'fremd', 9000 => '2015']);

        self::assertSame(2015, $finder->byIdOrUsername('#2015')->getId());
        self::assertSame(2015, $finder->byIdOrEmail('#2015')->getId());
        self::assertSame(9000, $finder->byIdOrUsername('#9000')->getId());

        $this->expectException(AccountLookupException::class);
        $this->expectExceptionMessage('#2015, #9000');
        $finder->byIdOrUsername('2015');
    }

    public function testUnknownAndOversizedNumbersAreReported(): void
    {
        $this->expectException(AccountLookupException::class);
        $this->expectExceptionMessage('Kein Konto');
        $this->finder([7 => 'malte'])->byIdOrUsername('99999999999');
    }
}
