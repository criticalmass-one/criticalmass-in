<?php declare(strict_types=1);

namespace App\Entity;

use App\Criticalmass\Visibility\ContentPlace;
use App\Criticalmass\TextParser\TextLength;
use App\Validator\Constraint\SafeImage;
use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\Geo\Coord\CoordInterface;
use App\Criticalmass\Router\Attribute as Routing;
use App\EntityInterface\AuditableInterface;
use App\EntityInterface\CoordinateInterface;
use App\EntityInterface\ParticipateableInterface;
use App\EntityInterface\PhotoInterface;
use App\EntityInterface\PostableInterface;
use App\EntityInterface\RouteableInterface;
use App\EntityInterface\SocialNetworkProfileAble;
use MalteHuebner\OrderedEntitiesBundle\Attribute as OE;
use MalteHuebner\OrderedEntitiesBundle\OrderedEntityInterface;
use App\Enum\RideDisabledReasonEnum;
use App\Enum\RideTypeEnum;
use App\Validator\Constraint as CriticalAssert;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Jsor\Doctrine\PostGIS\Types\PostGISType;
use MalteHuebner\DataQueryBundle\Attribute\EntityAttribute as DataQuery;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

#[CriticalAssert\SingleRideForDay]
#[CriticalAssert\UniqueRideSlug]
#[Vich\Uploadable]
#[Routing\DefaultRoute(name: 'caldera_criticalmass_ride_show')]
#[ORM\Table(name: 'ride')]
#[ORM\Entity(repositoryClass: 'App\Repository\RideRepository')]
#[ORM\Index(fields: ['dateTime'], name: 'ride_date_time_index')]
#[ORM\Index(fields: ['createdAt'], name: 'ride_created_at_index')]
#[ORM\Index(fields: ['updatedAt'], name: 'ride_updated_at_index')]
#[ORM\Index(fields: ['coordinates'], name: 'ride_coordinates_gist', flags: ['spatial'])]
class Ride implements ParticipateableInterface, PhotoInterface, RouteableInterface, AuditableInterface, PostableInterface, SocialNetworkProfileAble, OrderedEntityInterface, CoordinateInterface
{
    /** Rahmen fuer das Datum einer Tour; die erste Critical Mass fuhr 1992. */
    public const string EARLIEST_DATE_TIME = '1990-01-01';
    public const string LATEST_DATE_TIME = '+10 years';

    /** Obergrenzen fuer geschaetzte Strecke (Kilometer) und Dauer (Stunden), weit ueber jeder Tour. */
    public const float MAX_ESTIMATED_DISTANCE = 1000.0;
    public const float MAX_ESTIMATED_DURATION = 240.0;

    /**
     * Prueft Strecke und Dauer. Nur wer sie setzt (API, MCP), braucht die Gruppe: In den
     * Formularen kommen beide nicht vor, dort hielte ein gespeicherter Wert jede Aenderung auf.
     */
    public const string ESTIMATE_VALIDATION_GROUP = 'ride-estimates';

    /** Beim Absagen zaehlt nur der Grund: Auch eine Tour ohne Datum laesst sich absagen. */
    public const string DISABLE_VALIDATION_GROUP = 'ride-disable';

    /**
     * Die Felder, die Karten-Apps aus /api/ride lesen; mehr gibt es dort bei
     * eingeschalteter Lesesperre ohne Token nicht. Die Apps sind im Umlauf:
     * nichts entfernen oder umbenennen.
     */
    public const string PUBLIC_LIST_GROUP = 'public-ride-list';

    /** Dazu mit `extended` die Stadt. */
    public const string PUBLIC_EXTENDED_LIST_GROUP = 'public-extended-ride-list';

    /** So lange nach dem Beginn laesst sich eine Teilnahme noch nachtragen. */
    public const int PARTICIPATION_DAYS_AFTER_RIDE = 14;

    #[DataQuery\Sortable]
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[Groups(['ride-list', 'ride-details', self::PUBLIC_LIST_GROUP])]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: 'User', fetch: 'LAZY')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?User $user = null;

    #[ORM\ManyToOne(targetEntity: 'CityCycle', inversedBy: 'rides', fetch: 'LAZY')]
    #[ORM\JoinColumn(name: 'cycle_id', referencedColumnName: 'id')]
    #[Groups(['extended-ride-list', 'ride-details'])]
    protected ?CityCycle $cycle = null;

    #[OE\Identical]
    #[DataQuery\Sortable]
    #[Routing\RouteParameter(name: 'citySlug')]
    #[ORM\ManyToOne(targetEntity: 'City', inversedBy: 'rides', fetch: 'LAZY')]
    #[ORM\JoinColumn(name: 'city_id', referencedColumnName: 'id')]
    #[Groups(['extended-ride-list', 'ride-details', self::PUBLIC_EXTENDED_LIST_GROUP])]
    protected ?City $city = null;

    // Ausgegeben wird nur getVisibleTracks(): Die Collection enthaelt auch
    // gesperrte und geloeschte Tracks (F3, 21.12.2026).
    #[ORM\OneToMany(targetEntity: 'Track', mappedBy: 'ride', fetch: 'LAZY')]
    #[Ignore]
    protected Collection $tracks;

    #[ORM\OneToMany(targetEntity: 'Subride', mappedBy: 'ride', fetch: 'LAZY')]
    #[Groups(['extended-ride-list'])]
    protected Collection $subrides;

    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?string $slug = null;

    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    #[Assert\NotBlank]
    #[ORM\Column(type: 'string', length: 255, nullable: false)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?string $title = null;

    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    #[Assert\Length(max: TextLength::DESCRIPTION, maxMessage: TextLength::MESSAGE_TOO_LONG, normalizer: [TextLength::class, 'normalizeLineBreaks'])]
    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?string $description = null;

    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    #[Assert\Length(max: TextLength::DESCRIPTION, maxMessage: TextLength::MESSAGE_TOO_LONG, normalizer: [TextLength::class, 'normalizeLineBreaks'])]
    #[ORM\Column(type: 'text', nullable: true)]
    #[Ignore]
    protected ?string $socialDescription = null;

    #[OE\Order(direction: 'ASC')]
    #[DataQuery\Sortable]
    #[DataQuery\DateTimeQueryable(format: 'strict_date', pattern: 'Y-m-d')]
    #[Assert\NotNull(message: 'Bitte gib Datum und Uhrzeit der Tour an.')]
    #[Assert\Range(min: self::EARLIEST_DATE_TIME, max: self::LATEST_DATE_TIME, notInRangeMessage: 'Bitte gib ein Datum zwischen {{ min }} und {{ max }} an.')]
    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?\DateTime $dateTime = null;

    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    #[ORM\Column(type: 'string', length: 512, nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?string $location = null;

    #[Assert\Range(min: -90, max: 90)]
    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?float $latitude = 0.0;

    #[Assert\Range(min: -180, max: 180)]
    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?float $longitude = 0.0;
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


    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    // smallint: Werte darueber endeten als Datenbankfehler mit 500 (F12).
    #[Assert\Range(min: 0, max: 32767)]
    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?int $estimatedParticipants = null;

    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    #[Assert\Range(min: 0, max: self::MAX_ESTIMATED_DISTANCE, groups: [self::ESTIMATE_VALIDATION_GROUP])]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?float $estimatedDistance = null;

    #[DataQuery\Sortable]
    #[DataQuery\Queryable]
    #[Assert\Range(min: 0, max: self::MAX_ESTIMATED_DURATION, groups: [self::ESTIMATE_VALIDATION_GROUP])]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?float $estimatedDuration = null;

    // EXTRA_LAZY: der Zaehler auf der Tourseite braucht nur ein COUNT statt aller Beitraege
    #[ORM\OneToMany(targetEntity: 'Post', mappedBy: 'ride', fetch: 'EXTRA_LAZY')]
    #[Ignore]
    protected Collection $posts;

    #[ORM\OneToMany(targetEntity: 'Photo', mappedBy: 'ride', fetch: 'LAZY')]
    #[Ignore]
    protected Collection $photos;

    #[ORM\OneToMany(targetEntity: 'SocialNetworkProfile', mappedBy: 'ride', cascade: ['persist', 'remove'])]
    #[Ignore]
    protected ?Collection $socialNetworkProfiles = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Ignore]
    protected ?\DateTime $createdAt = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Ignore]
    protected ?\DateTime $updatedAt = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['ride-list', 'ride-details'])]
    protected ?int $participationsNumberYes = 0;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['ride-list', 'ride-details'])]
    protected ?int $participationsNumberMaybe = 0;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['ride-list', 'ride-details'])]
    protected ?int $participationsNumberNo = 0;

    #[ORM\OneToMany(targetEntity: 'Participation', mappedBy: 'ride', fetch: 'LAZY')]
    #[Ignore]
    protected Collection $participations;

    #[ORM\OneToMany(targetEntity: 'RideEstimate', mappedBy: 'ride', fetch: 'LAZY')]
    #[Ignore]
    protected Collection $estimates;

    #[ORM\ManyToOne(targetEntity: 'Photo', inversedBy: 'featuredRides', fetch: 'LAZY')]
    #[ORM\JoinColumn(name: 'featured_photo', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Photo $featuredPhoto = null;

    #[ORM\Column(type: 'boolean', nullable: true)]
    #[Ignore]
    protected ?bool $restrictedPhotoAccess = false;

    #[ORM\OneToMany(targetEntity: 'Weather', mappedBy: 'ride', fetch: 'LAZY')]
    #[ORM\OrderBy(['creationDateTime' => \SortDirection::Descending])]
    #[Ignore]
    protected Collection $weathers;

    #[Vich\UploadableField(mapping: 'ride_photo', fileNameProperty: 'imageName', size: 'imageSize', mimeType: 'imageMimeType')]
    #[Assert\File(maxSize: '30M', mimeTypes: ['image/jpeg', 'image/png', 'image/gif', 'image/webp'])]
    #[SafeImage]
    #[Ignore]
    protected ?File $imageFile = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $imageName = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Ignore]
    protected ?int $imageSize = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $imageMimeType = null;

    #[OE\Boolean(value: true)]
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    #[Groups(['ride-list', 'ride-details', self::PUBLIC_LIST_GROUP])]
    protected bool $enabled = true;

    /**
     * Von der Administration abgesagt. Das nimmt nur die Administration zurueck.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Ignore]
    protected bool $disabledByModeration = false;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['ride-list', self::PUBLIC_LIST_GROUP])]
    protected ?string $disabledReason = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['ride-list', 'ride-details', 'api-write', self::PUBLIC_LIST_GROUP])]
    protected ?string $rideType = null;

    #[ORM\OneToMany(targetEntity: 'App\Entity\TrackImportCandidate', mappedBy: 'ride')]
    #[Ignore]
    private Collection $trackImportCandidates;

    #[Assert\Length(max: TextLength::DESCRIPTION, maxMessage: TextLength::MESSAGE_TOO_LONG, normalizer: [TextLength::class, 'normalizeLineBreaks'], groups: ['Default', self::DISABLE_VALIDATION_GROUP])]
    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['ride-list', self::PUBLIC_LIST_GROUP])]
    private ?string $disabledReasonMessage = null;

    /**
     * Alle Routenverläufe, die diese Tour je hatte, auch die ersetzten und entfernten.
     * Welcher gilt, sagt RideRouteRepository::findActiveForRide(). Die Collection gibt
     * es, damit der RideMerger die Zeilen beim Zusammenführen umhängen kann.
     *
     * @var Collection<int, RideRoute>
     */
    #[ORM\OneToMany(targetEntity: RideRoute::class, mappedBy: 'ride', fetch: 'LAZY')]
    #[Ignore]
    private Collection $rideRoutes;

    public function __construct()
    {
        $this->createdAt = new \DateTime();

        $this->weathers = new ArrayCollection();
        $this->estimates = new ArrayCollection();
        $this->tracks = new ArrayCollection();
        $this->photos = new ArrayCollection();
        $this->posts = new ArrayCollection();
        $this->subrides = new ArrayCollection();
        $this->participations = new ArrayCollection();
        $this->socialNetworkProfiles = new ArrayCollection();
        $this->trackImportCandidates = new ArrayCollection();
        $this->rideRoutes = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user = null): Ride
    {
        $this->user = $user;

        return $this;
    }

    public function getCycle(): ?CityCycle
    {
        return $this->cycle;
    }

    public function setCycle(?CityCycle $cityCycle = null): Ride
    {
        $this->cycle = $cityCycle;

        return $this;
    }

    public function setDateTime(?\DateTime $dateTime = null): Ride
    {
        $this->dateTime = $dateTime;

        return $this;
    }

    /**
     * @return \DateTime|null
     */
    public function getDateTime(): ?\DateTime
    {
        return $this->dateTime;
    }

    public function setLocation(?string $location = null): self
    {
        $this->location = $location;

        return $this;
    }

    public function getLocation(): ?string
    {
        return $this->location;
    }

    public function setCity(?City $city = null): Ride
    {
        $this->city = $city;

        return $this;
    }

    public function getCity(): ?City
    {
        return $this->city;
    }

    public function setLatitude(?float $latitude = null): CoordinateInterface
    {
        $this->latitude = $latitude;
        $this->punktNachfuehren();

        return $this;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLongitude(?float $longitude = null): CoordinateInterface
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

    public function setCoord(Coord $coord): Ride
    {
        $this->latitude = $coord->getLatitude();
        $this->longitude = $coord->getLongitude();
        $this->punktNachfuehren();

        return $this;
    }

    public function getCoord(): Coord
    {
        return new Coord($this->latitude, $this->longitude);
    }

    public function setSlug(?string $slug = null): Ride
    {
        $this->slug = $slug;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function hasSlug(): bool
    {
        return $this->slug !== null;
    }

    public function setTitle(?string $title = null): Ride
    {
        $this->title = $title;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setDescription(?string $description = null): Ride
    {
        $this->description = $description;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setSocialDescription(?string $socialDescription = null): Ride
    {
        $this->socialDescription = $socialDescription;

        return $this;
    }

    public function getSocialDescription(): ?string
    {
        return $this->socialDescription;
    }

    /** @deprecated */
    #[Ignore]
    public function isEqual(Ride $ride): bool
    {
        return $ride->getId() == $this->getId();
    }

    /** @deprecated */
    #[Ignore]
    public function equals(Ride $ride): bool
    {
        return $this->isEqual($ride);
    }

    /** @deprecated */
    #[Ignore]
    public function isSameRide(Ride $ride): bool
    {
        return null !== $this->dateTime
            && $ride->getCity()->getId() == $this->getCity()->getId()
            && $ride->getDateTime()?->format('Y-m-d') === $this->dateTime->format('Y-m-d');
    }

    public function __toString(): string
    {
        $dateStr = $this->dateTime ? $this->dateTime->format('Y-m-d') : 'unknown';

        if ($this->city) {
            return $this->city->getTitle() . " - " . $dateStr;
        } else {
            return $dateStr;
        }
    }

    public function setEstimatedParticipants(int $estimatedParticipants): Ride
    {
        $this->estimatedParticipants = $estimatedParticipants;

        return $this;
    }

    public function getEstimatedParticipants(): ?int
    {
        return $this->estimatedParticipants;
    }

    /** @deprecated */
    public function getDate(): ?\DateTime
    {
        return $this->dateTime;
    }

    /** @deprecated */
    public function getTime(): ?\DateTime
    {
        return $this->dateTime;
    }

    /** @deprecated */
    public function setDate(\DateTime $date): Ride
    {
        $this->dateTime = new \DateTime($date->format('Y-m-d') . ' ' . ($this->dateTime?->format('H:i:s') ?? '00:00:00'),
            $date->getTimezone());

        return $this;
    }

    /** @deprecated */
    public function setTime(\DateTime $time): Ride
    {
        $this->dateTime = new \DateTime(($this->dateTime ?? $time)->format('Y-m-d') . ' ' . $time->format('H:i:s'),
            $time->getTimezone());

        return $this;
    }

    public function setEstimatedDistance(float $estimatedDistance): Ride
    {
        $this->estimatedDistance = $estimatedDistance;

        return $this;
    }

    public function getEstimatedDistance(): ?float
    {
        return $this->estimatedDistance;
    }

    public function setEstimatedDuration(float $estimatedDuration): Ride
    {
        $this->estimatedDuration = $estimatedDuration;

        return $this;
    }

    public function getEstimatedDuration(): ?float
    {
        return $this->estimatedDuration;
    }

    public function getEstimatedDurationInSeconds(): ?int
    {
        if ($this->estimatedDuration) {
            return intval(ceil($this->estimatedDuration * 60 * 60));
        }

        return null;
    }

    public function addTrack(Track $track): Ride
    {
        $this->tracks->add($track);

        return $this;
    }

    public function removeTrack(Track $track): Ride
    {
        $this->tracks->removeElement($track);

        return $this;
    }

    public function getTracks(): Collection
    {
        return $this->tracks;
    }

    /**
     * Was die API unter `tracks` ausgibt: nur freigegebene, nicht geloeschte
     * Tracks. Gesperrte und geloeschte haben ihre Besitzer bewusst
     * zurueckgezogen (F3 der Sicherheitspruefung vom 21.12.2026).
     *
     * @return list<Track>
     */
    #[SerializedName('tracks')]
    #[Groups(['extended-ride-list', 'ride-details'])]
    public function getVisibleTracks(): array
    {
        return $this->tracks
            ->filter(fn (Track $track): bool => $track->getEnabled() && !$track->getDeleted())
            ->getValues();
    }

    public function addPost(Post $post): Ride
    {
        $this->posts->add($post);

        return $this;
    }

    public function removePost(Post $posts): Ride
    {
        $this->posts->removeElement($posts);

        return $this;
    }

    public function getPosts(): Collection
    {
        return $this->posts;
    }

    /**
     * Was die API unter `posts` ausgibt: nur freigeschaltete Beitraege. Die Stadt
     * ist mit der Tour schon geprueft, ebenso bei den Fotos.
     *
     * @return list<Post>
     */
    #[SerializedName('posts')]
    #[Groups(['extended-ride-list', 'ride-details'])]
    public function getVisiblePosts(): array
    {
        return $this->posts
            ->filter(fn (Post $post): bool => $post->isReleased())
            ->getValues();
    }

    public function addPhoto(Photo $photo): Ride
    {
        $this->photos->add($photo);

        return $this;
    }

    public function removePhoto(Photo $photos): Ride
    {
        $this->photos->removeElement($photos);

        return $this;
    }

    public function getPhotos(): Collection
    {
        return $this->photos;
    }

    /**
     * Was die API unter `photos` ausgibt: nur oeffentliche Fotos, also aktive,
     * nicht geloeschte und keine aus Touren mit eingeschraenktem Fotozugriff.
     * Die Collection selbst traegt keine Gruppe mehr (#1585).
     *
     * @return list<Photo>
     */
    #[SerializedName('photos')]
    #[Groups(['extended-ride-list', 'ride-details'])]
    public function getVisiblePhotos(): array
    {
        if ($this->getRestrictedPhotoAccess()) {
            return [];
        }

        return $this->photos
            ->filter(fn (Photo $photo): bool => $photo->isReleased())
            ->getValues();
    }

    public function addSubride(Subride $subride): Ride
    {
        $this->subrides->add($subride);

        return $this;
    }

    public function removeSubride(Subride $subrides): Ride
    {
        $this->subrides->removeElement($subrides);

        return $this;
    }

    public function getSubrides(): Collection
    {
        return $this->subrides;
    }

    public function getDurationInterval(): \DateInterval
    {
        $duration = $this->estimatedDuration ?? 0.0;

        if (!($duration >= 0.0 && $duration <= self::MAX_ESTIMATED_DURATION)) {
            $duration = 0.0;
        }

        $totalMinutes = (int) ($duration * 60.0);

        return new \DateInterval(sprintf('PT%dH%dM', intdiv($totalMinutes, 60), $totalMinutes % 60));
    }

    public function getAverageVelocity(): float
    {
        if (!$this->getEstimatedDuration() || !$this->getEstimatedDistance()) {
            return 0;
        }

        return $this->getEstimatedDistance() / $this->getEstimatedDuration();
    }

    public function getCreatedAt(): ?\DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTime $createdAt): Ride
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTime $updatedAt): Ride
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function setParticipationsNumberYes(int $participationsNumberYes): ParticipateableInterface
    {
        $this->participationsNumberYes = $participationsNumberYes;

        return $this;
    }

    public function getParticipationsNumberYes(): int
    {
        return $this->participationsNumberYes ?? 0;
    }

    public function setParticipationsNumberMaybe(int $participationsNumberMaybe): ParticipateableInterface
    {
        $this->participationsNumberMaybe = $participationsNumberMaybe;

        return $this;
    }

    public function getParticipationsNumberMaybe(): int
    {
        return $this->participationsNumberMaybe ?? 0;
    }

    public function setParticipationsNumberNo(int $participationsNumberNo): ParticipateableInterface
    {
        $this->participationsNumberNo = $participationsNumberNo;

        return $this;
    }

    public function getParticipationsNumberNo(): int
    {
        return $this->participationsNumberNo ?? 0;
    }

    #[DataQuery\Queryable]
    public function getRegion(): ?Region
    {
        if ($this->city) {
            return $this->city->getRegion();
        }

        return null;
    }

    public function getCountry(): ?Region
    {
        if ($this->city) {
            return $this->city->getCountry();
        }

        return null;
    }

    public function getIsEnabled(): ?bool
    {
        if ($this->city) {
            return $this->city->isEnabled();
        }

        return null;
    }

    public function setFeaturedPhoto(?Photo $featuredPhoto = null): Ride
    {
        $this->featuredPhoto = $featuredPhoto;

        return $this;
    }

    public function getFeaturedPhoto(): ?Photo
    {
        return $this->featuredPhoto;
    }

    /** @deprecated */
    public function getRestrictedPhotoAccess(): bool
    {
        return $this->restrictedPhotoAccess ?? false;
    }

    /** @deprecated */
    public function setRestrictedPhotoAccess(bool $restrictedPhotoAccess): Ride
    {
        $this->restrictedPhotoAccess = $restrictedPhotoAccess;

        return $this;
    }

    public function addParticipation(Participation $participation): Ride
    {
        $this->participations->add($participation);

        return $this;
    }

    public function removeParticipation(Participation $participation): Ride
    {
        $this->participations->removeElement($participation);

        return $this;
    }

    public function getParticipations(): Collection
    {
        return $this->participations;
    }

    public function addEstimate(RideEstimate $estimate): Ride
    {
        $this->estimates->add($estimate);

        return $this;
    }

    public function removeEstimate(RideEstimate $estimate): Ride
    {
        $this->estimates->removeElement($estimate);

        return $this;
    }

    public function getEstimates(): Collection
    {
        return $this->estimates;
    }

    public function setEstimates(Collection $estimates): Ride
    {
        $this->estimates = $estimates;

        return $this;
    }

    public function addWeather(Weather $weather): self
    {
        $this->weathers->add($weather);

        return $this;
    }

    public function removeWeather(Weather $weather): self
    {
        $this->weathers->removeElement($weather);

        return $this;
    }

    public function getWeathers(): Collection
    {
        return $this->weathers;
    }

    public function setWeathers(Collection $weathers): self
    {
        $this->weathers = $weathers;

        return $this;
    }

    public function __clone()
    {
        $this->id = null;
    }

    public function setImageFile(?File $image = null): PhotoInterface
    {
        $this->imageFile = $image;

        if ($image) {
            $this->updatedAt = new \DateTime('now');
        }

        return $this;
    }

    public function getImageFile(): ?File
    {
        return $this->imageFile;
    }

    public function setImageName(?string $imageName = null): PhotoInterface
    {
        $this->imageName = $imageName;

        return $this;
    }

    public function getImageName(): ?string
    {
        return $this->imageName;
    }

    public function getImageSize(): ?int
    {
        return $this->imageSize;
    }

    public function setImageSize(?int $imageSize = null): PhotoInterface
    {
        $this->imageSize = $imageSize;

        return $this;
    }

    public function getImageMimeType(): ?string
    {
        return $this->imageMimeType;
    }

    public function setImageMimeType(?string $imageMimeType = null): PhotoInterface
    {
        $this->imageMimeType = $imageMimeType;

        return $this;
    }

    public function addSocialNetworkProfile(SocialNetworkProfile $socialNetworkProfile): Ride
    {
        $this->socialNetworkProfiles->add($socialNetworkProfile);

        return $this;
    }

    public function setSocialNetworkProfiles(Collection $socialNetworkProfiles): Ride
    {
        $this->socialNetworkProfiles = $socialNetworkProfiles;

        return $this;
    }

    public function getSocialNetworkProfiles(): Collection
    {
        return $this->socialNetworkProfiles;
    }

    /**
     * Was die API unter `social_network_profiles` ausgibt: nur aktive Profile.
     *
     * @return list<SocialNetworkProfile>
     */
    #[SerializedName('social_network_profiles')]
    #[Groups(['extended-ride-list', 'ride-details'])]
    public function getVisibleSocialNetworkProfiles(): array
    {
        if (null === $this->socialNetworkProfiles) {
            return [];
        }

        return $this->socialNetworkProfiles
            ->filter(fn (SocialNetworkProfile $profile): bool => $profile->isEnabled())
            ->getValues();
    }

    public function removeSocialNetworkProfile(SocialNetworkProfile $socialNetworkProfile): Ride
    {
        $this->socialNetworkProfiles->removeElement($socialNetworkProfile);

        return $this;
    }

    public function setEnabled(bool $enabled): Ride
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Zusagen und "vielleicht" gibt es nur zu Touren, die stattfinden, und nur bis
     * PARTICIPATION_DAYS_AFTER_RIDE Tage nach dem Beginn: Die Zusagen der letzten
     * Monate gehen in den Aktivitaetswert der Stadt ein. Absagen geht immer.
     */
    public function acceptsParticipation(): bool
    {
        return $this->enabled
            && null !== $this->dateTime
            && time() <= $this->dateTime->getTimestamp() + self::PARTICIPATION_DAYS_AFTER_RIDE * 86400;
    }

    #[Ignore]
    public function isDisabledByModeration(): bool
    {
        return $this->disabledByModeration;
    }

    public function setDisabledByModeration(bool $disabledByModeration): Ride
    {
        $this->disabledByModeration = $disabledByModeration;

        return $this;
    }

    /**
     * Touren abgeschalteter Staedte nehmen keine Kommentare an. Abgesagte Touren
     * bleiben kommentierbar, etwa fuer Rueckfragen zur Absage.
     */
    #[Ignore]
    public function isOpenForPosts(): bool
    {
        return ContentPlace::isOpen($this);
    }

    public function getDisabledReason(): ?RideDisabledReasonEnum
    {
        return $this->disabledReason !== null ? RideDisabledReasonEnum::tryFrom($this->disabledReason) : null;
    }

    public function setDisabledReason(?RideDisabledReasonEnum $disabledReason = null): Ride
    {
        $this->disabledReason = $disabledReason?->value;

        return $this;
    }

    public function getRideType(): ?RideTypeEnum
    {
        return $this->rideType !== null ? RideTypeEnum::from($this->rideType) : null;
    }

    public function setRideType(?RideTypeEnum $rideType = null): Ride
    {
        $this->rideType = $rideType?->value;

        return $this;
    }

    /**
     * @return Collection|TrackImportCandidate[]
     */
    public function getTrackImportCandidates(): Collection
    {
        return $this->trackImportCandidates;
    }

    public function addTrackImportCandidate(TrackImportCandidate $trackImportCandidate): self
    {
        if (!$this->trackImportCandidates->contains($trackImportCandidate)) {
            $this->trackImportCandidates[] = $trackImportCandidate;
            $trackImportCandidate->setRide($this);
        }

        return $this;
    }

    public function removeTrackImportCandidate(TrackImportCandidate $trackImportCandidate): self
    {
        if ($this->trackImportCandidates->contains($trackImportCandidate)) {
            $this->trackImportCandidates->removeElement($trackImportCandidate);
            // set the owning side to null (unless already changed)
            if ($trackImportCandidate->getRide() === $this) {
                $trackImportCandidate->setRide(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, RideRoute>
     */
    public function getRideRoutes(): Collection
    {
        return $this->rideRoutes;
    }

    public function addRideRoute(RideRoute $rideRoute): self
    {
        if (!$this->rideRoutes->contains($rideRoute)) {
            $this->rideRoutes->add($rideRoute);
        }

        return $this;
    }

    public function removeRideRoute(RideRoute $rideRoute): self
    {
        $this->rideRoutes->removeElement($rideRoute);

        return $this;
    }

    public function toCoord(): CoordInterface
    {
        return new Coord($this->latitude, $this->longitude);
    }

    public function getDisabledReasonMessage(): ?string
    {
        return $this->disabledReasonMessage;
    }

    public function setDisabledReasonMessage(?string $disabledReasonMessage): self
    {
        $this->disabledReasonMessage = $disabledReasonMessage;

        return $this;
    }
}
