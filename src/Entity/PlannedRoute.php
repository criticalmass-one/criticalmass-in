<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\PlannedRouteRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine geplante Route eines Nutzers: ein Verlauf zum Nachfahren, ohne Zeit.
 *
 * Privat wie eine Aktivität und aus demselben Grund eine eigene Tabelle — Routen beginnen
 * oft an der Haustür. Nichts, was Tracks, Touren oder die API liest, kennt sie; eine Tour
 * bekommt später eine Kopie des Verlaufs, keinen Verweis hierher.
 *
 * Der ganze Verlauf steht als kodierte Polylinie in der Zeile, die Höhen daneben als Liste
 * mit einem Wert je Punkt. Eine Datei gibt es nicht.
 */
#[ORM\Entity(repositoryClass: PlannedRouteRepository::class)]
#[ORM\Table(name: 'planned_route')]
#[ORM\Index(name: 'planned_route_user_updated_idx', columns: ['user_id', 'updatedat'])]
class PlannedRoute
{
    public const string SOURCE_IMPORT = 'import';
    public const string SOURCE_EDITOR = 'editor';

    /** So viele Punkte hat ein gespeicherter Verlauf höchstens. */
    public const int MAX_POINTS = 20_000;

    public const int MAX_TITLE_LENGTH = 255;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(type: 'string', length: self::MAX_TITLE_LENGTH)]
    private string $title = '';

    /** Routing-Profil, mit dem die Abschnitte gerechnet wurden; null bei importierten Routen. */
    #[ORM\Column(type: 'string', length: 32, nullable: true)]
    private ?string $profile = null;

    /**
     * Streckenführung, mit der die Abschnitte gerechnet wurden (RoutingPreference); null bei
     * Routen ohne gerechnete Abschnitte und bei allen, die älter sind als die Auswahl.
     */
    #[ORM\Column(type: 'string', length: 16, nullable: true)]
    private ?string $preference = null;

    /** Der ganze Verlauf als kodierte Polylinie. */
    #[ORM\Column(type: 'text')]
    private string $polyline = '';

    /**
     * Höhe in Metern je Punkt der Polylinie; null, wenn die Route keine Höhen kennt.
     *
     * @var list<float|null>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $elevations = null;

    /**
     * Stützpunkte des Editors, je mit Index in der Polylinie; null heißt „nie im Editor geöffnet“.
     *
     * `mode` beschreibt den Abschnitt, der an diesem Stützpunkt ankommt (`routed`,
     * `straight` oder `imported`, siehe PlannedRouteEditor); am ersten Stützpunkt bedeutet
     * er nichts. Ein Abschnitt `routed` ist noch nicht gerechnet, wenn er nur zwei Punkte
     * hat oder sein Stützpunkt `pending: true` trägt (alter Verlauf nach einem Profilwechsel).
     *
     * @var list<array{lat: float, lon: float, i: int, mode: string, pending?: true}>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $waypoints = null;

    /** Kilometer */
    #[ORM\Column(type: 'float')]
    private float $distance = 0.0;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $elevationGain = null;

    #[ORM\Column(type: 'string', length: 16)]
    private string $source = self::SOURCE_IMPORT;

    #[ORM\Column(type: 'datetime')]
    private \DateTime $createdAt;

    #[ORM\Column(type: 'datetime')]
    private \DateTime $updatedAt;

    public function __construct()
    {
        $this->createdAt = new \DateTime('@' . time());
        $this->updatedAt = new \DateTime('@' . time());
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function setUser(User $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = self::cleanTitle($title);

        return $this;
    }

    /**
     * Der Titel einer Route, die im Editor entsteht: Dort gibt es kein Titelfeld. Der Tag
     * zählt in Berliner Zeit, wie in der Liste der Routen.
     */
    public static function defaultTitle(\DateTimeInterface $at): string
    {
        $day = \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('Europe/Berlin'));

        return 'Route vom ' . $day->format('d.m.Y');
    }

    /**
     * Titel kommen aus Formularen, aus `<name>` einer Datei oder aus einem Dateinamen:
     * ohne Steuerzeichen (PostgreSQL nimmt kein NUL), gültiges UTF-8, höchstens eine Zeile.
     */
    public static function cleanTitle(string $title): string
    {
        $title = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($title, 'UTF-8'));

        return trim(mb_substr(trim($title), 0, self::MAX_TITLE_LENGTH));
    }

    public function getProfile(): ?string
    {
        return $this->profile;
    }

    public function setProfile(?string $profile): self
    {
        $this->profile = $profile;

        return $this;
    }

    public function getPreference(): ?string
    {
        return $this->preference;
    }

    public function setPreference(?string $preference): self
    {
        $this->preference = $preference;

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

    /**
     * @return list<array{lat: float, lon: float, i: int, mode: string, pending?: true}>|null
     */
    public function getWaypoints(): ?array
    {
        return $this->waypoints;
    }

    /**
     * @param list<array{lat: float, lon: float, i: int, mode: string, pending?: true}>|null $waypoints
     */
    public function setWaypoints(?array $waypoints): self
    {
        $this->waypoints = $waypoints;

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

    public function getSource(): string
    {
        return $this->source;
    }

    public function setSource(string $source): self
    {
        $this->source = $source;

        return $this;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTime
    {
        return $this->updatedAt;
    }

    public function touch(): self
    {
        $this->updatedAt = new \DateTime('@' . time());

        return $this;
    }
}
