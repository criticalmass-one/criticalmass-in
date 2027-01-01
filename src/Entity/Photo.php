<?php declare(strict_types=1);

namespace App\Entity;

use App\Criticalmass\Visibility\ContentPlace;
use App\Criticalmass\TextParser\TextLength;
use App\Validator\Constraint\SafeImage;
use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\Geo\Coord\CoordInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Router\Attribute as Routing;
use App\Criticalmass\UploadFaker\FakeUploadable;
use App\Entity\Trait\RemovableContentTrait;
use App\EntityInterface\CoordinateInterface;
use App\EntityInterface\PhotoInterface;
use App\EntityInterface\PostableInterface;
use App\EntityInterface\RouteableInterface;
use MalteHuebner\OrderedEntitiesBundle\Attribute as OE;
use MalteHuebner\OrderedEntitiesBundle\OrderedEntityInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Jsor\Doctrine\PostGIS\Types\PostGISType;
use MalteHuebner\DataQueryBundle\Attribute\EntityAttribute as DataQuery;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

#[Vich\Uploadable]
#[Routing\DefaultRoute(name: 'caldera_criticalmass_photo_show_ride')]
#[ORM\Table(name: 'photo')]
#[ORM\Entity(repositoryClass: 'App\Repository\PhotoRepository')]
#[ORM\Index(fields: ['exifCreationDate'], name: 'photo_exif_creation_date_index')]
#[ORM\Index(fields: ['coordinates'], name: 'photo_coordinates_gist', flags: ['spatial'])]
#[ORM\Index(fields: ['imageName'], name: 'photo_image_name_index')]
class Photo implements FakeUploadable, ManipulateablePhotoInterface, RouteableInterface, PostableInterface, OrderedEntityInterface, CoordinateInterface
{
    use RemovableContentTrait;

    /** Die einzige Fassung, die Gaeste sehen, wenn {@see isBlurredForGuests()} gilt. */
    public const string BLURRED_FILTER = 'gallery_photo_blurred';

    /** Uebernommen von {@see User::getBlurGalleries()}, wenn das Konto geloescht wird. */
    #[ORM\Column(name: 'blurred_without_owner', type: 'boolean', options: ['default' => false])]
    #[Ignore]
    protected bool $blurredWithoutOwner = false;

    #[Routing\RouteParameter(name: 'id')]
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[DataQuery\Sortable]
    #[Groups(['ride-details', 'photo-details'])]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: 'User')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?User $user = null;

    #[OE\Identical]
    #[DataQuery\Queryable]
    #[Routing\RouteParameter(name: 'rideIdentifier')]
    #[ORM\ManyToOne(targetEntity: 'Ride', inversedBy: 'photos')]
    #[ORM\JoinColumn(name: 'ride_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Ride $ride = null;

    #[DataQuery\Queryable]
    #[Routing\RouteParameter(name: 'citySlug')]
    #[ORM\ManyToOne(targetEntity: 'City', inversedBy: 'photos')]
    #[ORM\JoinColumn(name: 'city_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?City $city = null;

    #[Assert\Range(min: -90, max: 90)]
    #[DataQuery\Queryable]
    #[DataQuery\Sortable]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['ride-details', 'photo-details'])]
    protected ?float $latitude = null;

    #[Assert\Range(min: -180, max: 180)]
    #[DataQuery\Queryable]
    #[DataQuery\Sortable]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['ride-details', 'photo-details'])]
    protected ?float $longitude = null;
    /**
     * Dieselbe Stelle noch einmal, diesmal als Geometrie.
     *
     * Gefuehrt wird sie aus latitude und longitude, nicht umgekehrt: Die beiden
     * Spalten haengen an der API-Ausgabe und an den Formularen. Der Gewinn
     * liegt beim raeumlichen Index — eine Umkreissuche ueber ST_DWithin kann
     * ihn nutzen, die Haversine-Formel ueber zwei Fliesskommaspalten nicht.
     */
    #[ORM\Column(type: PostGISType::GEOMETRY, nullable: true, options: ['geometry_type' => 'POINT', 'srid' => 4326])]
    #[Ignore]
    protected ?string $coordinates = null;


    #[DataQuery\Sortable]
    #[Assert\Length(max: TextLength::DESCRIPTION, maxMessage: TextLength::MESSAGE_TOO_LONG, normalizer: [TextLength::class, 'normalizeLineBreaks'])]
    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['photo-details'])]
    protected ?string $description = null;

    #[OE\Boolean(value: true)]
    #[DataQuery\DefaultBooleanValue(alias: 'isEnabled', value: true)]
    #[ORM\Column(type: 'boolean')]
    #[Ignore]
    protected bool $enabled = true;

    #[OE\Boolean(value: false)]
    #[DataQuery\DefaultBooleanValue(alias: 'isDeleted', value: false)]
    #[ORM\Column(type: 'boolean')]
    #[Ignore]
    protected bool $deleted = false;

    /**
     * Von der Moderation ausgeblendet. Solange das gesetzt ist, darf nur ein
     * Administrator das Foto wieder einblenden oder die Loeschung aufheben —
     * der Hochladende teilt sich mit der Moderation sonst dasselbe Flag
     * `enabled` und koennte ihre Entscheidung einfach umkehren (F25).
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Ignore]
    protected bool $hiddenByModeration = false;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'datetime')]
    #[Groups(['photo-details'])]
    protected ?\DateTime $creationDateTime = null;

    #[Vich\UploadableField(mapping: 'photo_photo', fileNameProperty: 'imageName', size: 'imageSize', mimeType: 'imageMimeType')]
    #[Assert\File(maxSize: '30M', mimeTypes: ['image/jpeg', 'image/png', 'image/gif', 'image/webp'])]
    #[SafeImage]
    #[Ignore]
    protected ?File $imageFile = null;

    #[ORM\Column(type: 'string', length: 255)]
    #[Groups(['photo-details'])]
    protected ?string $imageName = null;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['photo-details'])]
    protected ?int $imageSize = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['photo-details'])]
    protected ?string $imageMimeType = null;

    /*
     * Die Sicherung haelt das unbearbeitete Original fest, bevor ein Foto
     * gedreht oder zensiert wird (PhotoStorage::save()). Sie liegt im selben
     * Speicher wie das Foto selbst, ist aber nie oeffentlich: Name, Groesse und
     * Typ gehen deshalb in keiner Serialisierung hinaus, mit oder ohne Gruppen,
     * und die Liip-Filter laden nur den aktuellen imageName (PhotoImageAccessPolicy).
     */
    #[Vich\UploadableField(mapping: 'photo_photo', fileNameProperty: 'backupName')]
    #[Ignore]
    protected ?File $backupFile = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $backupName = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Ignore]
    protected ?int $backupSize = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $backupMimeType = null;

    /** Verraet, wann ein Foto zuletzt bearbeitet (z. B. zensiert) wurde: weder ausgegeben noch sortierbar. */
    #[ORM\Column(type: 'datetime')]
    #[Ignore]
    protected ?\DateTime $updatedAt = null;

    #[ORM\OneToMany(targetEntity: 'Ride', mappedBy: 'featuredPhoto', fetch: 'LAZY')]
    #[Ignore]
    protected Collection $featuredRides;

    #[DataQuery\Queryable]
    #[DataQuery\Sortable]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['ride-list', 'photo-details'])]
    protected ?string $location = null;

    #[ORM\OneToMany(targetEntity: 'Post', mappedBy: 'photo')]
    #[Ignore]
    protected Collection $posts;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['photo-details'])]
    protected ?string $exifExposure = null;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['photo-details'])]
    protected ?string $exifAperture = null;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Groups(['photo-details'])]
    protected ?int $exifIso = null;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['photo-details'])]
    protected ?float $exifFocalLength = null;

    #[DataQuery\Sortable]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['photo-details'])]
    protected ?string $exifCamera = null;

    #[OE\Order(direction: 'ASC')]
    #[DataQuery\DateTimeQueryable(format: 'strict_date_hour_minute_second', pattern: 'Y-m-d\TH:i:s')]
    #[DataQuery\Sortable]
    #[ORM\Column(type: 'datetime')]
    #[Groups(['photo-details'])]
    protected ?\DateTime $exifCreationDate = null;

    public function __construct()
    {
        $this->posts = new ArrayCollection();
        $this->featuredRides = new ArrayCollection();
        $this->exifCreationDate = new \DateTime();
        $this->creationDateTime = new \DateTime();
        $this->updatedAt = new \DateTime();
        $this->description = '';
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCity(): ?City
    {
        return $this->city;
    }

    public function setCity(City $city): Photo
    {
        $this->city = $city;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): Photo
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isDeleted(): bool
    {
        return $this->deleted;
    }

    /**
     * Ausgeblendete Fotos (F13) und Fotos aus abgeschalteten Staedten nehmen keine
     * Kommentare an. Fotos abgesagter Touren bleiben kommentierbar.
     */
    #[Ignore]
    public function isOpenForPosts(): bool
    {
        return $this->isEnabled() && !$this->isDeleted() && ContentPlace::isOpen($this);
    }

    public function setDeleted(bool $deleted): Photo
    {
        $this->noteDeletion($deleted);
        $this->deleted = $deleted;

        return $this;
    }

    public function isHiddenByModeration(): bool
    {
        return $this->hiddenByModeration;
    }

    public function setHiddenByModeration(bool $hiddenByModeration): Photo
    {
        $this->hiddenByModeration = $hiddenByModeration;

        return $this;
    }

    /**
     * Darf das Foto in oeffentliche Ausgaben (Galerien, Timeline, API und den
     * von nginx direkt ausgelieferten Liip-Cache unter public/media/cache)?
     *
     * Nein, sobald es deaktiviert oder geloescht ist oder seine Tour die Fotos
     * nur angemeldeten Personen zeigt: Was einmal unter media/cache liegt,
     * liefert nginx ohne Rueckfrage an jeden aus. Und nein, solange seine Stadt
     * abgeschaltet ist (ContentPlace).
     */
    public function isPubliclyVisible(): bool
    {
        return $this->isReleased() && ContentPlace::isOpen($this);
    }

    /**
     * Der eigene Zustand des Fotos, ohne den seiner Stadt. Allein genuegt er nur,
     * wo ContentVisibility die Stadt schon geprueft hat.
     */
    #[Ignore]
    public function isReleased(): bool
    {
        if (!$this->enabled || $this->deleted) {
            return false;
        }

        return !($this->ride?->getRestrictedPhotoAccess() ?? false);
    }

    /**
     * Darf diese Bildfassung oeffentlich liegen (public/media/cache)? Verschwimmen die
     * Fotos vor Gaesten, gilt das nur fuer die verschwommene; alle anderen bekommt, wer
     * angemeldet ist, ueber die private Bildroute.
     */
    public function isRenditionPublic(string $filter): bool
    {
        return $this->isPubliclyVisible() && (!$this->isBlurredForGuests() || self::BLURRED_FILTER === $filter);
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLatitude(?float $latitude = null): CoordinateInterface
    {
        $this->latitude = $latitude;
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
     * Ob Gaeste nur die verschwommene Fassung sehen: nach der Einstellung des Kontos,
     * ohne Konto nach der, die beim Loeschen des Kontos galt.
     */
    #[Ignore]
    public function isBlurredForGuests(): bool
    {
        return null !== $this->user ? $this->user->getBlurGalleries() : $this->blurredWithoutOwner;
    }

    /**
     * Vergisst Aufnahmeort, EXIF-Angaben und Sicherungskopie, nachdem die Dateien geloescht
     * wurden. Die Zeile bleibt als geloescht stehen. `exifCreationDate` ist Pflicht und
     * bekommt den Zeitpunkt des Hochladens; `imageName` ist ebenfalls Pflicht und zeigt
     * danach auf keine Datei mehr.
     */
    public function clearCaptureData(): Photo
    {
        $this->setDeleted(true);
        $this->latitude = null;
        $this->longitude = null;
        $this->coordinates = null;
        $this->location = null;
        $this->exifExposure = null;
        $this->exifAperture = null;
        $this->exifIso = null;
        $this->exifFocalLength = null;
        $this->exifCamera = null;
        $this->exifCreationDate = null !== $this->creationDateTime ? clone $this->creationDateTime : $this->exifCreationDate;
        $this->imageSize = null;
        $this->backupName = null;
        $this->backupSize = null;
        $this->backupMimeType = null;
        $this->purgedAt = self::now();

        return $this;
    }

    /**
     * Haelt die Geometrie an den beiden Fliesskommaspalten nach.
     *
     * In WKT steht die Laenge vor der Breite — anders herum als in jeder
     * Beschriftung dieser Anwendung, und eine beliebte Fehlerquelle.
     *
     * Null und exakt 0 gelten als "keine Angabe": Der Punkt 0,0 liegt im Golf
     * von Guinea, und der Bestand nutzt ihn seit jeher als Platzhalter — bei
     * den Fotos betrifft das 18 Zeilen.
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

    public function setLongitude(?float $longitude = null): CoordinateInterface
    {
        $this->longitude = $longitude;
        $this->punktNachfuehren();

        return $this;
    }

    public function getRide(): ?Ride
    {
        return $this->ride;
    }

    public function setRide(Ride $ride): Photo
    {
        $this->ride = $ride;

        return $this;
    }

    /**
     * Der Hochladende darf fehlen — die Spalte war seit jeher nullbar, nur
     * Getter und Setter waren strenger als sie.
     */
    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): Photo
    {
        $this->user = $user;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description = null): Photo
    {
        $this->description = $description;

        return $this;
    }

    public function hasCoordinates(): bool
    {
        return ($this->latitude && $this->longitude);
    }

    public function setCreationDateTime(\DateTime $creationDateTime): Photo
    {
        $this->creationDateTime = $creationDateTime;

        return $this;
    }

    public function getCreationDateTime(): \DateTime
    {
        return $this->creationDateTime;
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

    public function setBackupFile(?File $image = null): Photo
    {
        $this->backupFile = $image;

        if ($image) {
            $this->updatedAt = new \DateTime('now');
        }

        return $this;
    }

    /**
     * Gab bis 12/2026 die imageFile zurueck. Vich liest die Datei eines Feldes
     * ueber diesen Getter und hat deshalb jeden Upload ein zweites Mal unter
     * eigenem Namen als "Sicherung" abgelegt — daher haben fast alle Fotos seit
     * 05/2019 einen backupName, der nur eine Kopie des Originals ist.
     */
    public function getBackupFile(): ?File
    {
        return $this->backupFile;
    }

    public function setBackupName(?string $backupName = null): ManipulateablePhotoInterface
    {
        $this->backupName = $backupName;

        return $this;
    }

    public function getBackupName(): ?string
    {
        return $this->backupName;
    }

    /**
     * Auf der Seite gedreht oder zensiert: Das Bild weicht dann von der
     * Sicherung des Originals ab und traegt einen eigenen Namen.
     */
    public function isEdited(): bool
    {
        return null !== $this->backupName && '' !== $this->backupName && $this->backupName !== $this->imageName;
    }

    public function getBackupSize(): ?int
    {
        return $this->backupSize;
    }

    public function setBackupSize(int $backupSize): Photo
    {
        $this->backupSize = $backupSize;

        return $this;
    }

    public function getBackupMimeType(): ?string
    {
        return $this->backupMimeType;
    }

    public function setBackupMimeType(string $backupMimeType): Photo
    {
        $this->backupMimeType = $backupMimeType;

        return $this;
    }

    public function setUpdatedAt($updatedAt): Photo
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getUpdatedAt(): \DateTime
    {
        return $this->updatedAt;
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

    public function setPosts(Collection $posts): Photo
    {
        $this->posts = $posts;

        return $this;
    }

    public function getPosts(): Collection
    {
        return $this->posts;
    }

    public function getExifExposure(): ?string
    {
        return $this->exifExposure;
    }

    public function setExifExposure(?string $exifExposure = null): Photo
    {
        $this->exifExposure = $exifExposure;

        return $this;
    }

    public function getExifAperture(): ?string
    {
        return $this->exifAperture;
    }

    public function setExifAperture(?string $exifAperture = null): Photo
    {
        $this->exifAperture = $exifAperture;

        return $this;
    }

    public function getExifIso(): ?int
    {
        return $this->exifIso;
    }

    public function setExifIso(?int $exifIso = null): Photo
    {
        $this->exifIso = $exifIso;

        return $this;
    }

    public function getExifFocalLength(): ?float
    {
        return $this->exifFocalLength;
    }

    public function setExifFocalLength(?float $exifFocalLength = null): Photo
    {
        $this->exifFocalLength = $exifFocalLength;

        return $this;
    }

    public function getExifCamera(): ?string
    {
        return $this->exifCamera;
    }

    public function setExifCamera(?string $exifCamera = null): Photo
    {
        $this->exifCamera = $exifCamera;

        return $this;
    }

    public function getExifCreationDate(): \DateTime
    {
        return $this->exifCreationDate;
    }

    public function setExifCreationDate(\DateTime $exifCreationDate): Photo
    {
        $this->exifCreationDate = $exifCreationDate;

        return $this;
    }

    public function __toString(): string
    {
        return (string) $this->id;
    }

    public function toCoord(): CoordInterface
    {
        return new Coord($this->latitude, $this->longitude);
    }
}
