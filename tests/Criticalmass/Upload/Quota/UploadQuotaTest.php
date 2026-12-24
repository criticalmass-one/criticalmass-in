<?php declare(strict_types=1);

namespace Tests\Criticalmass\Upload\Quota;

use App\Criticalmass\Upload\Quota\UploadQuota;
use App\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

class UploadQuotaTest extends TestCase
{
    private const int MEBIBYTE = 1024 * 1024;

    public function testAskingDoesNotCount(): void
    {
        $quota = $this->quota(files: 1, volume: 10);

        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($quota->isExhausted($this->user(1), self::MEBIBYTE));
        }
    }

    public function testTheNumberOfFilesIsLimitedPerAccount(): void
    {
        $quota = $this->quota(files: 2, volume: 100);

        $quota->record($this->user(1), 10);
        self::assertFalse($quota->isExhausted($this->user(1), 10));

        $quota->record($this->user(1), 10);
        self::assertTrue($quota->isExhausted($this->user(1), 10));
        self::assertFalse($quota->isExhausted($this->user(2), 10));
    }

    public function testTheVolumeIsLimited(): void
    {
        $quota = $this->quota(files: 100, volume: 10);

        $quota->record($this->user(1), 7 * self::MEBIBYTE);

        self::assertFalse($quota->isExhausted($this->user(1), 3 * self::MEBIBYTE));
        self::assertTrue($quota->isExhausted($this->user(1), 3 * self::MEBIBYTE + 1));
    }

    public function testAFileBeyondTheRestUsesUpTheRest(): void
    {
        $quota = $this->quota(files: 100, volume: 10);

        $quota->record($this->user(1), 7 * self::MEBIBYTE);
        $quota->record($this->user(1), 50 * self::MEBIBYTE);

        self::assertTrue($quota->isExhausted($this->user(1), 1));
    }

    private function quota(int $files, int $volume): UploadQuota
    {
        return new UploadQuota(
            new RateLimiterFactory(['id' => 'files', 'policy' => 'sliding_window', 'limit' => $files, 'interval' => '1 day'], new InMemoryStorage()),
            new RateLimiterFactory(['id' => 'volume', 'policy' => 'sliding_window', 'limit' => $volume, 'interval' => '1 day'], new InMemoryStorage()),
        );
    }

    private function user(int $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }
}
