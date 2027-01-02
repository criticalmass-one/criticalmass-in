<?php declare(strict_types=1);

namespace App\Entity;

use App\Validator\Constraint\SafeImage;
use App\EntityInterface\PhotoInterface;
use App\EntityInterface\RouteableInterface;
use App\EntityInterface\SocialNetworkProfileAble;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Security\Core\User\LegacyPasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use App\Validator\Constraint\AvailableUsername;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

#[Vich\Uploadable]
// 'user' ist in PostgreSQL ein reserviertes Wort und wird von Doctrine nicht
// automatisch gequotet; jedes rohe SQL auf dieser Tabelle waere dort eine Falle.
#[ORM\Table(name: 'app_user')]
#[ORM\Entity(repositoryClass: 'App\Repository\UserRepository')]
#[ORM\HasLifecycleCallbacks]
#[AvailableUsername]
class User implements SocialNetworkProfileAble, RouteableInterface, PhotoInterface, UserInterface, LegacyPasswordAuthenticatedUserInterface
{
    public const string DEFAULT_USERNAME = 'anonymous cyclist';

    /**
     * Vorsatz der Ersatzkennung fuer Konten ohne E-Mail-Adresse (siehe
     * getUserIdentifier()). Ohne '@' kann sie nie eine Adresse sein.
     */
    public const string ACCOUNT_IDENTIFIER_PREFIX = 'account:';

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[Groups(['timelapse', 'post-list'])]
    protected ?int $id = null;

    /**
     * jsonb statt json: PostgreSQL kennt fuer den Typ json keinen
     * Gleichheitsoperator, weshalb dort schon ein schlichtes SELECT DISTINCT
     * ueber diese Tabelle scheitert — etwa beim Ermitteln der Abonnenten eines
     * Themas. jsonb hat einen. Unter MySQL bleibt die Angabe folgenlos.
     */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    #[Ignore]
    private ?array $roles = [];

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Ignore]
    private ?string $email = null;

    // Pflicht, Laenge und „keine Url“ prueft UsernameType, damit ein alter Name die
    // uebrigen Formulare des Profils nicht sperrt.
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['timelapse', 'post-list'])]
    protected ?string $username = null;

    #[ORM\OneToMany(targetEntity: 'Track', mappedBy: 'user', cascade: ['persist', 'remove'])]
    #[Ignore]
    protected Collection $tracks;

    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Groups(['timelapse'])]
    protected ?int $colorRed = 0;

    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Groups(['timelapse'])]
    protected ?int $colorGreen = 0;

    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Groups(['timelapse'])]
    protected ?int $colorBlue = 0;

    #[ORM\Column(type: 'boolean', nullable: true, options: ['default' => 0])]
    #[Ignore]
    protected ?bool $blurGalleries = false;

    #[ORM\Column(type: 'boolean', nullable: true, options: ['default' => 0])]
    #[Ignore]
    protected ?bool $enabled = false;

    #[ORM\OneToMany(targetEntity: 'Participation', mappedBy: 'user')]
    #[Ignore]
    protected Collection $participations;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Ignore]
    protected ?\DateTime $updatedAt = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Ignore]
    protected ?\DateTime $createdAt = null;

    #[ORM\Column(name: 'last_login', type: 'datetime', nullable: true)]
    #[Ignore]
    protected ?\DateTime $lastLogin = null;

    /**
     * Zufallswert, der sich bei sicherheitsrelevanten Kontoaenderungen erneuert
     * (Mailwechsel, Passkey geloescht, OAuth getrennt, „Auf anderen Geraeten
     * abmelden“). Er steckt in der Signatur der Remember-me-Cookies und steht als
     * Passwort in der Sitzung: Danach gilt kein altes Cookie und keine andere
     * Sitzung mehr. Neue Konten bekommen ihn beim Anlegen; bei aelteren ist er
     * NULL, bis er das erste Mal erneuert wird.
     */
    #[ORM\Column(name: 'security_stamp', type: 'string', length: 64, nullable: true)]
    #[Ignore]
    private ?string $securityStamp = null;

    /**
     * Seit wann das Konto gesperrt ist, NULL: nicht gesperrt. Geprueft vom
     * BlockedAccountChecker, gesetzt mit criticalmass:user:block. Nicht mit
     * $enabled verwechseln, das jede Anmeldung wieder einschaltet.
     */
    #[ORM\Column(name: 'blocked_at', type: 'datetime_immutable', nullable: true)]
    #[Ignore]
    private ?\DateTimeImmutable $blockedAt = null;

    #[ORM\Column(name: 'facebook_id', type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $facebookId = null;

    #[ORM\Column(name: 'facebook_access_token', type: 'text', nullable: true)]
    #[Ignore]
    protected ?string $facebookAccessToken = null;

    #[ORM\Column(name: 'strava_id', type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $stravaId = null;

    #[ORM\Column(name: 'strava_access_token', type: 'text', nullable: true)]
    #[Ignore]
    protected ?string $stravaAccessToken = null;

    #[ORM\OneToMany(targetEntity: 'CityCycle', mappedBy: 'city', cascade: ['persist', 'remove'])]
    #[Ignore]
    protected Collection $cycles;

    #[Vich\UploadableField(mapping: 'user_photo', fileNameProperty: 'imageName', size: 'imageSize', mimeType: 'imageMimeType')]
    #[Assert\File(maxSize: '30M', mimeTypes: ['image/jpeg', 'image/png', 'image/gif', 'image/webp'])]
    #[SafeImage]
    #[Ignore]
    protected ?File $imageFile = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['timelapse'])]
    protected ?string $imageName = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Ignore]
    protected ?int $imageSize = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Ignore]
    protected ?string $imageMimeType = null;

    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    #[Ignore]
    protected bool $ownProfilePhoto = false;

    /**
     * Der Hauptschalter für Forums-Benachrichtigungen. Steht er aus, bleiben die
     * Abonnements bestehen, es geht nur keine Mail mehr raus.
     */
    #[ORM\Column(name: 'forum_notifications', type: 'boolean', options: ['default' => 1])]
    #[Ignore]
    protected bool $forumNotifications = true;

    /**
     * Mitgefuehrter Zaehler der Forenbeitraege. Ihn bei jeder Beitragsanzeige neu zu
     * zaehlen hiesse eine Abfrage pro Beitrag auf einer Seite mit zwanzig davon.
     */
    #[ORM\Column(name: 'forum_post_count', type: 'integer', options: ['default' => 0])]
    #[Ignore]
    protected int $forumPostCount = 0;

    /**
     * null: nie gewählt, dann gilt das Cookie (App\Design\DesignChoice).
     */
    #[ORM\Column(name: 'design_v2', type: 'boolean', nullable: true)]
    #[Ignore]
    protected ?bool $designV2 = null;

    #[ORM\OneToMany(targetEntity: 'App\Entity\SocialNetworkProfile', mappedBy: 'createdBy')]
    #[Ignore]
    private Collection $socialNetworkProfiles;

    #[ORM\OneToMany(targetEntity: 'App\Entity\TrackImportCandidate', mappedBy: 'user', orphanRemoval: true)]
    #[Ignore]
    private Collection $trackImportCandidates;

    /**
     * Stabile Kennung für WebAuthn. Bewusst nicht die E-Mail-Adresse: die lässt sich im
     * Profil jederzeit ändern, und mit ihr als User-Handle wären danach alle Passkeys
     * dieses Kontos unbrauchbar.
     */
    #[ORM\Column(type: 'string', length: 36, unique: true, nullable: true)]
    #[Ignore]
    private ?string $webauthnUserHandle = null;

    public function __construct()
    {
        $this->colorRed = random_int(0, 255);
        $this->colorGreen = random_int(0, 255);
        $this->colorBlue = random_int(0, 255);
        $this->createdAt = new \DateTime();
        // Doctrine ruft den Konstruktor beim Laden nicht auf: Bestehende Konten ohne
        // Stempel behalten ihre Cookies und Sitzungen.
        $this->renewSecurityStamp();

        $this->tracks = new ArrayCollection();
        $this->participations = new ArrayCollection();
        $this->socialNetworkProfiles = new ArrayCollection();
        $this->trackImportCandidates = new ArrayCollection();
    }

    public static function forEmail(string $email): self
    {
        return (new self())->setEmail($email)->setUsername(self::DEFAULT_USERNAME);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): User
    {
        $this->id = $id;

        return $this;
    }


    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(string $username): self
    {
        $this->username = $username;

        return $this;
    }

    /**
     * Kennung des Kontos fuer Symfony Security (Sitzung, Remember-me, Passkey,
     * Login-Drosselung). In OAuth2-Tokens steht sie nicht, siehe TokenSubject.
     *
     * In der Regel die E-Mail-Adresse. Konten, die per Facebook oder Strava ohne
     * Adresse angelegt wurden, haben keine; Symfony lehnt eine leere Kennung ab
     * („Empty user identifier“), solche Konten kaemen also nicht mehr hinein.
     * Sie bekommen deshalb `account:<WebAuthn-User-Handle>`: eindeutig (die
     * Spalte ist unique), stabil (der Handle aendert sich nie) und nicht zu
     * erraten (UUID v4). Der Handle wird bei Bedarf hier erzeugt; gespeichert
     * wird er mit dem naechsten flush (UserProvider tut das bei der Anmeldung).
     *
     * Die Kennung ist vertraulich: Sie enthaelt die Adresse oder den Handle und
     * darf in keiner API-Antwort auftauchen.
     *
     * @see UserInterface
     */
    #[Ignore]
    public function getUserIdentifier(): string
    {
        if ($this->hasMailLogin()) {
            return (string) $this->email;
        }

        return self::ACCOUNT_IDENTIFIER_PREFIX.$this->ensureWebauthnUserHandle();
    }

    /**
     * Ob eine Kennung die Ersatzkennung eines Kontos ohne Adresse ist. Adressen
     * enthalten immer ein '@', Ersatzkennungen nie.
     */
    public static function isAccountIdentifier(string $identifier): bool
    {
        return str_starts_with($identifier, self::ACCOUNT_IDENTIFIER_PREFIX) && !str_contains($identifier, '@');
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_USER
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    public function setRoles(array $roles = []): self
    {
        $this->roles = $roles;

        return $this;
    }

    #[Ignore]
    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles);
    }

    public function getColorRed(): int
    {
        return $this->colorRed ?? 0;
    }

    public function setColorRed(int $colorRed): User
    {
        $this->colorRed = $colorRed;

        return $this;
    }

    public function getColorGreen(): int
    {
        return $this->colorGreen ?? 0;
    }

    public function setColorGreen(int $colorGreen): User
    {
        $this->colorGreen = $colorGreen;

        return $this;
    }

    public function getColorBlue(): int
    {
        return $this->colorBlue ?? 0;
    }

    public function setColorBlue(int $colorBlue): User
    {
        $this->colorBlue = $colorBlue;

        return $this;
    }

    /**
     * Uebernimmt nur Farben der Form #rrggbb; alles andere laesst die Farbe, wie sie ist.
     * Die Meldung dazu gibt ProfileColorType aus.
     */
    public function setColor(?string $color): User
    {
        if (1 !== preg_match('/^#[0-9a-f]{6}$/iD', (string) $color)) {
            return $this;
        }

        [$this->colorRed, $this->colorGreen, $this->colorBlue] = sscanf((string) $color, '#%02x%02x%02x');

        return $this;
    }

    public function getColor(): ?string
    {
        return sprintf('#%02x%02x%02x', $this->colorRed, $this->colorGreen, $this->colorBlue);
    }

    /**
     * @deprecated
     */
    #[Ignore]
    public function equals(User $user): bool
    {
        return $user->getId() == $this->getId();
    }

    public function addTrack(Track $track): User
    {
        $this->tracks->add($track);

        return $this;
    }

    public function removeTrack(Track $tracks): User
    {
        $this->tracks->removeElement($tracks);

        return $this;
    }

    public function getTracks(): Collection
    {
        return $this->tracks;
    }

    public function getCreatedAt(): ?\DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTime $createdAt): User
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTime $updatedAt): User
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    #[ORM\PrePersist]
    public function prePersist(): User
    {
        $this->createdAt = new \DateTime();
        $this->updatedAt = new \DateTime();

        return $this;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): User
    {
        $this->updatedAt = new \DateTime();

        return $this;
    }

    public function addParticipation(Participation $participation): User
    {
        $this->participations->add($participation);

        return $this;
    }

    public function removeParticipation(Participation $participation): User
    {
        $this->participations->removeElement($participation);

        return $this;
    }

    public function getParticipations(): Collection
    {
        return $this->participations;
    }

    public function setStravaId(?string $stravaId): User
    {
        $this->stravaId = $stravaId;

        return $this;
    }

    public function getStravaId(): ?string
    {
        return $this->stravaId;
    }

    public function setStravaAccessToken(?string $stravaAccessToken): User
    {
        $this->stravaAccessToken = $stravaAccessToken;

        return $this;
    }

    public function getStravaAccessToken(): ?string
    {
        return $this->stravaAccessToken;
    }

    public function setFacebookId(?string $facebookId): User
    {
        $this->facebookId = $facebookId;

        return $this;
    }

    public function getFacebookId(): ?string
    {
        return $this->facebookId;
    }

    public function setFacebookAccessToken(?string $facebookAccessToken): User
    {
        $this->facebookAccessToken = $facebookAccessToken;

        return $this;
    }

    public function getFacebookAccessToken(): ?string
    {
        return $this->facebookAccessToken;
    }

    public function setBlurGalleries(bool $blurGalleries): User
    {
        $this->blurGalleries = $blurGalleries;

        return $this;
    }

    public function getBlurGalleries(): bool
    {
        return $this->blurGalleries ?? false;
    }

    /** Ob der Anmeldelink per Mail das Konto erreicht. */
    #[Ignore]
    public function hasMailLogin(): bool
    {
        return null !== $this->email && str_contains($this->email, '@');
    }

    #[Ignore]
    public function isOauthAccount(): bool
    {
        return $this->stravaId || $this->facebookId;
    }

    #[Ignore]
    public function isFacebookAccount(): bool
    {
        return $this->facebookId !== null;
    }

    #[Ignore]
    public function isStravaAccount(): bool
    {
        return $this->stravaId !== null;
    }

    public function addCycle(CityCycle $cityCycle): User
    {
        $this->cycles->add($cityCycle);

        return $this;
    }

    public function setCycles(Collection $cityCycles): User
    {
        $this->cycles = $cityCycles;

        return $this;
    }

    public function getCycles(): Collection
    {
        return $this->cycles;
    }

    public function removeCycle(CityCycle $cityCycle): User
    {
        $this->cycles->removeElement($cityCycle);

        return $this;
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

    public function hasOwnProfilePhoto(): bool
    {
        return $this->ownProfilePhoto;
    }

    public function setOwnProfilePhoto(bool $ownProfilePhoto): User
    {
        $this->ownProfilePhoto = $ownProfilePhoto;

        return $this;
    }

    /**
     * @return Collection|SocialNetworkProfile[]
     */
    public function getSocialNetworkProfiles(): Collection
    {
        return $this->socialNetworkProfiles;
    }

    public function addSocialNetworkProfile(SocialNetworkProfile $socialNetworkProfile): self
    {
        if (!$this->socialNetworkProfiles->contains($socialNetworkProfile)) {
            $this->socialNetworkProfiles[] = $socialNetworkProfile;
            $socialNetworkProfile->setCreatedBy($this);
        }

        return $this;
    }

    public function removeSocialNetworkProfile(SocialNetworkProfile $socialNetworkProfile): self
    {
        if ($this->socialNetworkProfiles->contains($socialNetworkProfile)) {
            $this->socialNetworkProfiles->removeElement($socialNetworkProfile);
            // set the owning side to null (unless already changed)
            if ($socialNetworkProfile->getCreatedBy() === $this) {
                $socialNetworkProfile->setCreatedBy(null);
            }
        }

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
            $trackImportCandidate->setUser($this);
        }

        return $this;
    }

    public function removeTrackImportCandidate(TrackImportCandidate $trackImportCandidate): self
    {
        if ($this->trackImportCandidates->contains($trackImportCandidate)) {
            $this->trackImportCandidates->removeElement($trackImportCandidate);
            // set the owning side to null (unless already changed)
            if ($trackImportCandidate->getUser() === $this) {
                $trackImportCandidate->setUser(null);
            }
        }

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): User
    {
        $this->email = $email;

        return $this;
    }

    #[Ignore]
    public function getSalt(): string
    {
        return '';
    }

    public function setSalt(string $salt): self
    {
        return $this;
    }

    /**
     * Konten haben kein Passwort. Symfony vergleicht beim Auffrischen der Sitzung
     * aber das Passwort des gespeicherten mit dem des frisch geladenen Kontos
     * (ContextListener::hasUserChanged()) — deshalb steht hier der
     * Sicherheitsstempel: Erneuert er sich, enden alle anderen Sitzungen.
     */
    #[Ignore]
    public function getPassword(): string
    {
        return $this->securityStamp ?? '';
    }

    public function setPassword(string $password): self
    {
        return $this;
    }

    #[Ignore]
    public function getSecurityStamp(): ?string
    {
        return $this->securityStamp;
    }

    public function renewSecurityStamp(): self
    {
        $this->securityStamp = bin2hex(random_bytes(32));

        return $this;
    }

    /**
     * Signatur der Remember-me-Cookies (security.yaml). Solange der Stempel nie
     * erneuert wurde, ist das genau die Adresse — so bleiben die Cookies von vor
     * der Einfuehrung des Stempels gueltig.
     */
    #[Ignore]
    public function getRememberMeFingerprint(): string
    {
        // Bei Konten mit Adresse ist die Kennung die Adresse, die Fingerabdruecke
        // bisheriger Cookies bleiben also gleich. Konten ohne Adresse binden das
        // Cookie an ihre Ersatzkennung; bekommen sie eine Adresse, endet es.
        $identifier = $this->getUserIdentifier();

        return null === $this->securityStamp ? $identifier : $identifier."\n".$this->securityStamp;
    }

    /**
     * Signatur der Anmeldelinks (security.yaml): wie bei den Cookies, ein erneuerter
     * Stempel beendet also auch offene Links. Fuer eine Adresse ohne Konto gibt es
     * noch keinen Stempel, dort steht nur die Adresse.
     */
    #[Ignore]
    public function getLoginLinkFingerprint(): string
    {
        return null === $this->id ? $this->getUserIdentifier() : $this->getRememberMeFingerprint();
    }

    public function isEnabled(): bool
    {
        return $this->enabled ?? false;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    #[Ignore]
    public function getBlockedAt(): ?\DateTimeImmutable
    {
        return $this->blockedAt;
    }

    public function setBlockedAt(?\DateTimeImmutable $blockedAt): self
    {
        $this->blockedAt = $blockedAt;

        return $this;
    }

    #[Ignore]
    public function isBlocked(): bool
    {
        return null !== $this->blockedAt;
    }

    #[Ignore]
    public function getWebauthnUserHandle(): ?string
    {
        return $this->webauthnUserHandle;
    }

    /**
     * Gibt den WebAuthn-User-Handle zurueck und erzeugt ihn, falls das Konto noch
     * keinen hat. Speichern muss der Aufrufer (flush).
     */
    public function ensureWebauthnUserHandle(): string
    {
        return $this->webauthnUserHandle ??= Uuid::v4()->toRfc4122();
    }

    public function setWebauthnUserHandle(?string $webauthnUserHandle): self
    {
        $this->webauthnUserHandle = $webauthnUserHandle;

        return $this;
    }

    public function getLastLogin(): ?\DateTime
    {
        return $this->lastLogin;
    }

    public function setLastLogin(?\DateTime $lastLogin = null): self
    {
        $this->lastLogin = $lastLogin;

        return $this;
    }

    public function wantsForumNotifications(): bool
    {
        return $this->forumNotifications;
    }

    public function setForumNotifications(bool $forumNotifications): User
    {
        $this->forumNotifications = $forumNotifications;

        return $this;
    }

    public function getDesignV2(): ?bool
    {
        return $this->designV2;
    }

    public function setDesignV2(?bool $designV2): User
    {
        $this->designV2 = $designV2;

        return $this;
    }

    public function getForumPostCount(): int
    {
        return $this->forumPostCount;
    }

    public function setForumPostCount(int $forumPostCount): User
    {
        $this->forumPostCount = max(0, $forumPostCount);

        return $this;
    }

    public function incForumPostCount(): User
    {
        ++$this->forumPostCount;

        return $this;
    }

    public function decForumPostCount(): User
    {
        $this->forumPostCount = max(0, $this->forumPostCount - 1);

        return $this;
    }

    /**
     * Ein schlichter Rang aus der Beitragszahl — wie in klassischen Foren.
     */
    public function getForumRank(): string
    {
        return match (true) {
            $this->forumPostCount >= 500 => 'Urgestein',
            $this->forumPostCount >= 100 => 'Stammgast',
            $this->forumPostCount >= 10 => 'Mitglied',
            default => 'Neuling',
        };
    }
}
