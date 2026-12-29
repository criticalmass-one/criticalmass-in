<?php declare(strict_types=1);

namespace App\EventListener;

use App\Criticalmass\Imagine\Rendition\ReplacedImageRenditions;
use App\Entity\City;
use App\Entity\Ride;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Raeumt die Bildfassungen weg, sobald ein Profil-, Stadt- oder Tourbild
 * ersetzt oder entfernt ist. Vich loescht nur die hochgeladene Datei; die
 * Fassungen unter public/media/cache liefert nginx sonst weiter aus.
 *
 * Der alte Name wird vor dem Flush festgehalten und danach mit dem neuen
 * verglichen: Vich setzt den Namen erst waehrend des Flushs, in der
 * Aenderungsliste steht der alte dann nicht mehr verlaesslich.
 *
 * Eine Anfrage, die das alte Bild kurz vor dem Flush gelesen hat, kann ihre
 * Fassung erst nach dem Loeschen ablegen. Deshalb laeuft nach dem Senden der
 * Antwort ein zweiter Durchgang, wie im PhotoVisibilityListener.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsEventListener(event: KernelEvents::TERMINATE, method: 'sweepAgain')]
#[AsEventListener(event: ConsoleEvents::TERMINATE, method: 'sweepAgain')]
class ReplacedImageListener
{
    /** @var list<array{class-string, string, User|City|Ride|null}> Entitaet null: wird geloescht */
    private array $pending = [];

    /** @var list<array{class-string, string}> */
    private array $replaced = [];

    public function __construct(
        private readonly ReplacedImageRenditions $renditions,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        $this->pending = [];

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof User || $entity instanceof City || $entity instanceof Ride) {
                $changeSet = $unitOfWork->getEntityChangeSet($entity);

                $this->note($entity, array_key_exists('imageName', $changeSet) ? $changeSet['imageName'][0] : $entity->getImageName(), $entity);
            }
        }

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof User || $entity instanceof City || $entity instanceof Ride) {
                $this->note($entity, $entity->getImageName(), null);
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as [$class, $name, $entity]) {
            if ($entity?->getImageName() !== $name) {
                $this->replaced[] = [$class, $name];
                $this->remove($class, $name);
            }
        }
    }

    public function sweepAgain(): void
    {
        $replaced = $this->replaced;
        $this->replaced = [];

        foreach ($replaced as [$class, $name]) {
            $this->remove($class, $name);
        }
    }

    private function note(object $entity, ?string $name, User|City|Ride|null $updated): void
    {
        $class = ReplacedImageRenditions::imageClassOf($entity);

        if (null !== $class && null !== $name && '' !== $name) {
            $this->pending[] = [$class, $name, $updated];
        }
    }

    /**
     * @param class-string $class
     */
    private function remove(string $class, string $name): void
    {
        try {
            $this->renditions->remove($class, $name);
        } catch (\Throwable $exception) {
            // Das neue Bild ist gespeichert; daran soll das Aufraeumen nichts aendern.
            $this->logger->error('Renditions of a replaced image could not be removed', [
                'class' => $class,
                'name' => $name,
                'exception' => $exception,
            ]);
        }
    }
}
