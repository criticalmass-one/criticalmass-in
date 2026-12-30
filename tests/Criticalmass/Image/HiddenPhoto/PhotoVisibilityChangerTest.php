<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\HiddenPhoto;

use App\Criticalmass\Image\HiddenPhoto\PhotoVisibilityChanger;
use App\Entity\Photo;
use App\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * F25: Ein von der Moderation ausgeblendetes Foto darf der Hochladende nicht
 * wieder einschalten.
 */
class PhotoVisibilityChangerTest extends TestCase
{
    public function testOwnerCannotRevertAModerationDecision(): void
    {
        [$photo, $owner, $admin] = $this->scenario();
        $changer = new PhotoVisibilityChanger();

        $changer->setEnabled($photo, false, $admin, true);
        self::assertTrue($photo->isHiddenByModeration());

        $this->expectException(AccessDeniedException::class);

        try {
            $changer->setEnabled($photo, true, $owner, false);
        } finally {
            self::assertFalse($photo->isEnabled());
        }
    }

    public function testOwnerCannotUndeleteAModerationDeletion(): void
    {
        [$photo, $owner, $admin] = $this->scenario();
        $changer = new PhotoVisibilityChanger();

        $changer->setDeleted($photo, true, $admin, true);

        $this->expectException(AccessDeniedException::class);
        $changer->setDeleted($photo, false, $owner, false);
    }

    public function testTheModerationMayConfirmWhatTheOwnerHasHidden(): void
    {
        foreach (['setEnabled' => false, 'setDeleted' => true] as $method => $hidden) {
            [$photo, $owner, $admin] = $this->scenario();
            $changer = new PhotoVisibilityChanger();

            $changer->$method($photo, $hidden, $owner, false);
            self::assertFalse($photo->isHiddenByModeration());

            $changer->$method($photo, $hidden, $admin, true);
            self::assertTrue($photo->isHiddenByModeration(), $method);
            self::assertFalse($changer->mayReveal($photo, false));
        }
    }

    public function testConfirmingAVisiblePhotoIsNoModerationDecision(): void
    {
        [$photo, , $admin] = $this->scenario();
        $changer = new PhotoVisibilityChanger();

        $changer->setEnabled($photo, true, $admin, true);
        $changer->setDeleted($photo, false, $admin, true);

        self::assertFalse($photo->isHiddenByModeration());
    }

    public function testModerationCanRevertItsOwnDecision(): void
    {
        [$photo, , $admin] = $this->scenario();
        $changer = new PhotoVisibilityChanger();

        $changer->setEnabled($photo, false, $admin, true);
        $changer->setEnabled($photo, true, $admin, true);

        self::assertTrue($photo->isEnabled());
        self::assertFalse($photo->isHiddenByModeration());
    }

    public function testOwnerHidingAndShowingOwnPhotoStaysPossible(): void
    {
        [$photo, $owner] = $this->scenario();
        $changer = new PhotoVisibilityChanger();

        $changer->setEnabled($photo, false, $owner, false);
        self::assertFalse($photo->isHiddenByModeration());

        $changer->setEnabled($photo, true, $owner, false);
        self::assertTrue($photo->isEnabled());
    }

    public function testAnAdminHidingTheirOwnPhotoIsNoModerationDecision(): void
    {
        [$photo, $owner] = $this->scenario();
        $changer = new PhotoVisibilityChanger();

        $changer->setEnabled($photo, false, $owner, true);

        self::assertFalse($photo->isHiddenByModeration());
    }

    /** #1713: Nur Geloeschtes verliert nach vier Wochen seine Dateien, Ausgeblendetes nie. */
    public function testOnlyDeletingStartsTheRetentionPeriod(): void
    {
        [$photo, $owner, $admin] = $this->scenario();
        $changer = new PhotoVisibilityChanger();

        $changer->setEnabled($photo, false, $admin, true);
        self::assertNull($photo->getRemovedAt());

        $changer->setEnabled($photo, true, $admin, true);
        $changer->setEnabled($photo, false, $owner, false);
        self::assertNull($photo->getRemovedAt());

        $changer->setDeleted($photo, true, $owner, false);
        self::assertNotNull($photo->getRemovedAt());

        $changer->setDeleted($photo, false, $owner, false);
        self::assertNull($photo->getRemovedAt());
    }

    public function testAPurgedPhotoStaysHidden(): void
    {
        [$photo, , $admin] = $this->scenario();
        $photo->setEnabled(false)->clearCaptureData();

        $this->expectException(AccessDeniedException::class);
        (new PhotoVisibilityChanger())->setDeleted($photo, false, $admin, true);
    }

    /**
     * @return array{Photo, User, User}
     */
    private function scenario(): array
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 10);
        $admin = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($admin, 1);

        $photo = new Photo();
        $photo->setUser($owner);

        return [$photo, $owner, $admin];
    }
}
