<?php declare(strict_types=1);

namespace Tests\Criticalmass\Util;

use App\Criticalmass\Util\AttachmentDisposition;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AttachmentDispositionTest extends TestCase
{
    #[TestWith(['Tour', 'attachment; filename=Tour.ics'])]
    #[TestWith(['a"; filename="b.exe', 'attachment; filename="a_; filename=_b.exe.ics"; filename*=utf-8\'\'a%22%3B%20filename%3D%22b.exe.ics'])]
    #[TestWith(["Köln\r\n5/7 50%", 'attachment; filename="K_ln 5-7 50-.ics"; filename*=utf-8\'\'K%C3%B6ln%205-7%2050-.ics'])]
    #[TestWith(['', 'attachment; filename=download.ics'])]
    public function testCreates(string $name, string $expected): void
    {
        self::assertSame($expected, AttachmentDisposition::create($name, 'ics'));
    }
}
