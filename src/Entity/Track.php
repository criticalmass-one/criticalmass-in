<?php declare(strict_types=1);

namespace App\Entity;

use App\Criticalmass\Geo\Entity\Track as GeoTrack;
use App\Criticalmass\Geo\EntityInterface\TrackInterface;
use App\Criticalmass\Router\Attribute as Routing;
use App\Criticalmass\UploadableDataHandler\UploadableEntity;
use App\Criticalmass\UploadFaker\FakeUploadable;
use App\EntityInterface\RouteableInterface;
use MalteHuebner\OrderedEntitiesBundle\OrderedEntityInterface;
use MalteHuebner\OrderedEntitiesBundle\Attribute as OE;
use App\Entity\Trait\RemovableContentTrait;
use App\Enum\PolylineResolution;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Jsor\Doctrine\PostGIS\Types\PostGISType;
use MalteHuebner\DataQueryBundle\Attribute\EntityAttribute as DataQuery;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use App\Validator\Constraint\ValidTrackFile;
use Symfony\Component\Validator\Constraints as Assert;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

#[Vich\Uploadable]
#[Routing\DefaultRoute(name: 'caldera_criticalmass_track_view')]
#[ORM\Table(name: 'track')]
#[ORM\Index(fields: ['lineString'], name: 'track_linestring_gist', flags: ['spatial'])]
#[ORM\Entity(repositoryClass: 'App\Repository\TrackRepository')]
#[ORM\Index(fields: ['creationDateTime'], name: 'track_creation_date_time_index')]
class Track extends GeoTrack implements RouteableInterface, TrackInterface, UploadableEntity, FakeUploadable, OrderedEntityInterface
{
    use RemovableContentTrait;

    /** Prüft beim Hochladen zusätzlich den Inhalt der Datei (ValidTrackFile). */
    public const string VALIDATION_GROUP_UPLOAD = 'track_upload';

    const TRACK_SOURCE_GPX = 'TRACK_SOURCE_GPX';
    const TRACK_SOURCE_FIT = 'TRACK_SOURCE_FIT';
    const TRACK_SOURCE_STRAVA = 'TRACK_SOURCE_STRAVA';
    const TRACK_SOURCE_RUNTASTIC = 'TRACK_SOURCE_RUNTASTIC';
    const TRACK_SOURCE_GLYMPSE = 'TRACK_SOURCE_GLYMPSE';
    const TRACK_SOURCE_CRITICALMAPS = 'TRACK_SOURCE_CRITICALMAPS';
    const TRACK_SOURCE_UNKNOWN = 'TRACK_SOURCE_UNKNOWN';

    #[DataQuery\Sortable]
    #[Routing\RouteParameter(name: 'id')]
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[Groups(['timelapse', 'api-public'])]
    protected ?int $id = null;

    /**
     * Frueher eine Kopie des Benutzernamens beim Hochladen. Wird nicht mehr
     * geschrieben und nicht mehr gelesen, der Name kommt vom Konto. Den Bestand
     * leert `criticalmass:track:clear-usernames`; danach kann die Spalte fallen.
     *
     * @deprecated
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    protected ?string $username = null;

    #[OE\Identical]
    #[ORM\ManyToOne(targetEntity: 'Ride', inversedBy: 'tracks')]
    #[ORM\JoinColumn(name: 'ride_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Ride $ride = null;

    #[ORM\ManyToOne(targetEntity: 'User', inversedBy: 'tracks')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[Groups(['timelapse', 'api-private'])]
    protected ?User $user = null;

    #[ORM\OneToOne(targetEntity: 'RideEstimate', mappedBy: 'track', cascade: ['all'], orphanRemoval: true)]
    #[Ignore]
    protected ?RideEstimate $rideEstimate = null;

    #[OE\Order(direction: 'DESC')]
    #[DataQuery\Sortable]
    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['timelapse', 'api-public'])]
    protected ?\DateTime $creationDateTime = null;

    #[DataQuery\Sortable]
    #[DataQuery\DateTimeQueryable(format: 'strict_date', pattern: 'Y-m-d')]
    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['timelapse', 'api-public'])]
    protected ?\DateTime $startDateTime = null;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['timelapse', 'api-public'])]
    protected ?\DateTime $endDateTime = null;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['timelapse', 'api-public'])]
    protected ?float $distance = null;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['timelapse', 'api-public'])]
    protected ?int $points = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['timelapse', 'api-public'])]
    protected ?int $startPoint = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['timelapse', 'api-public'])]
    protected ?int $endPoint = null;


    #[OE\Boolean(value: true)]
    #[DataQuery\DefaultBooleanValue(value: true)]
    #[ORM\Column(type: 'boolean', nullable: true)]
    #[Ignore]
    protected ?bool $enabled = true;

    #[DataQuery\DefaultBooleanValue(value: false)]
    #[ORM\Column(type: 'boolean', nullable: true)]
    #[Ignore]
    protected ?bool $deleted = false;

    /**
     * @deprecated
     */
    #[ORM\Column(type: 'text', nullable: true)]
    #[Ignore]
    protected ?string $latLngList = null;

    /**
     * Der gefahrene Weg als Geometrie.
     *
     * Bisher lag die Strecke nur in drei vorberechneten Aufloesungen als
     * kodierte Polylinie vor (TrackPolyline) — gut zum Zeichnen, aber fuer die
     * Datenbank eine Zeichenkette ohne Bedeutung. Als LineString laesst sich
     * damit rechnen: ST_Length fuer die Laenge, ST_DWithin fuer "welche Touren
     * fuehren hier vorbei", ST_Simplify fuer eine Aufloesung, die es noch
     * nicht gibt.
     *
     * Gefuellt wird sie aus der GPX-Datei, nicht aus den Polylinien: Die Datei
     * ist die verlustfreie Quelle, das Polylinienformat rundet auf fuenf
     * Nachkommastellen. Die Polylinien bleiben vorerst unangetastet — Frontend
     * und API haengen an ihnen.
     */
    #[ORM\Column(type: PostGISType::GEOMETRY, nullable: true, options: ['geometry_type' => 'LINESTRING', 'srid' => 4326])]
    #[Ignore]
    protected ?string $lineString = null;

    /** @var Collection<int, TrackPolyline> */
    #[ORM\OneToMany(targetEntity: TrackPolyline::class, mappedBy: 'track', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[Groups(['timelapse', 'api-public'])]
    private Collection $trackPolylines;

    #[Vich\UploadableField(mapping: 'track_file', fileNameProperty: 'trackFilename', size: 'trackSize', mimeType: 'trackMimeType')]
    // Ohne MIME-Liste: finfo kennt FIT nicht, sie müsste jede Binärdatei erlauben (application/octet-stream).
    // Was eine Track-Datei ist, entscheidet ValidTrackFile am Inhalt.
    #[Assert\File(maxSize: '20M')]
    #[ValidTrackFile(groups: [self::VALIDATION_GROUP_UPLOAD])]
    #[Ignore]
    protected ?File $trackFile = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $trackFilename = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Ignore]
    protected ?int $trackSize = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $trackMimeType = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Ignore]
    protected ?\DateTime $updatedAt = null;

    /**
     * $source must be nullable du to legacy tracks without source attribution
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $source = self::TRACK_SOURCE_UNKNOWN;

    #[ORM\Column(type: 'bigint', nullable: true)]
    #[Ignore]
    protected ?int $stravaActitityId = null;

    #[ORM\Column(type: 'boolean')]
    #[Ignore]
    private bool $reviewed = false;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $app = null;

    public function __construct()
    {
        $this->trackPolylines = new ArrayCollection();

        parent::__construct();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    #[Groups(['timelapse', 'api-private'])]
    public function getUsername(): ?string
    {
        return $this->user?->getUsername();
    }

    public function setRide(?Ride $ride = null): Track
    {
        $this->ride = $ride;

        return $this;
    }

    public function getRide(): ?Ride
    {
        return $this->ride;
    }

    public function setUser(?User $user = null): Track
    {
        $this->user = $user;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }


    public function getEnabled(): bool
    {
        return $this->enabled ?? true;
    }

    public function setEnabled(bool $enabled): Track
    {
        $this->noteActivation($enabled);
        $this->enabled = $enabled;

        return $this;
    }

    public function getDeleted(): bool
    {
        return $this->deleted ?? false;
    }

    public function setDeleted(bool $deleted): Track
    {
        $this->noteDeletion($deleted);
        $this->deleted = $deleted;

        return $this;
    }

    public function setRideEstimate(?RideEstimate $rideEstimate = null): Track
    {
        $this->rideEstimate = $rideEstimate;

        return $this;
    }

    public function getRideEstimate(): ?RideEstimate
    {
        return $this->rideEstimate;
    }

    public function setLatLngList(string $latLngList): Track
    {
        $this->latLngList = $latLngList;

        return $this;
    }

    public function getLatLngList(): string
    {
        return $this->latLngList;
    }

    /** @return Collection<int, TrackPolyline> */
    public function getTrackPolylines(): Collection
    {
        return $this->trackPolylines;
    }

    public function addTrackPolyline(TrackPolyline $trackPolyline): static
    {
        if (!$this->trackPolylines->contains($trackPolyline)) {
            $this->trackPolylines->add($trackPolyline);
            $trackPolyline->setTrack($this);
        }

        return $this;
    }

    public function removeTrackPolyline(TrackPolyline $trackPolyline): static
    {
        $this->trackPolylines->removeElement($trackPolyline);

        return $this;
    }

    public function getPolylineByResolution(PolylineResolution $resolution): ?TrackPolyline
    {
        foreach ($this->trackPolylines as $trackPolyline) {
            if ($trackPolyline->getResolution() === $resolution) {
                return $trackPolyline;
            }
        }

        return null;
    }

    public function getPolylineString(PolylineResolution $resolution): ?string
    {
        return $this->getPolylineByResolution($resolution)?->getPolyline();
    }

    /**
     * Anfang und Ende wie gespeichert; die Getter der Elternklasse vertragen kein null.
     *
     * @return array{?int, ?int}
     */
    #[Ignore]
    public function getStoredRange(): array
    {
        return [$this->startPoint, $this->endPoint];
    }

    /**
     * Vergisst Datei und Streckenverlauf, nachdem die Datei geloescht wurde. Die Zeile
     * bleibt als geloescht stehen.
     */
    public function clearRecording(): Track
    {
        $this->setDeleted(true);
        $this->trackFilename = null;
        $this->trackSize = null;
        $this->trackMimeType = null;
        $this->latLngList = null;
        $this->lineString = null;
        $this->startPoint = null;
        $this->endPoint = null;
        $this->trackPolylines->clear();
        $this->purgedAt = self::now();

        return $this;
    }

    #[Groups(['track-color'])]
    #[SerializedName('colorRed')]
    public function getColorRed(): ?int
    {
        if ($this->getUser()) {
            return $this->getUser()->getColorRed();
        }

        return null;
    }

    #[Groups(['track-color'])]
    #[SerializedName('colorGreen')]
    public function getColorGreen(): ?int
    {
        if ($this->getUser()) {
            return $this->getUser()->getColorGreen();
        }

        return null;
    }

    #[Groups(['track-color'])]
    #[SerializedName('colorBlue')]
    public function getColorBlue(): ?int
    {
        if ($this->getUser()) {
            return $this->getUser()->getColorBlue();
        }

        return null;
    }

    public function __toString(): string
    {
        $result = $this->getUsername() . '(';

        if ($this->getCreationDateTime()) {
            $result .= $this->getCreationDateTime()->format('Y-m-d');
        }

        if ($this->getRide()) {
            $result .= ', ' . $this->getRide()->getCity()->getCity();
        }

        $result .= ')';

        return $result;
    }

    public function getTrackSize(): ?int
    {
        return $this->trackSize;
    }

    public function setTrackSize(?int $trackSize = null): Track
    {
        $this->trackSize = $trackSize;

        return $this;
    }

    public function getTrackMimeType(): ?string
    {
        return $this->trackMimeType;
    }

    public function setTrackMimeType(?string $trackMimeType = null): Track
    {
        $this->trackMimeType = $trackMimeType;

        return $this;
    }

    /** @deprecated  */
    public function getDurationInterval(): ?\DateInterval
    {
        if ($this->startDateTime && $this->endDateTime) {
            return $this->getEndDateTime()->diff($this->getStartDateTime());
        }

        return null;
    }

    public function getDurationInSeconds(): int
    {
        if ($this->startDateTime && $this->endDateTime) {
            return $this->getEndDateTime()->getTimestamp() - $this->getStartDateTime()->getTimestamp();
        }

        return 0;
    }

    public function getStartTime(): \DateTime
    {
        return $this->startDateTime;
    }

    public function setStartTime(\DateTime $time): Track
    {
        $this->startDateTime = new \DateTime($this->startDateTime->format('Y-m-d') . ' ' . $time->format('H:i:s'));

        return $this;
    }

    public function getStartDate(): \DateTime
    {
        return $this->startDateTime;
    }

    public function setStartDate(\DateTime $date): Track
    {
        $newDate = new \DateTime($this->startDateTime->format('Y-m-d') . ' 00:00:00');

        $this->startDateTime = $newDate->add($newDate->diff($date));

        return $this;
    }

    public function setSource(string $source): Track
    {
        $this->source = $source;

        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setStravaActivityId(int $stravaActivityId): Track
    {
        $this->stravaActitityId = $stravaActivityId;

        return $this;
    }

    #[Ignore]
    public function getStravaActivityId(): ?int
    {
        return (int)$this->stravaActitityId;
    }


    public function isReviewed(): bool
    {
        return $this->reviewed;
    }

    public function setReviewed(bool $reviewed): self
    {
        $this->reviewed = $reviewed;

        return $this;
    }

    public function getApp(): ?string
    {
        return $this->app;
    }

    public function setApp(?string $app): static
    {
        $this->app = $app;

        return $this;
    }

    public function getLineString(): ?string
    {
        return $this->lineString;
    }

    /**
     * Erwartet WKT mit SRID, also `SRID=4326;LINESTRING(laenge breite, …)`.
     * In WKT steht die Laenge vor der Breite — anders herum als in jeder
     * Beschriftung dieser Anwendung.
     */
    public function setLineString(?string $lineString = null): Track
    {
        $this->lineString = $lineString;

        return $this;
    }
}
