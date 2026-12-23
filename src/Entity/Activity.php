<?php declare(strict_types=1);

namespace App\Entity;

use App\Enum\ActivitySport;
use App\Repository\ActivityRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine aufgezeichnete Aktivität eines Nutzers — Radfahrt, Spaziergang, Lauf —, unabhängig
 * von einer Critical Mass.
 *
 * Bewusst eine eigene Tabelle und kein Track ohne Tour: Aktivitäten beginnen an der
 * Haustür und sind privat. Statistiken, API, Stadtseiten und der Datenexport lesen
 * Tracks; nichts davon kennt diese Tabelle, also kann dort auch nichts durchsickern.
 * Die Kennzahlen stehen fertig in der Zeile, damit Listen und Kalender ohne die
 * GPX-Datei auskommen.
 */
#[ORM\Entity(repositoryClass: ActivityRepository::class)]
#[ORM\Table(name: 'activity')]
#[ORM\UniqueConstraint(name: 'activity_user_file_unique', columns: ['user_id', 'filehash'])]
#[ORM\Index(name: 'activity_user_started_idx', columns: ['user_id', 'startedat'])]
class Activity
{
    public const string SOURCE_STRAVA_EXPORT = 'strava_export';
    public const string SOURCE_UPLOAD = 'upload';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false)]
    private User $user;

    /** Beginn der Aufzeichnung, UTC. */
    #[ORM\Column(type: 'datetime')]
    private \DateTime $startedAt;

    /** Zeitzone, in der der Tag der Aktivität zählt. */
    #[ORM\Column(type: 'string', length: 64)]
    private string $timezone = 'Europe/Berlin';

    #[ORM\Column(type: 'string', length: 32, enumType: ActivitySport::class)]
    private ActivitySport $sport = ActivitySport::OTHER;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $title = null;

    /** Kilometer */
    #[ORM\Column(type: 'float')]
    private float $distance = 0.0;

    #[ORM\Column(type: 'integer')]
    private int $elapsedSeconds = 0;

    #[ORM\Column(type: 'integer')]
    private int $movingSeconds = 0;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $elevationGain = null;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $averageSpeed = null;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $maxSpeed = null;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $averageHeartRate = null;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $maxHeartRate = null;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $averagePower = null;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $maxPower = null;

    /**
     * Beste Durchschnittsleistung (Watt) je Dauer (Sekunden); null ohne Leistungsmesser.
     *
     * @var array<int, int>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $powerCurve = null;

    /** Kodierte Polylinie, auf etwa 10 m ausgedünnt; null bei Aufzeichnungen ohne GPS. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $polyline = null;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $startLatitude = null;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $startLongitude = null;

    /** Pfad der gepackten Datei im Aktivitäten-Speicher: GPX, ohne GPS die Messwerte als JSON. */
    #[ORM\Column(type: 'string', length: 255)]
    private string $filename;

    /** SHA-1 der hochgeladenen Originaldatei; dieselbe Datei wird nur einmal angenommen. */
    #[ORM\Column(type: 'string', length: 40)]
    private string $fileHash;

    #[ORM\Column(type: 'string', length: 32)]
    private string $source = self::SOURCE_UPLOAD;

    /** Kennung in der Quelle, etwa die Aktivitätsnummer aus dem Strava-Export. */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    private ?string $externalId = null;

    #[ORM\Column(type: 'datetime')]
    private \DateTime $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTime('@' . time());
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

    public function getStartedAt(): \DateTime
    {
        return $this->startedAt;
    }

    public function setStartedAt(\DateTime $startedAt): self
    {
        $this->startedAt = $startedAt;

        return $this;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): self
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function getSport(): ActivitySport
    {
        return $this->sport;
    }

    public function setSport(ActivitySport $sport): self
    {
        $this->sport = $sport;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): self
    {
        $this->title = null !== $title ? mb_substr($title, 0, 255) : null;

        return $this;
    }

    public function getDisplayTitle(): string
    {
        return null !== $this->title && '' !== trim($this->title) ? $this->title : $this->sport->label();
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

    public function getElapsedSeconds(): int
    {
        return $this->elapsedSeconds;
    }

    public function setElapsedSeconds(int $elapsedSeconds): self
    {
        $this->elapsedSeconds = $elapsedSeconds;

        return $this;
    }

    public function getMovingSeconds(): int
    {
        return $this->movingSeconds;
    }

    public function setMovingSeconds(int $movingSeconds): self
    {
        $this->movingSeconds = $movingSeconds;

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

    public function getAverageSpeed(): ?float
    {
        return $this->averageSpeed;
    }

    public function setAverageSpeed(?float $averageSpeed): self
    {
        $this->averageSpeed = $averageSpeed;

        return $this;
    }

    public function getMaxSpeed(): ?float
    {
        return $this->maxSpeed;
    }

    public function setMaxSpeed(?float $maxSpeed): self
    {
        $this->maxSpeed = $maxSpeed;

        return $this;
    }

    public function getAverageHeartRate(): ?float
    {
        return $this->averageHeartRate;
    }

    public function setAverageHeartRate(?float $averageHeartRate): self
    {
        $this->averageHeartRate = $averageHeartRate;

        return $this;
    }

    public function getMaxHeartRate(): ?float
    {
        return $this->maxHeartRate;
    }

    public function setMaxHeartRate(?float $maxHeartRate): self
    {
        $this->maxHeartRate = $maxHeartRate;

        return $this;
    }

    public function getAveragePower(): ?float
    {
        return $this->averagePower;
    }

    public function setAveragePower(?float $averagePower): self
    {
        $this->averagePower = $averagePower;

        return $this;
    }

    public function getMaxPower(): ?float
    {
        return $this->maxPower;
    }

    public function setMaxPower(?float $maxPower): self
    {
        $this->maxPower = $maxPower;

        return $this;
    }

    /**
     * @return array<int, int>|null
     */
    public function getPowerCurve(): ?array
    {
        return $this->powerCurve;
    }

    /**
     * @param array<int, int>|null $powerCurve
     */
    public function setPowerCurve(?array $powerCurve): self
    {
        $this->powerCurve = $powerCurve;

        return $this;
    }

    public function getPolyline(): ?string
    {
        return $this->polyline;
    }

    public function setPolyline(?string $polyline): self
    {
        $this->polyline = $polyline;

        return $this;
    }

    public function getStartLatitude(): ?float
    {
        return $this->startLatitude;
    }

    public function getStartLongitude(): ?float
    {
        return $this->startLongitude;
    }

    public function setStart(?float $latitude, ?float $longitude): self
    {
        $this->startLatitude = $latitude;
        $this->startLongitude = $longitude;

        return $this;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function setFilename(string $filename): self
    {
        $this->filename = $filename;

        return $this;
    }

    public function getFileHash(): string
    {
        return $this->fileHash;
    }

    public function setFileHash(string $fileHash): self
    {
        $this->fileHash = $fileHash;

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

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): self
    {
        $this->externalId = $externalId;

        return $this;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->createdAt;
    }
}
