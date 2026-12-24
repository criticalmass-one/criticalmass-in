<?php declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Ein einzelner Aufruf eines schreibenden MCP-Werkzeugs. Geschrieben wird per SQL
 * im McpWriteLogger. Die Eintraege bleiben unbegrenzt stehen.
 */
#[ORM\Table(name: 'mcp_write_log')]
#[ORM\Entity(readOnly: true)]
#[ORM\Index(name: 'idx_mcp_write_log_created', columns: ['created_at'])]
class McpWriteLog
{
    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    protected int|string|null $id = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    protected \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    protected ?User $user = null;

    /** Kennung des OAuth2-Clients, ohne Fremdschluessel: Der Eintrag ueberdauert die App. */
    #[ORM\Column(name: 'client_id', type: 'string', length: 32, nullable: true)]
    protected ?string $clientId = null;

    #[ORM\Column(name: 'tool', type: 'string', length: 64)]
    protected string $tool;

    /** Nur Kennungen, keine Inhalte. */
    #[ORM\Column(name: 'target', type: 'string', length: 255)]
    protected string $target;

    #[ORM\Column(name: 'success', type: 'boolean')]
    protected bool $success;

    public function getId(): int|string|null
    {
        return $this->id;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function getTool(): string
    {
        return $this->tool;
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function isSuccess(): bool
    {
        return $this->success;
    }
}
