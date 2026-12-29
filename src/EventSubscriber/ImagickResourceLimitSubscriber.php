<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Criticalmass\Image\Guard\ImagickResourceLimits;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Setzt die ImageMagick-Grenzen der Anwendung (ImagickResourceLimits) vor
 * jeder Anfrage und jedem Befehl — also auch, bevor Liip eine Fassung rechnet.
 */
final class ImagickResourceLimitSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['apply', 4096],
            ConsoleEvents::COMMAND => ['apply', 4096],
        ];
    }

    public function apply(): void
    {
        ImagickResourceLimits::apply();
    }
}
