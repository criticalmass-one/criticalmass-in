<?php declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'participation')]
#[ORM\UniqueConstraint(name: 'participation_user_ride_unique', columns: ['user_id', 'ride_id'], options: ['where' => '(duplicate = false)'])]
#[ORM\Entity(repositoryClass: 'App\Repository\ParticipationRepository')]
class Participation
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: 'Ride', inversedBy: 'participations')]
    #[ORM\JoinColumn(name: 'ride_id', referencedColumnName: 'id')]
    protected ?Ride $ride = null;

    #[ORM\ManyToOne(targetEntity: 'User', inversedBy: 'participations')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    protected ?User $user = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    protected ?\DateTime $dateTime = null;

    #[ORM\Column(type: 'boolean', nullable: true)]
    protected ?bool $goingYes = true;

    #[ORM\Column(type: 'boolean', nullable: true)]
    protected ?bool $goingMaybe = true;

    #[ORM\Column(type: 'boolean', nullable: true)]
    protected ?bool $goingNo = true;

    /**
     * Mehrfachzeilen desselben Kontos zu derselben Tour aus der Zeit vor dem
     * Unique-Index. Sie bleiben erhalten, zaehlen aber nirgends mit.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $duplicate = false;

    public function __construct()
    {
        $this->dateTime = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDateTime(): \DateTime
    {
        return $this->dateTime;
    }

    public function setDateTime($dateTime): Participation
    {
        $this->dateTime = $dateTime;

        return $this;
    }

    public function getGoingYes(): bool
    {
        return $this->goingYes ?? true;
    }

    public function setGoingYes(bool $goingYes): Participation
    {
        $this->goingYes = $goingYes;

        return $this;
    }

    public function getGoingMaybe(): bool
    {
        return $this->goingMaybe ?? true;
    }

    public function setGoingMaybe(bool $goingMaybe): Participation
    {
        $this->goingMaybe = $goingMaybe;

        return $this;
    }

    public function getGoingNo(): bool
    {
        return $this->goingNo ?? true;
    }

    public function setGoingNo(bool $goingNo): Participation
    {
        $this->goingNo = $goingNo;

        return $this;
    }

    public function isDuplicate(): bool
    {
        return $this->duplicate;
    }

    public function setDuplicate(bool $duplicate): Participation
    {
        $this->duplicate = $duplicate;

        return $this;
    }

    public function getRide(): ?Ride
    {
        return $this->ride;
    }

    public function setRide(?Ride $ride = null): Participation
    {
        $this->ride = $ride;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user = null): Participation
    {
        $this->user = $user;

        return $this;
    }
}
