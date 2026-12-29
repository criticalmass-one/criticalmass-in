<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\ApiTokenRepository;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiTokenVariant;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Ein API-Token eines Kontos. Gespeichert wird nur der Hash; den Klartext gibt
 * es genau einmal, als Rueckgabe von generate(). Ein Token laeuft nicht ab, es
 * endet nur durch Widerruf.
 *
 * Die Variante bestimmt, ob es schreiben darf oder auch als GET-Parameter gilt,
 * und wie viele Aufrufe am Tag es hat (ApiTokenDailyLimit).
 */
#[ORM\Table(name: 'api_token')]
#[ORM\Entity(repositoryClass: ApiTokenRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_api_token_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_api_token_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_api_token_decided_by', columns: ['decided_by_id'])]
class ApiToken
{
    public const string PREFIX = 'cm_';
    private const int HINT_LENGTH = 9;

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    protected User $user;

    #[Assert\NotBlank(message: 'Bitte gib einen Namen an.')]
    #[Assert\Length(max: 100)]
    #[ORM\Column(name: 'name', type: 'string', length: 100)]
    protected string $name = '';

    #[Assert\NotBlank(message: 'Bitte gib den Zweck an.')]
    #[Assert\Length(max: 1000)]
    #[ORM\Column(name: 'purpose', type: 'text')]
    protected string $purpose = '';

    #[ORM\Column(name: 'token_hash', type: 'string', length: 64)]
    protected string $tokenHash = '';

    #[ORM\Column(name: 'token_hint', type: 'string', length: 16)]
    protected string $tokenHint = '';

    /** @var list<string> */
    #[ORM\Column(name: 'requested_scopes', type: 'json')]
    protected array $requestedScopes = [];

    /** @var list<string> */
    #[ORM\Column(name: 'granted_scopes', type: 'json')]
    protected array $grantedScopes = [];

    #[ORM\Column(name: 'variant', type: 'string', length: 20, enumType: ApiTokenVariant::class, options: ['default' => 'read_write'])]
    protected ApiTokenVariant $variant = ApiTokenVariant::ReadWrite;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    protected \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'decided_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $decidedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'decided_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    protected ?User $decidedBy = null;

    #[ORM\Column(name: 'revoked_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(name: 'last_used_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(User $user)
    {
        $this->user = $user;
        $this->createdAt = new \DateTimeImmutable();
    }

    /**
     * Wuerfelt das Token aus und gibt den Klartext zurueck.
     */
    public function generate(): string
    {
        $plainToken = self::PREFIX . bin2hex(random_bytes(32));

        $this->tokenHash = self::hash($plainToken);
        $this->tokenHint = substr($plainToken, 0, self::HINT_LENGTH);

        return $plainToken;
    }

    /**
     * Ein schneller Hash genuegt: Das Token hat 256 Bit Zufall und laesst sich
     * anders als ein Passwort nicht durchprobieren.
     */
    public static function hash(#[\SensitiveParameter] string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = trim((string) $name);

        return $this;
    }

    public function getPurpose(): string
    {
        return $this->purpose;
    }

    public function setPurpose(?string $purpose): self
    {
        $this->purpose = trim((string) $purpose);

        return $this;
    }

    public function getTokenHint(): string
    {
        return $this->tokenHint;
    }

    /** @return list<ApiScope> */
    #[Assert\Count(min: 1, minMessage: 'Bitte wähle mindestens ein Recht.')]
    public function getRequestedScopes(): array
    {
        return self::toScopes($this->requestedScopes);
    }

    /** @param iterable<ApiScope> $scopes */
    public function setRequestedScopes(iterable $scopes): self
    {
        $this->requestedScopes = self::toValues($scopes);

        return $this;
    }

    public function getVariant(): ApiTokenVariant
    {
        return $this->variant;
    }

    /**
     * Steht mit dem Ausstellen fest; wer es anders braucht, beantragt ein neues Token.
     *
     * @param ApiTokenVariant|null $variant null kommt nur aus einem Formular ohne Auswahl, das die Pruefung ablehnt
     */
    public function setVariant(?ApiTokenVariant $variant): self
    {
        if ('' !== $this->tokenHash) {
            throw new \LogicException('The variant of an issued API token is final.');
        }

        $this->variant = $variant ?? $this->variant;

        return $this;
    }

    #[Assert\Callback]
    public function validateRequestedScopes(ExecutionContextInterface $context): void
    {
        if ($this->getRequestedScopes() !== $this->getGrantableScopes()) {
            $context->buildViolation('Dieses Token darf nur lesen.')
                ->atPath('requestedScopes')
                ->addViolation();
        }
    }

    /**
     * Was von den beantragten Rechten ueberhaupt freigegeben werden kann.
     *
     * @return list<ApiScope>
     */
    public function getGrantableScopes(): array
    {
        return array_values(array_filter(
            $this->getRequestedScopes(),
            fn (ApiScope $scope): bool => $this->variant->permits($scope),
        ));
    }

    /** @return list<ApiScope> */
    public function getGrantedScopes(): array
    {
        return self::toScopes($this->grantedScopes);
    }

    /**
     * Haelt die Entscheidung fest. Freigegeben wird hoechstens, was beantragt und zulaessig ist.
     *
     * @param iterable<ApiScope> $scopes
     */
    public function decide(iterable $scopes, User $administrator): self
    {
        $this->grantedScopes = array_values(array_intersect(self::toValues($scopes), self::toValues($this->getGrantableScopes())));
        $this->decidedAt = new \DateTimeImmutable();
        $this->decidedBy = $administrator;

        return $this;
    }

    public function allows(ApiScope $scope): bool
    {
        return !$this->isRevoked()
            && $this->variant->permits($scope)
            && \in_array($scope->value, $this->grantedScopes, true);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getDecidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function getDecidedBy(): ?User
    {
        return $this->decidedBy;
    }

    public function isPending(): bool
    {
        return null === $this->decidedAt && !$this->isRevoked();
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function revoke(): self
    {
        $this->revokedAt ??= new \DateTimeImmutable();

        return $this;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    /**
     * @param list<string> $values
     *
     * @return list<ApiScope>
     */
    private static function toScopes(array $values): array
    {
        return array_values(array_filter(array_map(ApiScope::tryFrom(...), $values)));
    }

    /**
     * @param iterable<ApiScope> $scopes
     *
     * @return list<string>
     */
    private static function toValues(iterable $scopes): array
    {
        $values = [];

        foreach ($scopes as $scope) {
            $values[] = $scope->value;
        }

        return array_values(array_unique($values));
    }
}
