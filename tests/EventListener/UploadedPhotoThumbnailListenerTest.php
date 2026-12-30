<?php declare(strict_types=1);

namespace Tests\EventListener;

use App\Criticalmass\Image\HiddenPhoto\PrivatePhotoRenderer;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Event\Photo\PhotoUploadedEvent;
use App\EventListener\UploadedPhotoThumbnailListener;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class UploadedPhotoThumbnailListenerTest extends TestCase
{
    /** @var list<array{string, string}> */
    private array $rendered = [];

    private function listener(float $budget = UploadedPhotoThumbnailListener::BUDGET_SECONDS): UploadedPhotoThumbnailListener
    {
        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter): bool {
            $this->rendered[] = [$path, $filter];

            if ('broken.jpg' === $path) {
                throw new \RuntimeException('broken');
            }

            return true;
        });

        $privateRenderer = $this->createStub(PrivatePhotoRenderer::class);
        $privateRenderer->method('render')->willReturnCallback(function (Photo $photo, string $filter): string {
            $this->rendered[] = [(string) $photo->getImageName(), 'private:' . $filter];

            return '/private/file.jpg';
        });

        return new UploadedPhotoThumbnailListener(static fn (): FilterService => $filterService, static fn (): PrivatePhotoRenderer => $privateRenderer, new NullLogger(), $budget);
    }

    private static function photo(string $name, bool $enabled = true): Photo
    {
        $photo = (new Photo())->setEnabled($enabled);
        $photo->setImageName($name);

        return $photo;
    }

    public function testAWholeGalleryIsRenderedAfterTheResponse(): void
    {
        $listener = $this->listener();
        $expected = [];

        for ($i = 0; $i < 32; ++$i) {
            $listener->onPhotoUploaded(new PhotoUploadedEvent(self::photo($i . '.jpg')));
            $expected[] = [$i . '.jpg', 'gallery_photo_thumb'];
        }

        self::assertSame([], $this->rendered);

        $listener->renderThumbnails();
        self::assertSame($expected, $this->rendered);

        $listener->renderThumbnails();
        self::assertCount(32, $this->rendered, 'Jedes Foto nur einmal.');
        self::assertSame('0', ini_get('max_execution_time'), 'Auf der Kommandozeile bleibt die Laufzeit unbegrenzt.');
    }

    public function testPhotosOfARestrictedRideAreRenderedPrivately(): void
    {
        $photo = self::photo('restricted.jpg');
        $photo->setRide((new Ride())->setRestrictedPhotoAccess(true));

        $listener = $this->listener();
        $listener->onPhotoUploaded(new PhotoUploadedEvent($photo));
        $listener->renderThumbnails();

        self::assertSame([['restricted.jpg', 'private:gallery_photo_thumb']], $this->rendered);
    }

    public function testDisabledPhotosAreLeftOut(): void
    {
        $listener = $this->listener();
        $listener->onPhotoUploaded(new PhotoUploadedEvent(self::photo('hidden.jpg', false)));
        $listener->renderThumbnails();

        self::assertSame([], $this->rendered);
    }

    public function testAFailureDoesNotStopTheOthers(): void
    {
        $listener = $this->listener();
        $listener->onPhotoUploaded(new PhotoUploadedEvent(self::photo('broken.jpg')));
        $listener->onPhotoUploaded(new PhotoUploadedEvent(self::photo('fine.jpg')));
        $listener->renderThumbnails();

        self::assertSame(['broken.jpg', 'fine.jpg'], array_column($this->rendered, 0));
    }

    public function testItStopsWhenTheTimeIsUp(): void
    {
        $listener = $this->listener(0.0);
        $listener->onPhotoUploaded(new PhotoUploadedEvent(self::photo('late.jpg')));
        $listener->renderThumbnails();

        self::assertSame([], $this->rendered);
    }
}
