<?php declare(strict_types=1);

namespace App\Entity;

use App\Criticalmass\Visibility\ContentPlace;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use App\Criticalmass\TextParser\TextLength;
use App\Enum\PostKindEnum;
use Doctrine\ORM\Mapping as ORM;
use MalteHuebner\DataQueryBundle\Attribute\EntityAttribute as DataQuery;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table(name: 'post')]
#[ORM\Entity(repositoryClass: 'App\Repository\PostRepository')]
#[ORM\Index(fields: ['dateTime'], name: 'post_date_time_index')]
class Post
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[DataQuery\Sortable]
    #[Groups(['post-list'])]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: 'Post', inversedBy: 'children')]
    #[ORM\JoinColumn(name: 'parent_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Post $parent = null;

    #[ORM\OneToMany(targetEntity: 'Post', mappedBy: 'parent')]
    #[Ignore]
    protected Collection $children;

    #[ORM\ManyToOne(targetEntity: 'User')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[Groups(['post-list'])]
    protected ?User $user = null;

    #[DataQuery\Queryable]
    #[ORM\ManyToOne(targetEntity: 'Ride', inversedBy: 'posts')]
    #[ORM\JoinColumn(name: 'ride_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Ride $ride = null;

    #[DataQuery\Queryable]
    #[ORM\ManyToOne(targetEntity: 'City', inversedBy: 'posts')]
    #[ORM\JoinColumn(name: 'city_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?City $city = null;

    #[ORM\ManyToOne(targetEntity: 'Thread')]
    #[ORM\JoinColumn(name: 'thread_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Thread $thread = null;

    #[ORM\ManyToOne(targetEntity: 'Photo', inversedBy: 'posts')]
    #[ORM\JoinColumn(name: 'photo_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Photo $photo = null;

    #[Assert\Range(min: -90, max: 90)]
    #[DataQuery\Queryable]
    #[DataQuery\Sortable]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['post-list'])]
    protected ?float $latitude = null;

    #[Assert\Range(min: -180, max: 180)]
    #[DataQuery\Queryable]
    #[DataQuery\Sortable]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['post-list'])]
    protected ?float $longitude = null;

    #[DataQuery\DateTimeQueryable(format: 'strict_date_hour_minute_second', pattern: 'Y-m-d\TH:i:s')]
    #[DataQuery\Sortable]
    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['post-list'])]
    protected ?\DateTime $dateTime = null;

    /**
     * Die Spalte heisst aus historischen Gruenden `message`, und unter diesem
     * Namen kennen auch API und MCP das Feld. Nur im Code heisst es `text`.
     */
    #[Assert\NotBlank]
    #[Assert\Length(max: TextLength::POST, maxMessage: TextLength::MESSAGE_TOO_LONG, normalizer: [TextLength::class, 'normalizeLineBreaks'])]
    #[ORM\Column(name: 'message', type: 'text', nullable: true)]
    #[Groups(['post-list'])]
    #[SerializedName('message')]
    protected ?string $text = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['post-list'])]
    protected ?\DateTime $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'updated_by_user_id', referencedColumnName: 'id', nullable: true)]
    #[Ignore]
    protected ?User $updatedBy = null;

    #[DataQuery\DefaultBooleanValue(alias: 'isEnabled', value: true)]
    #[ORM\Column(type: 'boolean', nullable: true)]
    #[Ignore]
    protected ?bool $enabled = true;

    #[ORM\Column(type: 'string', length: 16, enumType: PostKindEnum::class, options: ['default' => 'COMMENT'])]
    #[Groups(['post-list'])]
    protected PostKindEnum $kind = PostKindEnum::COMMENT;

    public function __construct()
    {
        $this->dateTime = new \DateTime();

        $this->children = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLatitude(float $latitude): Post
    {
        $this->latitude = $latitude;

        return $this;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function setLongitude(float $longitude): Post
    {
        $this->longitude = $longitude;

        return $this;
    }

    public function getDateTime(): \DateTime
    {
        return $this->dateTime;
    }

    public function setDateTime(\DateTime $dateTime): Post
    {
        $this->dateTime = $dateTime;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTime $updatedAt): Post
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function isEdited(): bool
    {
        return null !== $this->updatedAt;
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }

    public function setUpdatedBy(?User $updatedBy): Post
    {
        $this->updatedBy = $updatedBy;

        return $this;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function setText(string $text): Post
    {
        $this->text = $text;

        return $this;
    }

    public function getEnabled(): bool
    {
        return $this->enabled ?? true;
    }

    /**
     * Darf der Beitrag ohne Ansehen der Person ausgeliefert werden (F14)?
     *
     * Nein, wenn er selbst zurueckgezogen ist, wenn sein Thema zurueckgezogen ist
     * (withdrawThread schaltet nur das Thema ab, nicht die Beitraege) oder wenn er
     * an einem Foto haengt, das nicht oeffentlich ist. Die Listen bilden dieselbe
     * Regel in der Abfrage nach (VisiblePostQuery, OpenPlaceQuery).
     *
     * Und nein, solange seine Stadt oder sein Forum abgeschaltet ist (ContentPlace).
     */
    public function isPubliclyVisible(): bool
    {
        return $this->isReleased() && ContentPlace::isOpen($this);
    }

    /**
     * Der eigene Zustand des Beitrags, ohne den seiner Stadt oder seines Forums.
     * Allein genuegt er nur, wo ContentVisibility den Ort schon geprueft hat.
     */
    #[Ignore]
    public function isReleased(): bool
    {
        if (!$this->getEnabled()) {
            return false;
        }

        if (null !== $this->thread && !$this->thread->getEnabled()) {
            return false;
        }

        return null === $this->photo || $this->photo->isReleased();
    }

    public function setEnabled(bool $enabled): Post
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getKind(): PostKindEnum
    {
        return $this->kind;
    }

    public function setKind(PostKindEnum $kind): Post
    {
        $this->kind = $kind;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user = null): Post
    {
        $this->user = $user;

        return $this;
    }

    public function getRide(): ?Ride
    {
        return $this->ride;
    }

    public function setRide(?Ride $ride = null): Post
    {
        $this->ride = $ride;

        return $this;
    }

    public function getCity(): ?City
    {
        return $this->city;
    }

    public function setCity(?City $city = null): Post
    {
        $this->city = $city;

        return $this;
    }

    public function getPhoto(): ?Photo
    {
        return $this->photo;
    }

    public function setPhoto(Photo $photo): Post
    {
        $this->photo = $photo;

        return $this;
    }

    public function getParent(): ?Post
    {
        return $this->parent;
    }

    public function setParent(?Post $parent = null): Post
    {
        $this->parent = $parent;

        return $this;
    }

    public function addChild(Post $child): Post
    {
        $this->children->add($child);

        return $this;
    }

    public function removeChild(Post $child): Post
    {
        $this->children->removeElement($child);

        return $this;
    }

    public function getChildren(): Collection
    {
        return $this->children;
    }

    public function getThread(): ?Thread
    {
        return $this->thread;
    }

    public function setThread(?Thread $thread = null): Post
    {
        $this->thread = $thread;

        return $this;
    }

    #[Groups(['post-list'])]
    public function getRideId(): ?int
    {
        return $this->ride?->getId();
    }

    #[Groups(['post-list'])]
    public function getCityId(): ?int
    {
        return $this->city?->getId();
    }

    #[Groups(['post-list'])]
    public function getCitySlug(): ?string
    {
        return $this->city?->getMainSlugString();
    }

    #[Groups(['post-list'])]
    public function getPhotoId(): ?int
    {
        return $this->photo?->getId();
    }

    #[Groups(['post-list'])]
    public function getThreadId(): ?int
    {
        return $this->thread?->getId();
    }
}
