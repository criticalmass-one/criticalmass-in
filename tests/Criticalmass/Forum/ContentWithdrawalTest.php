<?php declare(strict_types=1);

namespace Tests\Criticalmass\Forum;

use App\Criticalmass\Forum\ContentWithdrawal;
use App\Criticalmass\Forum\ForumStatistics;
use App\Entity\Board;
use App\Entity\Post;
use App\Entity\Thread;
use App\Entity\User;
use App\Repository\PostRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ContentWithdrawalTest extends TestCase
{
    #[TestWith([true, 1])]
    #[TestWith([false, 0])]
    public function testCountersOnlyDropWhileTheThreadIsShown(bool $threadShown, int $drops): void
    {
        $board = new Board();
        $user = $this->createMock(User::class);
        $user->expects(self::exactly($drops))->method('decForumPostCount');
        $post = (new Post())->setUser($user)->setThread((new Thread())->setBoard($board)->setEnabled($threadShown));

        $statistics = $this->createMock(ForumStatistics::class);
        $statistics->expects(self::once())->method('disablePost')->with($post, $threadShown ? $board : null);

        self::assertTrue((new ContentWithdrawal($statistics, $this->createStub(PostRepository::class)))->withdrawPost($post));
        self::assertFalse($post->getEnabled());
    }
}
