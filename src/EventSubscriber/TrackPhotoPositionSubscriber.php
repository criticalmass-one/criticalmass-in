<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Criticalmass\Image\PhotoGps\TrackPositionWithdrawal;
use App\Event\Track\TrackDeletedEvent;
use App\Event\Track\TrackHiddenEvent;
use App\Event\Track\TrackTrimmedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Wer einen Track beschneidet, ausblendet oder loescht, nimmt auch die daraus
 * abgeleiteten Positionen seiner Fotos zurueck.
 */
class TrackPhotoPositionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly TrackPositionWithdrawal $trackPositionWithdrawal,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Nach dem TrackEventSubscriber: Dann steht der neue Bereich fest.
        return [
            TrackTrimmedEvent::NAME => ['withdraw', -10],
            TrackHiddenEvent::NAME => ['withdraw', -10],
            TrackDeletedEvent::NAME => ['withdraw', -10],
        ];
    }

    public function withdraw(TrackTrimmedEvent|TrackHiddenEvent|TrackDeletedEvent $event): void
    {
        $this->trackPositionWithdrawal->withdraw($event->getTrack());
    }
}
