<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\RideRouteRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Der Routenverlauf einer Tour: öffentlich, sobald die Tour es ist.
 *
 * Eine eigene Kopie des Verlaufs und kein Verweis auf eine private Route — die darf
 * ihr Besitzer jederzeit löschen oder ändern, ohne dass sich die Tour ändert.
 *
 * Je Tour gilt die jüngste aktive Zeile. Ersetzen legt eine neue an und deaktiviert die
 * alte; Entfernen deaktiviert nur. Gelöscht wird eine Zeile nie, sie hält fest, wer den
 * Verlauf wann gesetzt und wer ihn wann abgelöst hat. Verlauf und Höhen selbst werden
 * geleert: sofort, wenn das Konto seinen eigenen ersetzt oder entfernt, sonst nach einer
 * Frist (RideRouteManager).
 *
 * Bewusst ohne Serialisierungsgruppen: Nichts davon steht in der API oder im MCP.
 */
#[ORM\Entity(repositoryClass: RideRouteRepository::class)]
#[ORM\Table(name: 'ride_route')]
#[ORM\Index(name: 'ride_route_ride_enabled_idx', columns: ['ride_id', 'enabled'])]
class RideRoute
{
    /**
     * So viele Punkte hat der Verlauf einer Tour höchstens: Er steht als Data-Attribut
     * in jeder Tourseite.
     */
    public const int MAX_POINTS = 5_000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Ride::class, inversedBy: 'rideRoutes')]
    #[ORM\JoinColumn(name: 'ride_id', referencedColumnName: 'id', nullable: false)]
    private Ride $ride;

    /** Wer den Verlauf gesetzt hat. Wird gespeichert, aber nirgends angezeigt. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    /** Der ganze Verlauf als kodierte Polylinie. */
    #[ORM\Column(type: 'text')]
    private string $polyline = '';

    /**
     * Höhe in Metern je Punkt der Polylinie; null, wenn der Verlauf keine Höhen kennt.
     *
     * @var list<float|null>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $elevations = null;

    /** Kilometer */
    #[ORM\Column(type: 'float')]
    private float $distance = 0.0;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $elevationGain = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $enabled = true;

    #[ORM\Column(type: 'datetime')]
    private \DateTime $createdAt;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTime $disabledAt = null;

    /** Wer den Verlauf ersetzt oder entfernt hat. Wird gespeichert, aber nirgends angezeigt. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'disabled_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $disabledBy = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime('@' . time());
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRide(): Ride
    {
        return $this->ride;
    }

    public function setRide(Ride $ride): self
    {
        $this->ride = $ride;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function getPolyline(): string
    {
        return $this->polyline;
    }

    public function setPolyline(string $polyline): self
    {
        $this->polyline = $polyline;

        return $this;
    }

    /**
     * @return list<float|null>|null
     */
    public function getElevations(): ?array
    {
        return $this->elevations;
    }

    /**
     * @param list<float|null>|null $elevations
     */
    public function setElevations(?array $elevations): self
    {
        $this->elevations = $elevations;

        return $this;
    }

    public function getDistance(): float
    {
        return $this->distance;
    }

    public function setDistance(float $distance): self
    {
        $this->distance = $distance;

        return $this;
    }

    public function getElevationGain(): ?float
    {
        return $this->elevationGain;
    }

    public function setElevationGain(?float $elevationGain): self
    {
        $this->elevationGain = $elevationGain;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->createdAt;
    }

    /**
     * @param User|null $user null, wenn kein Konto handelt (Zusammenführen doppelter Touren)
     */
    public function disable(?User $user): self
    {
        $this->enabled = false;
        $this->disabledAt = new \DateTime('@' . time());
        $this->disabledBy = $user;

        return $this;
    }

    /**
     * Leert den Verlauf; Tour, Konten, Zeitpunkte und Länge bleiben.
     */
    public function clearCourse(): self
    {
        $this->polyline = '';
        $this->elevations = null;

        return $this;
    }

    public function getDisabledAt(): ?\DateTime
    {
        return $this->disabledAt;
    }

    public function getDisabledBy(): ?User
    {
        return $this->disabledBy;
    }
}
