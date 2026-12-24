<?php declare(strict_types=1);

namespace App\Entity;

use App\Criticalmass\TextParser\TextLength;
use App\Criticalmass\Router\Attribute as Routing;
use App\EntityInterface\AuditableInterface;
use App\EntityInterface\RouteableInterface;
use App\EntityInterface\SocialNetworkProfileAble;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table(name: 'subride')]
#[ORM\Entity(repositoryClass: 'App\Repository\SubrideRepository')]
class Subride implements AuditableInterface, SocialNetworkProfileAble, RouteableInterface
{
    #[Routing\RouteParameter(name: 'id')]
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[Groups(['subride-list', 'extended-subride-list'])]
    protected ?int $id = null;

    #[Routing\RouteParameter(name: 'rideIdentifier')]
    #[Routing\RouteParameter(name: 'citySlug')]
    #[ORM\ManyToOne(targetEntity: 'Ride', inversedBy: 'subrides')]
    #[ORM\JoinColumn(name: 'ride_id', referencedColumnName: 'id')]
    #[Groups(['extended-subride-list'])]
    protected ?Ride $ride = null;

    #[ORM\OneToMany(targetEntity: 'SocialNetworkProfile', mappedBy: 'subride', cascade: ['persist', 'remove'])]
    #[Ignore]
    protected Collection $socialNetworkProfiles;

    #[Assert\NotBlank]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['subride-list', 'extended-subride-list'])]
    protected ?string $title = null;

    #[Assert\Length(max: TextLength::DESCRIPTION, maxMessage: TextLength::MESSAGE_TOO_LONG, normalizer: [TextLength::class, 'normalizeLineBreaks'])]
    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['subride-list', 'extended-subride-list'])]
    protected ?string $description = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['subride-list', 'extended-subride-list'])]
    protected ?\DateTime $dateTime = null;

    #[ORM\Column(type: 'datetime', nullable: false)]
    #[Groups(['subride-list', 'extended-subride-list'])]
    protected \DateTime $createdAt;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['subride-list', 'extended-subride-list'])]
    protected ?\DateTime $updatedAt = null;

    #[Assert\NotBlank]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['subride-list', 'extended-subride-list'])]
    protected ?string $location = null;

    #[Assert\Range(min: -90, max: 90)]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['subride-list', 'extended-subride-list'])]
    protected ?float $latitude = null;

    #[Assert\Range(min: -180, max: 180)]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['subride-list', 'extended-subride-list'])]
    protected ?float $longitude = null;

    #[ORM\ManyToOne(targetEntity: 'User', inversedBy: 'subrides')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?User $user = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime();

        $this->socialNetworkProfiles = new ArrayCollection();
    }

    public function __clone()
    {
        $this->setCreatedAt(new \DateTime());
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setTitle(string $title): Subride
    {
        $this->title = $title;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setDescription(?string $description = null): Subride
    {
        $this->description = $description;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    #[SerializedName('timestamp')]
    #[Groups(['subride-list', 'extended-subride-list'])]
    public function getTimestamp(): int
    {
        // dateTime ist Ortszeit der Stadt, gespeichert ohne Umrechnung.
        $timezone = new \DateTimeZone($this->ride?->getCity()?->getTimezone() ?? 'Europe/Berlin');

        return (int) (new \DateTime($this->dateTime->format('Y-m-d H:i:s'), $timezone))->format('U');
    }

    public function setDateTime(\DateTime $dateTime): Subride
    {
        $this->dateTime = $dateTime;

        return $this;
    }

    public function getDateTime(): \DateTime
    {
        return $this->dateTime;
    }

    public function setLocation(string $location): Subride
    {
        $this->location = $location;

        return $this;
    }

    public function getLocation(): ?string
    {
        return $this->location;
    }

    public function setLatitude(float $latitude): Subride
    {
        $this->latitude = $latitude;

        return $this;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLongitude(float $longitude): Subride
    {
        $this->longitude = $longitude;

        return $this;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function setRide(?Ride $ride = null): Subride
    {
        $this->ride = $ride;

        return $this;
    }

    public function getRide(): Ride
    {
        return $this->ride;
    }

    public function setUser(?User $user = null): Subride
    {
        $this->user = $user;

        return $this;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function setCreatedAt(\DateTime $createdAt): Subride
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->createdAt;
    }

    public function setUpdatedAt(?\DateTime $updatedAt = null): Subride
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTime
    {
        return $this->updatedAt;
    }

    public function getTime(): \DateTime
    {
        return $this->dateTime;
    }

    /** @deprecated */
    public function setTime(\DateTime $time): Subride
    {
        $this->dateTime = new \DateTime($this->dateTime->format('Y-m-d') . ' ' . $time->format('H:i:s'));

        return $this;
    }

    public function addSocialNetworkProfile(SocialNetworkProfile $socialNetworkProfile): Subride
    {
        $this->socialNetworkProfiles->add($socialNetworkProfile);

        return $this;
    }

    public function setSocialNetworkProfiles(Collection $socialNetworkProfiles): Subride
    {
        $this->socialNetworkProfiles = $socialNetworkProfiles;

        return $this;
    }

    public function getSocialNetworkProfiles(): Collection
    {
        return $this->socialNetworkProfiles;
    }

    public function removeSocialNetworkProfile(SocialNetworkProfile $socialNetworkProfile): Subride
    {
        $this->socialNetworkProfiles->removeElement($socialNetworkProfile);

        return $this;
    }
}
