<?php declare(strict_types=1);

namespace App\EventListener;

use App\Criticalmass\StaticMap\StaticMapUrlGenerator;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Enum\PolylineResolution;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Entfernt das Kartenbild eines Tracks bei maps.jetzt, sobald der Track
 * ausgeblendet, geloescht oder beschnitten wird.
 *
 * Wie der PhotoVisibilityListener an Doctrine gehaengt, damit jeder Weg (Seite,
 * API, MCP, Konsole) erfasst ist. Vorgemerkt wird im selben Vorgang in der
 * Datenbank, die Anfragen laufen erst nach dem Senden der Antwort; was scheitert, holt
 * criticalmass:tracks:remove-withdrawn-map-images nach. Wird ein Bild doch noch gebraucht, etwa weil ein anderer Track
 * dieselbe Strecke zeigt, erzeugt es nach Ablauf der Sperre im
 * StaticMapUrlGenerator die naechste Ansicht neu. Wird der Track wieder
 * eingeblendet, faellt die Sperre sofort.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsEventListener(event: KernelEvents::TERMINATE, method: 'removeImages', priority: -256)]
#[AsEventListener(event: ConsoleEvents::TERMINATE, method: 'removeImages')]
class TrackMapImageListener
{
    public const float BUDGET_SECONDS = 60.0;

    /** @var array<string, array{string, ?string}> Polylinie und Farbe */
    private array $pending = [];

    /** @var array<string, array{string, ?string}> wieder sichtbare Strecken */
    private array $restored = [];

    private bool $withdrawn = false;

    /**
     * @param \Closure(): StaticMapUrlGenerator $staticMapUrlGenerator erst bei Bedarf: kernel.terminate laeuft bei jeder Anfrage
     */
    public function __construct(
        #[AutowireServiceClosure(StaticMapUrlGenerator::class)]
        private readonly \Closure $staticMapUrlGenerator,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        // Reste eines gescheiterten Flush
        $this->pending = $this->restored = [];
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Track && (!$entity->getEnabled() || $entity->getDeleted())) {
                $this->collect($entity, $unitOfWork);
            } elseif ($entity instanceof Track) {
                $this->allowAgain($entity, $unitOfWork);
            }

            // Das Bild zeigt die grobe Aufloesung (RideTrackCollector).
            if ($entity instanceof TrackPolyline
                && PolylineResolution::COARSE === $entity->getResolution()
                && null !== $entity->getTrack()
                && isset($unitOfWork->getEntityChangeSet($entity)['polyline'])
            ) {
                $this->collect($entity->getTrack(), $unitOfWork);
            }
        }

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Track) {
                $this->collect($entity, $unitOfWork);
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        [$pending, $this->pending] = [$this->pending, []];
        [$restored, $this->restored] = [$this->restored, []];

        foreach ($restored as [$polyline, $color]) {
            ($this->staticMapUrlGenerator)()->allowPolyline($polyline, $color);
        }

        foreach ($pending as [$polyline, $color]) {
            ($this->staticMapUrlGenerator)()->withdrawPolyline($polyline, $color);
            $this->withdrawn = true;
        }
    }

    public function removeImages(): void
    {
        if (!$this->withdrawn) {
            return;
        }

        $this->withdrawn = false;

        // Nur verlaengern, nie einfuehren: Auf der Kommandozeile gibt es keine Grenze.
        if (0 < (int) ini_get('max_execution_time')) {
            set_time_limit((int) ceil(self::BUDGET_SECONDS) + 30);
        }

        ($this->staticMapUrlGenerator)()->removeWithdrawn('cli' === \PHP_SAPI ? INF : microtime(true) + self::BUDGET_SECONDS);
    }

    /**
     * Merkt die Strecke vor, wie sie vor diesem Flush in der Timeline stand. War
     * der Track dort nicht zu sehen, gibt es kein Bild.
     */
    private function collect(Track $track, UnitOfWork $unitOfWork): void
    {
        $changeSet = $unitOfWork->getEntityChangeSet($track);
        $wasEnabled = isset($changeSet['enabled']) ? $changeSet['enabled'][0] : $track->getEnabled();
        $wasDeleted = isset($changeSet['deleted']) ? $changeSet['deleted'][0] : $track->getDeleted();
        $polyline = $track->getPolylineByResolution(PolylineResolution::COARSE);

        if (!$wasEnabled || $wasDeleted || null === $polyline) {
            return;
        }

        $data = $unitOfWork->getEntityChangeSet($polyline)['polyline'][0] ?? $polyline->getPolyline();

        if (null === $data || '' === $data) {
            return;
        }

        // Ohne Konto zeigt die Timeline die Vorgabefarbe.
        $color = $track->getUser()?->getColor();

        $this->pending[md5($data . $color)] = [$data, $color];
        unset($this->restored[md5($data . $color)]);
    }

    private function allowAgain(Track $track, UnitOfWork $unitOfWork): void
    {
        $changeSet = $unitOfWork->getEntityChangeSet($track);

        if (!isset($changeSet['enabled']) && !isset($changeSet['deleted'])) {
            return;
        }

        $data = $track->getPolylineString(PolylineResolution::COARSE);

        if (null === $data || '' === $data) {
            return;
        }

        $color = $track->getUser()?->getColor();

        $this->restored[md5($data . $color)] = [$data, $color];
    }
}
