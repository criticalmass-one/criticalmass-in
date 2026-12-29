<?php declare(strict_types=1);

namespace Tests\Entity;

use App\Entity\Track;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

class TrackUsernameTest extends TestCase
{
    public function testTheUsernameFollowsTheAccount(): void
    {
        $user = (new User())->setUsername('vorher');
        $track = (new Track())->setUser($user);

        self::assertSame('vorher', $track->getUsername());

        $user->setUsername('nachher');

        self::assertSame('nachher', $track->getUsername());
        self::assertStringStartsWith('nachher(', (string) $track);
    }

    public function testATrackWithoutAccountHasNoUsername(): void
    {
        self::assertNull((new Track())->getUsername());
    }
}
