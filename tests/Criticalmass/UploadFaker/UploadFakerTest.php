<?php declare(strict_types=1);

namespace Tests\Criticalmass\UploadFaker;

use App\Criticalmass\UploadFaker\UploadFaker;
use App\Entity\Track;
use PHPUnit\Framework\TestCase;

class UploadFakerTest extends TestCase
{
    public function testTheTemporaryFileIsPrivateAndCanBeDiscarded(): void
    {
        $faker = new UploadFaker();
        $track = new Track();

        $path = $faker->fakeUpload($track, 'trackFile', '<gpx/>', 'upload.gpx');

        try {
            self::assertStringEqualsFile($path, '<gpx/>');
            self::assertSame(0600, fileperms($path) & 0777);
            self::assertSame($path, $track->getTrackFile()?->getPathname());
        } finally {
            $faker->discard($path);
        }

        self::assertFileDoesNotExist($path);
    }
}
