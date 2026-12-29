<?php declare(strict_types=1);

namespace Tests\Entity;

use App\Entity\User;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Uid\Uuid;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    #[Test]
    public function everyUserGetsRoleUserExactlyOnce(): void
    {
        self::assertSame(['ROLE_USER'], (new User())->getRoles());
        self::assertSame(['ROLE_USER'], (new User())->setRoles(['ROLE_USER'])->getRoles());
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], (new User())->setRoles(['ROLE_ADMIN'])->getRoles());
    }

    #[Test]
    public function hasRoleOnlyLooksAtExplicitlyAssignedRoles(): void
    {
        $user = (new User())->setRoles(['ROLE_ADMIN']);

        self::assertTrue($user->hasRole('ROLE_ADMIN'));
        self::assertFalse($user->hasRole('ROLE_MODERATOR'));
        // The implicit ROLE_USER from getRoles() is not visible to hasRole().
        self::assertFalse($user->hasRole('ROLE_USER'));
    }

    #[Test]
    public function oauthAccountsAreDetectedByProviderIds(): void
    {
        self::assertFalse((new User())->isOauthAccount());
        self::assertTrue((new User())->setFacebookId('123')->isFacebookAccount());
        self::assertTrue((new User())->setFacebookId('123')->isOauthAccount());
        self::assertTrue((new User())->setStravaId('456')->isStravaAccount());
        self::assertTrue((new User())->setStravaId('456')->isOauthAccount());
    }

    #[Test]
    public function userIdentifierIsTheEmailNotTheUsername(): void
    {
        $user = (new User())->setUsername('malte')->setEmail('malte@example.org');

        self::assertSame('malte@example.org', $user->getUserIdentifier());
    }

    /**
     * Konten aus Facebook/Strava ohne Adresse: Symfony lehnt eine leere Kennung
     * ab („Empty user identifier“), sie kaemen sonst nicht mehr hinein.
     */
    #[Test]
    public function accountWithoutEmailHasAStableNonEmptyIdentifier(): void
    {
        foreach ([null, '', '   ', 'kein-at-zeichen'] as $email) {
            $user = (new User())->setUsername('malte')->setStravaId('4711')->setEmail($email);

            $identifier = $user->getUserIdentifier();

            self::assertNotSame('', $identifier);
            self::assertTrue(User::isAccountIdentifier($identifier));
            self::assertStringNotContainsString('@', $identifier);
            self::assertSame(User::ACCOUNT_IDENTIFIER_PREFIX.$user->getWebauthnUserHandle(), $identifier);
            self::assertTrue(Uuid::isValid((string) $user->getWebauthnUserHandle()), 'nicht zu erraten');
            self::assertSame($identifier, $user->getUserIdentifier(), 'stabil');
        }

        $other = (new User())->setUsername('malte')->setStravaId('4711');
        self::assertNotSame((new User())->setStravaId('4711')->getUserIdentifier(), $other->getUserIdentifier(), 'eindeutig');
    }

    #[Test]
    public function existingHandleBecomesTheIdentifierAndTheAddressWinsOnceSet(): void
    {
        $user = (new User())->setWebauthnUserHandle('11111111-2222-4333-8444-555555555555');

        self::assertSame('account:11111111-2222-4333-8444-555555555555', $user->getUserIdentifier());

        $user->setEmail('neu@example.org');
        self::assertSame('neu@example.org', $user->getUserIdentifier());
        self::assertSame('11111111-2222-4333-8444-555555555555', $user->getWebauthnUserHandle());
    }

    #[Test]
    public function rememberMeFingerprintOfAccountsWithAddressIsUnchanged(): void
    {
        $user = (new User())->setEmail('malte@example.org');
        self::assertSame('malte@example.org', $user->getRememberMeFingerprint());

        $user->renewSecurityStamp();
        self::assertSame('malte@example.org'."\n".$user->getSecurityStamp(), $user->getRememberMeFingerprint());

        $withoutEmail = (new User())->setWebauthnUserHandle('11111111-2222-4333-8444-555555555555');
        self::assertSame('account:11111111-2222-4333-8444-555555555555', $withoutEmail->getRememberMeFingerprint());
    }

    #[Test]
    public function onlyIdentifiersWithoutAtSignAreAccountIdentifiers(): void
    {
        self::assertTrue(User::isAccountIdentifier('account:11111111-2222-4333-8444-555555555555'));
        self::assertFalse(User::isAccountIdentifier('account:jemand@example.org'));
        self::assertFalse(User::isAccountIdentifier('jemand@example.org'));
        self::assertFalse(User::isAccountIdentifier(''));
    }
}
