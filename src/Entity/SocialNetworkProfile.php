<?php declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table(name: 'social_network_profile')]
#[ORM\Entity(repositoryClass: 'App\Repository\SocialNetworkProfileRepository')]
class SocialNetworkProfile
{
    /** Abrufstatus und Feeds-ID: nur fuer Dienst-Token und Tokens mit socialnetwork:read. */
    public const string INTERNAL_GROUP = 'socialnetwork-profile-internal';

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[Groups(['ride-list', 'ride-details', 'socialnetwork-profile'])]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: 'User', inversedBy: 'socialNetworkProfiles')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?User $user = null;

    #[ORM\ManyToOne(targetEntity: 'City', inversedBy: 'socialNetworkProfiles')]
    #[ORM\JoinColumn(name: 'city_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?City $city = null;

    #[ORM\ManyToOne(targetEntity: 'Ride', inversedBy: 'socialNetworkProfiles')]
    #[ORM\JoinColumn(name: 'ride_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Ride $ride = null;

    #[ORM\ManyToOne(targetEntity: 'Subride', inversedBy: 'socialNetworkProfiles')]
    #[ORM\JoinColumn(name: 'subride_id', referencedColumnName: 'id')]
    #[Ignore]
    protected ?Subride $subride = null;

    #[Assert\NotBlank]
    #[ORM\Column(type: 'string', length: 255)]
    #[Groups(['ride-list', 'ride-details', 'api-write', 'socialnetwork-profile'])]
    protected ?string $identifier = null;

    #[Assert\NotBlank]
    #[ORM\Column(type: 'string', length: 255)]
    #[Groups(['ride-list', 'ride-details', 'api-write', 'socialnetwork-profile'])]
    protected ?string $network = null;

    #[ORM\Column(type: 'boolean')]
    #[Ignore]
    protected bool $enabled = true;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['ride-list', 'socialnetwork-profile'])]
    private ?\DateTime $createdAt = null;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\User', inversedBy: 'socialNetworkProfiles')]
    #[Ignore]
    private ?User $createdBy = null;

    #[ORM\Column(type: 'boolean')]
    #[Groups(['ride-list', 'api-write', 'socialnetwork-profile'])]
    protected bool $autoPublish = true;

    #[ORM\Column(type: 'datetime', nullable: true)]
    // Abrufstatus und Feeds-Verknuepfung gehen nur an Aufrufer mit Dienst-Token
    // oder einem API-Token mit socialnetwork:read hinaus, nie in Tour- und
    // Stadtlisten und nie an anonyme Leser (F3).
    #[Groups([self::INTERNAL_GROUP])]
    protected ?\DateTime $lastFetchSuccessDateTime = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups([self::INTERNAL_GROUP])]
    protected ?\DateTime $lastFetchFailureDateTime = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups([self::INTERNAL_GROUP])]
    protected ?string $lastFetchFailureError = null;

    #[ORM\Column(type: 'boolean')]
    #[Groups(['ride-list', 'api-write', 'socialnetwork-profile'])]
    protected $autoFetch = true;

    // feeds liest additional_data beim Profil-Import ohne Token und setzt das
    // Feld auf null, wenn es fehlt. Deshalb bleibt es in den (aktiven) Profilen
    // der socialnetwork-profiles-Endpunkte oeffentlich, aber nicht in Listen.
    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['socialnetwork-profile'])]
    protected $additionalData;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups([self::INTERNAL_GROUP])]
    protected ?int $feedsProfileId = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): SocialNetworkProfile
    {
        $this->id = $id;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user = null): SocialNetworkProfile
    {
        $this->user = $user;

        return $this;
    }

    public function getCity(): ?City
    {
        return $this->city;
    }

    #[SerializedName('city_id')]
    #[Groups(['ride-list', 'ride-details', 'socialnetwork-profile'])]
    public function getCityId(): ?int
    {
        return $this->city?->getId();
    }

    public function setCity(?City $city = null): SocialNetworkProfile
    {
        $this->city = $city;

        return $this;
    }

    public function getRide(): ?Ride
    {
        return $this->ride;
    }

    public function setRide(?Ride $ride = null): SocialNetworkProfile
    {
        $this->ride = $ride;

        return $this;
    }

    public function getSubride(): ?Subride
    {
        return $this->subride;
    }

    public function setSubride(?Subride $subride = null): SocialNetworkProfile
    {
        $this->subride = $subride;

        return $this;
    }

    public function getIdentifier(): ?string
    {
        return $this->identifier;
    }

    public function setIdentifier(string $identifier): SocialNetworkProfile
    {
        $this->identifier = $identifier;

        return $this;
    }

    /**
     * Die Kennung als Adresse, auf die ein Verweis zeigen darf -- oder null.
     *
     * Die Kennung ist ein freies Textfeld, das jedes angemeldete Konto fuellen
     * kann, und sie landete bisher unveraendert im href. Das ging auf zwei
     * Arten schief:
     *
     *   "facebook.com/Critical Mass Kaiserslautern" (ohne Schema) las der
     *   Browser als relativen Pfad und landete auf
     *   criticalmass.in/kaiserslautern/facebook.com/... -- ein 404 auf der
     *   Stadt- und der Tourseite. Sechs solcher Verweise standen live.
     *
     *   Schwerer wiegt, was nicht drinstand: "javascript:..." haette Twig
     *   anstandslos in den href geschrieben. Autoescaping hilft dort nicht,
     *   weil an so einer Zeichenkette nichts zu escapen ist -- ein Klick
     *   fuehrt Code im Namen der lesenden Person aus.
     *
     * Deshalb entscheidet nicht mehr das Template, sondern diese Methode: nur
     * http und https, und nur mit einem Rechnernamen dahinter. Alles andere
     * ergibt null, und die Vorlagen zeigen dann Text statt eines Verweises.
     */
    #[Groups(['socialnetwork-profile'])]
    public function getSafeUrl(): ?string
    {
        if (null === $this->identifier) {
            return null;
        }

        $adresse = trim($this->identifier);

        if ('' === $adresse) {
            return null;
        }

        $teile = parse_url($adresse);

        if (false === $teile || !isset($teile['scheme'], $teile['host'])) {
            return null;
        }

        if (!in_array(strtolower($teile['scheme']), ['http', 'https'], true)) {
            return null;
        }

        return '' === $teile['host'] ? null : $adresse;
    }

    public function getNetwork(): ?string
    {
        return $this->network;
    }

    public function setNetwork($network): SocialNetworkProfile
    {
        $this->network = $network;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): SocialNetworkProfile
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTimeInterface $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?User $createdBy): self
    {
        $this->createdBy = $createdBy;

        return $this;
    }

    public function isAutoPublish(): bool
    {
        return $this->autoPublish;
    }

    public function setAutoPublish(bool $autoPublish): SocialNetworkProfile
    {
        $this->autoPublish = $autoPublish;

        return $this;
    }

    public function getLastFetchSuccessDateTime(): ?\DateTimeInterface
    {
        return $this->lastFetchSuccessDateTime;
    }

    public function setLastFetchSuccessDateTime(?\DateTimeInterface $lastFetchSuccessDateTime): self
    {
        $this->lastFetchSuccessDateTime = $lastFetchSuccessDateTime;

        return $this;
    }

    public function getLastFetchFailureDateTime(): ?\DateTimeInterface
    {
        return $this->lastFetchFailureDateTime;
    }

    public function setLastFetchFailureDateTime(?\DateTimeInterface $lastFetchFailureDateTime): self
    {
        $this->lastFetchFailureDateTime = $lastFetchFailureDateTime;

        return $this;
    }

    public function getLastFetchFailureError(): ?string
    {
        return $this->lastFetchFailureError;
    }

    public function setLastFetchFailureError(?string $lastFetchFailureError): self
    {
        $this->lastFetchFailureError = $lastFetchFailureError;

        return $this;
    }

    public function getAutoFetch(): ?bool
    {
        return $this->autoFetch;
    }

    public function setAutoFetch(bool $autoFetch): self
    {
        $this->autoFetch = $autoFetch;

        return $this;
    }

    public function getAdditionalData(): ?array
    {
        return (array)json_decode($this->additionalData ?? '{}');
    }

    public function setAdditionalData(?array $additionalData): self
    {
        $this->additionalData = json_encode($additionalData);

        return $this;
    }

    public function getFeedsProfileId(): ?int
    {
        return $this->feedsProfileId;
    }

    public function setFeedsProfileId(?int $feedsProfileId): self
    {
        $this->feedsProfileId = $feedsProfileId;

        return $this;
    }
}
