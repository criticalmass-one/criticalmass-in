<?php declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table(name: 'ride_estimate')]
#[ORM\Entity(repositoryClass: 'App\Repository\RideEstimateRepository')]
#[ORM\Index(fields: ['dateTime'], name: 'ride_estimate_date_time_index')]
class RideEstimate
{
    /**
     * Obergrenze einer einzelnen Schaetzung (F12). Die Spalte ist ein smallint
     * (bis 32767), alles darueber endete als Datenbankfehler mit 500. Keine Critical
     * Mass in der Datenbank kam auch nur in die Naehe; eine Schaetzung darueber
     * verschiebt nur den Mittelwert.
     */
    public const int MAX_ESTIMATED_PARTICIPANTS = 30000;

    /** Quelle einer Schaetzung, die ohne Konto auf der Webseite abgegeben wurde. */
    public const string SOURCE_GUEST = 'guest';

    /** Gewicht einer Gast-Schaetzung im Mittelwert; alle anderen zaehlen 1. */
    private const float GUEST_WEIGHT = 0.5;

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[Groups(['estimate'])]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: 'User', fetch: 'LAZY')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?User $user = null;

    #[ORM\ManyToOne(targetEntity: 'Ride', inversedBy: 'estimates', fetch: 'LAZY')]
    #[ORM\JoinColumn(name: 'ride_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Ride $ride = null;

    #[ORM\OneToOne(targetEntity: 'Track', inversedBy: 'rideEstimate', cascade: ['persist'], fetch: 'LAZY')]
    #[ORM\JoinColumn(name: 'track_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Track $track = null;

    #[Assert\Range(min: -90, max: 90)]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['estimate'])]
    protected ?float $latitude = null;

    #[Assert\Range(min: -180, max: 180)]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['estimate'])]
    protected ?float $longitude = null;

    #[Assert\Regex('/^([0-9]{1,6})$/')]
    #[Assert\Range(min: 0, max: self::MAX_ESTIMATED_PARTICIPANTS, notInRangeMessage: 'Bitte gib eine Teilnehmerzahl zwischen {{ min }} und {{ max }} an.')]
    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Groups(['estimate'])]
    protected ?int $estimatedParticipants = null;

    #[Assert\Regex('/^([0-9]{1,2})([\.,]*)([0-9]{0,5})$/')]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['estimate'])]
    protected ?float $estimatedDistance = null;

    #[Assert\Regex('/^([0-9]{1,2})([\.,]*)([0-9]{0,4})$/')]
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['estimate'])]
    protected ?float $estimatedDuration = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['estimate'])]
    protected ?\DateTime $dateTime = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['estimate'])]
    protected ?\DateTime $createdAt = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['estimate'])]
    protected ?string $source = null;

    public function __construct()
    {
        $this->dateTime = new \DateTime();
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEstimatedParticipants(): ?int
    {
        return $this->estimatedParticipants;
    }

    public function setEstimatedParticipants(?int $estimatedParticipants = null): RideEstimate
    {
        $this->estimatedParticipants = $estimatedParticipants;

        return $this;
    }

    public function getEstimatedDistance(): ?float
    {
        return $this->estimatedDistance;
    }

    public function setEstimatedDistance(?float $estimatedDistance = null): RideEstimate
    {
        $this->estimatedDistance = $estimatedDistance;

        return $this;
    }

    public function getEstimatedDuration(): ?float
    {
        return $this->estimatedDuration;
    }

    public function setEstimatedDuration(?float $estimatedDuration = null): RideEstimate
    {
        $this->estimatedDuration = $estimatedDuration;

        return $this;
    }

    public function getDateTime(): \DateTime
    {
        return $this->dateTime;
    }

    public function setDateTime(\DateTime $dateTime): RideEstimate
    {
        $this->dateTime = $dateTime;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user = null): RideEstimate
    {
        $this->user = $user;

        return $this;
    }

    public function getRide(): ?Ride
    {
        return $this->ride;
    }

    #[Groups(['estimate'])]
    #[SerializedName('ride_id')]
    public function getRideId(): ?int
    {
        return $this->ride?->getId();
    }

    public function setRide(?Ride $ride = null): RideEstimate
    {
        $this->ride = $ride;

        return $this;
    }

    public function getTrack(): ?Track
    {
        return $this->track;
    }

    public function setTrack(?Track $track = null): RideEstimate
    {
        $this->track = $track;

        return $this;
    }

    public function setLatitude(?float $latitude = null): RideEstimate
    {
        $this->latitude = $latitude;

        return $this;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLongitude(?float $longitude = null): RideEstimate
    {
        $this->longitude = $longitude;

        return $this;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTime $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    #[Ignore]
    public function getWeight(): float
    {
        return self::SOURCE_GUEST === $this->source && null === $this->user ? self::GUEST_WEIGHT : 1.0;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): self
    {
        $this->source = $source;

        return $this;
    }
}
