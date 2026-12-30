<?php declare(strict_types=1);

namespace App\Criticalmass\RideDuplicates\RideMerger;

use App\Entity\Ride;
use App\Entity\RideRoute;

class RideMerger extends AbstractRideMerger
{
    public function merge(): Ride
    {
        // Hat die Zieltour schon einen Routenverlauf, bleibt der gültig.
        $activeRoute = $this->newestActiveRoute();

        /** @var Ride $sourceRide */
        foreach ($this->sourceRides as $sourceRide) {
            // Zeigt eine Quelltour ihre Fotos nur Angemeldeten, gilt das fuer die
            // zusammengefuehrte Tour: Die Fotos wechseln nur die Tour, nicht ihr Publikum.
            if ($sourceRide->getRestrictedPhotoAccess() && !$sourceRide->getPhotos()->isEmpty()) {
                $this->targetRide->setRestrictedPhotoAccess(true);
            }

            $relationProperties = ['weather', 'estimate', 'track', 'subride', 'post', 'photo', 'socialNetworkProfile', 'rideRoute'];

            foreach ($relationProperties as $relationProperty) {
                $getMethodName = sprintf('get%ss', ucfirst($relationProperty));
                $addMethodName = sprintf('add%s', ucfirst($relationProperty));
                $removeMethodName = sprintf('remove%s', ucfirst($relationProperty));

                foreach ($sourceRide->$getMethodName() as $relationObject) {
                    $sourceRide->$removeMethodName($relationObject);
                    $this->targetRide->$addMethodName($relationObject);

                    $relationObject->setRide($this->targetRide);
                }
            }
        }

        $this->keepOneActiveRoute($activeRoute ?? $this->newestActiveRoute());

        return $this->targetRide;
    }

    /**
     * Je Tour gilt ein Routenverlauf. Bringen die Quelltouren weitere aktive mit, bleiben
     * sie als Verlauf der Geschichte stehen, gelten aber nicht mehr.
     */
    private function keepOneActiveRoute(?RideRoute $keep): void
    {
        foreach ($this->targetRide->getRideRoutes() as $rideRoute) {
            if ($rideRoute !== $keep && $rideRoute->isEnabled()) {
                $rideRoute->disable(null);
            }
        }
    }

    private function newestActiveRoute(): ?RideRoute
    {
        $newest = null;

        foreach ($this->targetRide->getRideRoutes() as $rideRoute) {
            if (!$rideRoute->isEnabled()) {
                continue;
            }

            if (null === $newest
                || $rideRoute->getCreatedAt() > $newest->getCreatedAt()
                || ($rideRoute->getCreatedAt() == $newest->getCreatedAt() && (int) $rideRoute->getId() > (int) $newest->getId())) {
                $newest = $rideRoute;
            }
        }

        return $newest;
    }
}
