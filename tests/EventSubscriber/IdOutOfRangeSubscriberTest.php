<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\EventSubscriber\IdOutOfRangeSubscriber;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Eine ID jenseits des Integer-Bereichs (/photo/99999999999999999999) kann es
 * nicht geben — 404, kein Serverfehler.
 */
final class IdOutOfRangeSubscriberTest extends TestCase
{
    private function datenbankFehler(string $sqlState): DriverException
    {
        $treiberFehler = new class('value "99999999999999999999" is out of range for type integer', $sqlState) extends AbstractException {
        };

        return new DriverException($treiberFehler, null);
    }

    private function ereignis(\Throwable $fehler, string $methode = 'GET'): ExceptionEvent
    {
        return new ExceptionEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('/photo/99999999999999999999', $methode),
            HttpKernelInterface::MAIN_REQUEST,
            $fehler,
        );
    }

    public function testOutOfRangeOnReadBecomesNotFound(): void
    {
        $fehler = $this->datenbankFehler('22003');
        $ereignis = $this->ereignis($fehler);

        (new IdOutOfRangeSubscriber())($ereignis);

        $this->assertInstanceOf(NotFoundHttpException::class, $ereignis->getThrowable());
        $this->assertSame($fehler, $ereignis->getThrowable()->getPrevious());
    }

    public function testOutOfRangeWrappedInAnotherExceptionBecomesNotFound(): void
    {
        $ereignis = $this->ereignis(new \RuntimeException('Hydration', 0, $this->datenbankFehler('22003')), 'HEAD');

        (new IdOutOfRangeSubscriber())($ereignis);

        $this->assertInstanceOf(NotFoundHttpException::class, $ereignis->getThrowable());
    }

    public function testOutOfRangeWhileWritingStaysAServerError(): void
    {
        $fehler = $this->datenbankFehler('22003');
        $ereignis = $this->ereignis($fehler, 'POST');

        (new IdOutOfRangeSubscriber())($ereignis);

        $this->assertSame($fehler, $ereignis->getThrowable());
    }

    public function testOtherDatabaseErrorsStayServerErrors(): void
    {
        $fehler = $this->datenbankFehler('23505');
        $ereignis = $this->ereignis($fehler);

        (new IdOutOfRangeSubscriber())($ereignis);

        $this->assertSame($fehler, $ereignis->getThrowable());
    }

    public function testUnrelatedExceptionsAreLeftAlone(): void
    {
        $fehler = new \LogicException('etwas anderes');
        $ereignis = $this->ereignis($fehler);

        (new IdOutOfRangeSubscriber())($ereignis);

        $this->assertSame($fehler, $ereignis->getThrowable());
    }
}
