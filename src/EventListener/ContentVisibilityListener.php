<?php declare(strict_types=1);

namespace App\EventListener;

use App\Criticalmass\Visibility\ContentVisibility;
use App\Criticalmass\Visibility\HandlesClosedPlace;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Antwortet mit 404, wenn eine Seite oder ein API-Endpunkt einen Inhalt als
 * Argument bekommt, den es fuer die anfragende Person nicht gibt
 * (ContentVisibility). Gilt fuer jede Aktion, auch fuer neue — egal ob das
 * Argument aus einem Slug oder einer ID kommt.
 *
 * Teilanfragen aus Templates gehoeren zu einer schon geprueften Seite. Laeuft
 * vor IsGranted, damit die Antwort nicht verraet, dass es den Inhalt gibt.
 */
#[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: 30)]
final class ContentVisibilityListener
{
    public function __construct(
        private readonly ContentVisibility $contentVisibility,
    ) {
    }

    public function __invoke(ControllerArgumentsEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $attribute = $event->getAttributes(HandlesClosedPlace::class)[0] ?? null;

        if (null !== $attribute && !$attribute->onlyBlocked) {
            return;
        }

        foreach ($event->getArguments() as $argument) {
            if (\is_object($argument)) {
                $this->contentVisibility->denyUnlessAccessible($argument, null === $attribute);
            }
        }
    }
}
