<?php declare(strict_types=1);

namespace Tests\Criticalmass\RideDuplicates;

use App\Criticalmass\RideDuplicates\RideMerger\RideMerger;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\RideRoute;
use App\Entity\SocialNetworkProfile;
use App\Entity\Subride;
use App\Entity\Track;
use App\Entity\Weather;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\EntityIdHelper;

final class RideMergerTest extends TestCase
{
    private function ride(int $id): Ride
    {
        $ride = new Ride();
        EntityIdHelper::setId($ride, $id);

        return $ride;
    }

    #[Test]
    public function movesAllRelationsFromSourceRidesToTheTarget(): void
    {
        $target = $this->ride(1);
        $source = $this->ride(2);

        $track = (new Track())->setRide($source);
        $photo = (new Photo())->setRide($source);
        $post = (new Post())->setRide($source);
        $subride = (new Subride())->setRide($source);
        $estimate = (new RideEstimate())->setRide($source);
        $weather = (new Weather())->setRide($source);
        $profile = (new SocialNetworkProfile())->setRide($source);
        $route = (new RideRoute())->setRide($source);

        $source
            ->addTrack($track)
            ->addPhoto($photo)
            ->addPost($post)
            ->addSubride($subride)
            ->addEstimate($estimate)
            ->addWeather($weather)
            ->addSocialNetworkProfile($profile)
            ->addRideRoute($route);

        $merged = (new RideMerger())->setTargetRide($target)->addSourceRide($source)->merge();

        self::assertSame($target, $merged);

        self::assertSame([$track], $target->getTracks()->toArray());
        self::assertSame([$photo], $target->getPhotos()->toArray());
        self::assertSame([$post], $target->getPosts()->toArray());
        self::assertSame([$subride], $target->getSubrides()->toArray());
        self::assertSame([$estimate], $target->getEstimates()->toArray());
        self::assertSame([$weather], $target->getWeathers()->toArray());
        self::assertSame([$profile], $target->getSocialNetworkProfiles()->toArray());
        self::assertSame([$route], $target->getRideRoutes()->toArray());

        foreach ([$track, $photo, $post, $subride, $estimate, $weather, $profile, $route] as $relation) {
            self::assertSame($target, $relation->getRide());
        }

        self::assertCount(0, $source->getTracks());
        self::assertCount(0, $source->getPhotos());
        self::assertCount(0, $source->getPosts());
        self::assertCount(0, $source->getRideRoutes(), 'Sonst bricht das Löschen der Quelltour am Fremdschlüssel.');
        self::assertTrue($route->isEnabled(), 'Hatte das Ziel keinen Routenverlauf, gilt der mitgebrachte.');
    }

    #[Test]
    public function theTargetKeepsItsOwnRouteAndMovedOnesStayAsHistory(): void
    {
        $target = $this->ride(1);
        $own = (new RideRoute())->setRide($target)->setPolyline('ziel');
        $ownOld = (new RideRoute())->setRide($target)->setPolyline('ziel-alt')->setEnabled(false);
        $target->addRideRoute($ownOld)->addRideRoute($own);

        $source = $this->ride(2);
        $moved = (new RideRoute())->setRide($source)->setPolyline('quelle');
        $movedOld = (new RideRoute())->setRide($source)->setPolyline('quelle-alt')->setEnabled(false);
        $source->addRideRoute($movedOld)->addRideRoute($moved);

        (new RideMerger())->setTargetRide($target)->addSourceRide($source)->merge();

        self::assertCount(4, $target->getRideRoutes());
        self::assertTrue($own->isEnabled());
        self::assertFalse($moved->isEnabled());
        self::assertNotNull($moved->getDisabledAt());
        self::assertNull($moved->getDisabledBy(), 'Hier handelt kein Konto.');
        self::assertFalse($ownOld->isEnabled());
        self::assertFalse($movedOld->isEnabled());
        self::assertSame('quelle', $moved->getPolyline(), 'Deaktiviert wird nur; der Verlauf bleibt stehen.');
        self::assertSame($target, $moved->getRide());
    }

    #[Test]
    public function ofSeveralMovedRoutesOnlyTheNewestStaysActive(): void
    {
        $target = $this->ride(1);

        $a = $this->ride(2);
        $older = (new RideRoute())->setRide($a);
        EntityIdHelper::setId($older, 10);
        $a->addRideRoute($older);

        $b = $this->ride(3);
        $newer = (new RideRoute())->setRide($b);
        EntityIdHelper::setId($newer, 11);
        $b->addRideRoute($newer);

        (new RideMerger())->setTargetRide($target)->addSourceRides([$b, $a])->merge();

        self::assertCount(2, $target->getRideRoutes());
        self::assertTrue($newer->isEnabled());
        self::assertFalse($older->isEnabled());
    }

    #[Test]
    public function sourceRidesAreDeduplicatedById(): void
    {
        $target = $this->ride(1);
        $source = $this->ride(2);
        $source->addTrack((new Track())->setRide($source));

        $merged = (new RideMerger())
            ->setTargetRide($target)
            ->addSourceRides([$source, $source])
            ->addSourceRide($source)
            ->merge();

        self::assertCount(1, $merged->getTracks());
    }

    #[Test]
    public function mergingSeveralSourcesKeepsExistingTargetRelations(): void
    {
        $target = $this->ride(1);
        $ownTrack = (new Track())->setRide($target);
        $target->addTrack($ownTrack);

        $a = $this->ride(2);
        $a->addTrack((new Track())->setRide($a));
        $b = $this->ride(3);
        $b->addTrack((new Track())->setRide($b));

        $merged = (new RideMerger())->setTargetRide($target)->addSourceRides([$a, $b])->merge();

        self::assertCount(3, $merged->getTracks());
        self::assertContains($ownTrack, $merged->getTracks()->toArray());
    }

    #[Test]
    public function photosKeepTheirAudience(): void
    {
        $target = $this->ride(1);
        $restricted = $this->ride(2)->setRestrictedPhotoAccess(true);
        $photo = (new Photo())->setRide($restricted);
        $restricted->addPhoto($photo);

        (new RideMerger())->setTargetRide($target)->addSourceRide($restricted)->merge();

        self::assertTrue($target->getRestrictedPhotoAccess());
        self::assertFalse($photo->isPubliclyVisible());
    }

    #[Test]
    public function aRestrictedRideWithoutPhotosRestrictsNothing(): void
    {
        $target = $this->ride(1);

        (new RideMerger())->setTargetRide($target)->addSourceRide($this->ride(2)->setRestrictedPhotoAccess(true))->merge();

        self::assertFalse($target->getRestrictedPhotoAccess());
    }
}
