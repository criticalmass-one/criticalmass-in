<?php declare(strict_types=1);

namespace Tests\SocialNetwork\FeedsApi;

use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileReleaser;
use App\Entity\SocialNetworkProfile;
use App\Repository\SocialNetworkProfileRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class FeedsProfileReleaserTest extends TestCase
{
    private function releaser(int $sharedBy, FeedsApiClientInterface $client): FeedsProfileReleaser
    {
        $repository = $this->createMock(SocialNetworkProfileRepository::class);
        $repository->method('countOtherEnabledWithFeedsProfileId')->with(9001)->willReturn($sharedBy);

        return new FeedsProfileReleaser($client, $repository, new NullLogger());
    }

    public function testDeletesUnsharedFeedsProfile(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->expects(self::once())->method('deleteProfile')->with(9001);

        $this->releaser(0, $client)->release(9001, new SocialNetworkProfile());
    }

    public function testKeepsFeedsProfileUsedByAnotherProfile(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->expects(self::never())->method('deleteProfile');

        $this->releaser(1, $client)->release(9001, new SocialNetworkProfile());
    }

    public function testFeedsOutageIsOnlyLogged(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->method('deleteProfile')->willThrowException(new \RuntimeException('down'));

        self::assertFalse($this->releaser(0, $client)->release(9001, new SocialNetworkProfile()));
    }

    public function testDisablingKeepsTheFeedsIdForARetryWhenFeedsIsDown(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->method('deleteProfile')->willThrowException(new \RuntimeException('down'));

        $profile = (new SocialNetworkProfile())->setFeedsProfileId(9001);
        $this->releaser(0, $client)->disable($profile);

        self::assertFalse($profile->isEnabled());
        self::assertSame(9001, $profile->getFeedsProfileId());
    }

    public function testDisablingASharedProfileDropsTheFeedsId(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->expects(self::never())->method('deleteProfile');

        $profile = (new SocialNetworkProfile())->setFeedsProfileId(9001);
        $this->releaser(1, $client)->disable($profile);

        self::assertNull($profile->getFeedsProfileId());
    }

    public function testDisablingReleasesTheProfile(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->expects(self::once())->method('deleteProfile')->with(9001);

        $profile = (new SocialNetworkProfile())->setFeedsProfileId(9001);
        $this->releaser(0, $client)->disable($profile);

        self::assertFalse($profile->isEnabled());
        self::assertNull($profile->getFeedsProfileId());
    }

    public function testDisablingAnUnlinkedProfileDoesNotCallFeeds(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->expects(self::never())->method('deleteProfile');

        $profile = new SocialNetworkProfile();
        $this->releaser(0, $client)->disable($profile);

        self::assertFalse($profile->isEnabled());
    }
}
