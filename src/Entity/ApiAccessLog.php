<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\ApiAccessLogRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein einzelner Zugriff mit einem API-Token. Geschrieben wird per SQL im
 * ApiAccessLogger. Alte Eintraege entfernt nur criticalmass:api:purge-access-log,
 * ohne festgelegte Frist bleiben sie stehen (siehe Datenschutzerklaerung).
 */
#[ORM\Table(name: 'api_access_log')]
#[ORM\Entity(repositoryClass: ApiAccessLogRepository::class, readOnly: true)]
#[ORM\Index(name: 'idx_api_access_log_token_created', columns: ['api_token_id', 'created_at'])]
class ApiAccessLog
{
    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    protected int|string|null $id = null;

    #[ORM\ManyToOne(targetEntity: ApiToken::class)]
    #[ORM\JoinColumn(name: 'api_token_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    protected ApiToken $apiToken;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    protected \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'method', type: 'string', length: 8)]
    protected string $method;

    /** Pfad ohne Abfrageparameter. */
    #[ORM\Column(name: 'path', type: 'string', length: 255)]
    protected string $path;

    #[ORM\Column(name: 'status', type: 'smallint')]
    protected int $status;

    #[ORM\Column(name: 'duration_ms', type: 'integer')]
    protected int $durationMs;

    /** Gekuerzte Adresse (letztes Oktett bzw. letzte 64 Bit genullt). */
    #[ORM\Column(name: 'ip', type: 'string', length: 45)]
    protected string $ip;

    #[ORM\Column(name: 'missing_scope', type: 'string', length: 32, nullable: true)]
    protected ?string $missingScope = null;

    public function getId(): int|string|null
    {
        return $this->id;
    }

    public function getApiToken(): ApiToken
    {
        return $this->apiToken;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    public function getIp(): string
    {
        return $this->ip;
    }

    public function getMissingScope(): ?string
    {
        return $this->missingScope;
    }
}
