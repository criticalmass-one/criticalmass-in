<?php declare(strict_types=1);

namespace App\Entity;

use App\Criticalmass\Router\Attribute as Routing;
use App\EntityInterface\RouteableInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Jsor\Doctrine\PostGIS\Types\PostGISType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table(name: 'city_cycle')]
#[ORM\Index(fields: ['coordinates'], name: 'city_cycle_coordinates_gist', flags: ['spatial'])]
#[ORM\Entity(repositoryClass: 'App\Repository\CityCycleRepository')]
class CityCycle implements RouteableInterface
{
    const DAY_MONDAY = 1;
    const DAY_TUESDAY = 2;
    const DAY_WEDNESDAY = 3;
    const DAY_THURSDAY = 4;
    const DAY_FRIDAY = 5;
    const DAY_SATURDAY = 6;
    const DAY_SUNDAY = 0;

    const WEEK_FIRST = 1;
    const WEEK_SECOND = 2;
    const WEEK_THIRD = 3;
    const WEEK_FOURTH = 4;
    const WEEK_LAST = 0;

    /**
     * Gruppen fuer /api/cycles und die Zyklus-Tools: ride-list traegt Stadt und
     * Termin, cycle ergaenzt, was der ride-generator zum Berechnen braucht.
     * Ohne Gruppen ging die ganze Stadt samt Profilen und naechster Tour
     * hinaus (F3 der Sicherheitspruefung vom 21.12.2026).
     */
    public const array API_GROUPS = ['ride-list', 'cycle'];

    #[Routing\RouteParameter(name: 'id')]
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[Groups(['ride-list'])]
    protected ?int $id = null;

    #[Routing\RouteParameter(name: 'citySlug')]
    #[ORM\ManyToOne(targetEntity: 'City', inversedBy: 'cycles')]
    #[ORM\JoinColumn(name: 'city_id', referencedColumnName: 'id')]
    #[Groups(['ride-list'])]
    protected ?City $city = null;

    #[ORM\ManyToOne(targetEntity: 'User', inversedBy: 'cityCycles')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?User $user = null;

    #[ORM\OneToMany(targetEntity: 'Ride', mappedBy: 'cycle', cascade: ['persist', 'remove'])]
    #[Ignore]
    protected Collection $rides;

    #[Assert\Range(min: 0, max: 6)]
    #[ORM\Column(type: 'smallint', nullable: false)]
    #[Groups(['ride-list', 'api-write'])]
    protected ?int $dayOfWeek = null;

    #[Assert\Range(min: 0, max: 4)]
    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Groups(['ride-list', 'api-write'])]
    protected ?int $weekOfMonth = null;

    #[Assert\Type(type: '\DateTime')]
    #[ORM\Column(type: 'time', nullable: true)]
    #[Groups(['ride-list', 'api-write'])]
    protected ?\DateTime $time = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['ride-list', 'api-write'])]
    protected ?string $location = null;

    #[Assert\Range(min: -90, max: 90)]
    #[Assert\NotEqualTo(value: '0.0')]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['ride-list', 'api-write'])]
    protected ?float $latitude = null;

    #[Assert\Range(min: -180, max: 180)]
    #[Assert\NotEqualTo(value: '0.0')]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['ride-list', 'api-write'])]
    protected ?float $longitude = null;
    /**
     * Dieselbe Stelle noch einmal, diesmal als Geometrie.
     *
     * Gefuehrt wird sie aus latitude und longitude, nicht umgekehrt: Die beiden
     * Spalten haengen an der API-Ausgabe und an Abfragen, die erst mit #1141 auf
     * PostGIS umgestellt werden. Der Gewinn liegt schon jetzt beim raeumlichen
     * Index.
     */
    #[ORM\Column(type: PostGISType::GEOMETRY, nullable: true, options: ['geometry_type' => 'POINT', 'srid' => 4326])]
    #[Ignore]
    protected ?string $coordinates = null;


    #[ORM\Column(type: 'datetime', nullable: false)]
    #[Groups(['ride-list'])]
    protected \DateTime $createdAt;

    // Die Gruppe 'cycle' ergaenzt ride-list um das, was der ride-generator
    // aus /api/cycles liest (Rechenregel, Sondertage, Zeitstempel).
    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['cycle'])]
    protected ?\DateTime $updatedAt = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['cycle'])]
    protected ?\DateTime $disabledAt = null;

    /**
     * Von der Administration beendet. Das nimmt nur die Administration zurueck.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Ignore]
    protected bool $disabledByModeration = false;

    #[ORM\Column(type: 'date', nullable: true)]
    #[Groups(['ride-list', 'api-write'])]
    protected ?\DateTime $validFrom = null;

    #[ORM\Column(type: 'date', nullable: true)]
    #[Groups(['ride-list', 'api-write'])]
    protected ?\DateTime $validUntil = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['cycle'])]
    private ?string $rideCalculatorFqcn = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['ride-list', 'api-write'])]
    private ?string $description = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['cycle'])]
    private ?string $specialDayOfWeek = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['cycle'])]
    private ?string $specialWeekOfMonth = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
        $this->rides = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setCity(City $city): CityCycle
    {
        $this->city = $city;

        return $this;
    }

    public function getCity(): City
    {
        return $this->city;
    }

    public function setUser(?User $user): CityCycle
    {
        $this->user = $user;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setLatitude(?float $latitude = null): CityCycle
    {
        $this->latitude = $latitude;
        $this->punktNachfuehren();

        return $this;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLongitude(?float $longitude = null): CityCycle
    {
        $this->longitude = $longitude;
        $this->punktNachfuehren();

        return $this;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function getCoordinates(): ?string
    {
        return $this->coordinates;
    }

    /**
     * Haelt die Geometrie an den beiden Fliesskommaspalten nach.
     *
     * In WKT steht die Laenge vor der Breite — anders herum als in jeder
     * Beschriftung dieser Anwendung, und eine beliebte Fehlerquelle.
     *
     * Null und exakt 0 gelten als "keine Angabe": Der Punkt 0,0 liegt im Golf
     * von Guinea, und der Bestand nutzt ihn seit jeher als Platzhalter.
     */
    private function punktNachfuehren(): void
    {
        if (null === $this->latitude || null === $this->longitude
            || 0.0 === $this->latitude || 0.0 === $this->longitude) {
            $this->coordinates = null;

            return;
        }

        $this->coordinates = sprintf('SRID=4326;POINT(%.8F %.8F)', $this->longitude, $this->latitude);
    }

    public function setDayOfWeek(int $dayOfWeek): CityCycle
    {
        $this->dayOfWeek = $dayOfWeek;

        return $this;
    }

    public function getDayOfWeek(): ?int
    {
        return $this->dayOfWeek;
    }

    public function setWeekOfMonth(int $weekOfMonth): CityCycle
    {
        $this->weekOfMonth = $weekOfMonth;

        return $this;
    }

    public function getWeekOfMonth(): ?int
    {
        return $this->weekOfMonth;
    }

    public function setTime(?\DateTime $time = null): CityCycle
    {
        $this->time = $time;

        return $this;
    }

    public function getTime(): ?\DateTime
    {
        return $this->time;
    }

    public function setLocation(?string $location = null): CityCycle
    {
        $this->location = $location;

        return $this;
    }

    public function getLocation(): ?string
    {
        return $this->location;
    }

    public function setCreatedAt(\DateTime $createdAt): CityCycle
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->createdAt;
    }

    public function setUpdatedAt(?\DateTime $updatedAt = null): CityCycle
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTime
    {
        return $this->updatedAt;
    }

    public function setDisabledAt(?\DateTime $disabledAt = null): CityCycle
    {
        $this->disabledAt = $disabledAt;

        return $this;
    }

    /**
     * Beendet den Zyklus. Er bleibt stehen, weil Touren auf ihn verweisen.
     */
    public function retire(): CityCycle
    {
        $this->validFrom ??= $this->createdAt;
        $this->validUntil ??= new \DateTime();
        $this->disabledAt = new \DateTime();

        return $this;
    }

    #[Ignore]
    public function isDisabledByModeration(): bool
    {
        return $this->disabledByModeration;
    }

    public function setDisabledByModeration(bool $disabledByModeration): CityCycle
    {
        $this->disabledByModeration = $disabledByModeration;

        return $this;
    }

    /**
     * Beendet und nur noch von der Administration zu aendern. Liegt ein von ihr
     * gesetztes Enddatum noch vor uns, ist bis dahin nur das Datum selbst fest.
     */
    #[Ignore]
    public function isEndedByModeration(): bool
    {
        $ended = null !== $this->disabledAt
            || (null !== $this->validUntil && $this->validUntil->format('Y-m-d') <= date('Y-m-d', time()));

        return $this->disabledByModeration && $ended;
    }

    #[Ignore]
    public function hasSameEndAs(?\DateTime $validUntil): bool
    {
        return $this->validUntil?->format('Y-m-d') === $validUntil?->format('Y-m-d');
    }

    /**
     * Nach einer Aenderung durch die Administration: Setzt sie ein Enddatum, auch
     * ein kuenftiges, haelt das Kennzeichen das fest. Nimmt sie es heraus, faellt
     * es weg. Ohne Aenderung am Enddatum bleibt es, wie es ist.
     */
    public function recordModeration(?\DateTime $previousValidUntil): CityCycle
    {
        if ($this->hasSameEndAs($previousValidUntil)) {
            return $this;
        }

        if (null !== $this->validUntil) {
            $this->disabledByModeration = true;
        } elseif (null === $this->disabledAt) {
            $this->disabledByModeration = false;
        }

        return $this;
    }

    public function getDisabledAt(): ?\DateTime
    {
        return $this->disabledAt;
    }

    public function setValidFrom(?\DateTime $validFrom = null): CityCycle
    {
        $this->validFrom = $validFrom;

        return $this;
    }

    public function getValidFrom(): ?\DateTime
    {
        return $this->validFrom;
    }

    public function setValidUntil(?\DateTime $validUntil = null): CityCycle
    {
        $this->validUntil = $validUntil;

        return $this;
    }

    public function getValidUntil(): ?\DateTime
    {
        return $this->validUntil;
    }

    public function hasRange(): bool
    {
        return ($this->validFrom && $this->validUntil);
    }

    public function addRide(Ride $ride): CityCycle
    {
        $this->rides->add($ride);

        return $this;
    }

    public function setRides(Collection $rides): CityCycle
    {
        $this->rides = $rides;

        return $this;
    }

    public function getRides(): Collection
    {
        return $this->rides;
    }

    public function removeRide(Ride $ride): CityCycle
    {
        $this->rides->removeElement($ride);

        return $this;
    }

    public function getRideCalculatorFqcn(): ?string
    {
        return $this->rideCalculatorFqcn;
    }

    public function setRideCalculatorFqcn(?string $rideCalculatorFqcn): self
    {
        $this->rideCalculatorFqcn = $rideCalculatorFqcn;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function hasSpecialCalculator(): bool
    {
        return $this->rideCalculatorFqcn !== null;
    }

    public function getSpecialDayOfWeek(): ?string
    {
        return $this->specialDayOfWeek;
    }

    public function setSpecialDayOfWeek(?string $specialDayOfWeek): self
    {
        $this->specialDayOfWeek = $specialDayOfWeek;

        return $this;
    }

    public function getSpecialWeekOfMonth(): ?string
    {
        return $this->specialWeekOfMonth;
    }

    public function setSpecialWeekOfMonth(?string $specialWeekOfMonth): self
    {
        $this->specialWeekOfMonth = $specialWeekOfMonth;

        return $this;
    }
}
