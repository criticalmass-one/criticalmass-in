<?php declare(strict_types=1);

namespace Tests\Criticalmass\Util;

use App\Criticalmass\Util\ConsoleText;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class ConsoleTextTest extends TestCase
{
    public function testControlCharactersAndMarkupAreNotInterpreted(): void
    {
        $text = "Tour\e[2J\r\n\u{202E}<info>gut</info>";

        self::assertSame('Tour [2J <info>gut</info>', ConsoleText::plain($text));
        self::assertSame('', ConsoleText::plain(null));

        $output = new BufferedOutput(decorated: true);
        $output->write(ConsoleText::escaped($text));
        self::assertSame('Tour [2J <info>gut</info>', $output->fetch());
    }

    /** Darauf verlaesst sich plain(). */
    public function testBlocksEscapeMarkupThemselves(): void
    {
        foreach (['success', 'error', 'warning', 'note', 'info'] as $block) {
            $output = new BufferedOutput();
            (new SymfonyStyle(new ArrayInput([]), $output))->$block(ConsoleText::plain('<info>gut</info>'));
            self::assertStringContainsString('<info>gut</info>', $output->fetch(), $block);
        }
    }
}
