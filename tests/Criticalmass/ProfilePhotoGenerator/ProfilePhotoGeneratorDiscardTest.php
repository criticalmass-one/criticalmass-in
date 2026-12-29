<?php declare(strict_types=1);

namespace Tests\Criticalmass\ProfilePhotoGenerator;

use App\Criticalmass\ProfilePhotoGenerator\ProfilePhotoGenerator;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfilePhotoGeneratorDiscardTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function names(): iterable
    {
        yield 'generated' => [bin2hex(random_bytes(16)) . '.jpg', true];
        yield 'generated before 02/2026' => [uniqid('', true) . '.jpg', true];
        yield 'uploaded, named by Vich' => [str_replace('.', '', uniqid('', true)) . '.jpg', false];
        yield 'uploaded png' => [str_replace('.', '', uniqid('', true)) . '.png', false];
        yield 'some other name' => ['portrait.jpg', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('names')]
    public function testOnlyGeneratedImagesAreDiscarded(string $name, bool $discarded): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(true);
        $filesystem->expects($discarded ? self::once() : self::never())->method('delete')->with($name);

        (new ProfilePhotoGenerator($filesystem, ''))->discard($name);
    }
}
