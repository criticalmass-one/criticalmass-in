<?php declare(strict_types=1);

namespace App\Criticalmass\Timeline\Collector;

use App\Criticalmass\Timeline\Item\RideTrackItem;
use App\Entity\Track;
use App\Enum\PolylineResolution;

class RideTrackCollector extends AbstractTimelineCollector
{
    protected string $entityClass = Track::class;

    protected function convertGroupedEntities(array $groupedEntities): AbstractTimelineCollector
    {
        /** @var Track $trackEntity */
        foreach ($groupedEntities as $trackEntity) {
            $item = new RideTrackItem();

            $item
                ->setUser($trackEntity->getUser())
                ->setRide($trackEntity->getRide())
                ->setTrack($trackEntity)
                ->setRideTitle($trackEntity->getRide()->getTitle())
                ->setDistance($trackEntity->getDistance())
                ->setDuration($trackEntity->getDurationInSeconds())
                ->setPolyline($trackEntity->getPolylineString(PolylineResolution::COARSE) ?? '')
                ->setPolylineColor(null !== $trackEntity->getUser() ? 'rgb(' . $trackEntity->getUser()->getColorRed() . ', ' . $trackEntity->getUser()->getColorGreen() . ', ' . $trackEntity->getUser()->getColorBlue() . ')' : 'rgb(0, 0, 0)')
                ->setDateTime($trackEntity->getCreationDateTime())
                ->setRideEnabled($trackEntity->getRide()->isEnabled());

            $this->addItem($item);
        }

        return $this;
    }
}
