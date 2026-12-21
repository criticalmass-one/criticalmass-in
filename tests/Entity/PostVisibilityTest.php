<?php declare(strict_types=1);

namespace Tests\Entity;

use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\Thread;
use PHPUnit\Framework\TestCase;

/**
 * F14: Post::isPubliclyVisible() entscheidet, was API und MCP einzeln ausliefern.
 */
final class PostVisibilityTest extends TestCase
{
    public function testEnabledCommentIsVisible(): void
    {
        self::assertTrue((new Post())->isPubliclyVisible());
    }

    public function testWithdrawnPostIsHidden(): void
    {
        self::assertFalse((new Post())->setEnabled(false)->isPubliclyVisible());
    }

    public function testPostOfWithdrawnThreadIsHidden(): void
    {
        $post = (new Post())->setThread((new Thread())->setEnabled(false));

        self::assertFalse($post->isPubliclyVisible());
    }

    public function testPostOfVisibleThreadIsVisible(): void
    {
        self::assertTrue((new Post())->setThread(new Thread())->isPubliclyVisible());
    }

    public function testCommentOnHiddenPhotoIsHidden(): void
    {
        self::assertFalse((new Post())->setPhoto((new Photo())->setEnabled(false))->isPubliclyVisible());
        self::assertFalse((new Post())->setPhoto((new Photo())->setDeleted(true))->isPubliclyVisible());

        $restricted = (new Photo())->setRide((new Ride())->setRestrictedPhotoAccess(true));
        self::assertFalse((new Post())->setPhoto($restricted)->isPubliclyVisible());
    }

    public function testCommentOnPublicPhotoIsVisible(): void
    {
        self::assertTrue((new Post())->setPhoto(new Photo())->isPubliclyVisible());
    }
}
