<?php declare(strict_types=1);

namespace Tests\Security\Authorization\Voter;

use App\Entity\CityCycle;
use App\Entity\Participation;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Thread;
use App\Entity\Track;
use App\Entity\User;
use App\Security\ApiToken\ApiTokenAuthenticator;
use App\Security\Authorization\Voter\AbstractVoter;
use App\Security\Authorization\Voter\CityCycleVoter;
use App\Security\Authorization\Voter\ParticipationVoter;
use App\Security\Authorization\Voter\PhotoVoter;
use App\Security\Authorization\Voter\PostVoter;
use App\Security\Authorization\Voter\RideEstimateVoter;
use App\Security\Authorization\Voter\RideVoter;
use App\Security\Authorization\Voter\ThreadVoter;
use App\Security\Authorization\Voter\TrackVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Ein API-Token eines Admins traegt nur ROLE_API_TOKEN: Kein Voter gibt ihm mehr als
 * jedem anderen Konto.
 */
final class AdminRightsFollowTheTokenTest extends TestCase
{
    /** @return iterable<string, array{AbstractVoter, object, string}> */
    public static function adminOnly(): iterable
    {
        yield 'Zyklus' => [new CityCycleVoter(), (new CityCycle())->setDisabledByModeration(true)->setValidUntil(new \DateTime('2026-01-31')), 'edit'];
        yield 'Teilnahme' => [new ParticipationVoter(), new Participation(), 'delete'];
        yield 'Foto' => [new PhotoVoter(), (new Photo())->setUser(new User()), 'edit'];
        yield 'Beitrag' => [new PostVoter(), (new Post())->setUser(new User()), 'edit'];
        yield 'Schaetzung' => [new RideEstimateVoter(), new RideEstimate(), 'edit'];
        yield 'Tour' => [new RideVoter(), (new Ride())->setEnabled(false)->setDisabledByModeration(true), 'enable'];
        yield 'Thema' => [new ThreadVoter(), new Thread(), 'lock'];
        yield 'Track' => [new TrackVoter(), (new Track())->setUser(new User()), 'download'];
    }

    #[DataProvider('adminOnly')]
    public function testTheRolesOfTheTokenDecide(AbstractVoter $voter, object $subject, string $attribute): void
    {
        $admin = (new User())->setRoles(['ROLE_ADMIN']);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new PostAuthenticationToken($admin, 'main', $admin->getRoles()), $subject, [$attribute]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new PostAuthenticationToken($admin, 'api_token', [ApiTokenAuthenticator::ROLE]), $subject, [$attribute]));
    }
}
