<?php declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Tagessummen aller API-Zugriffe, auch der anonymen. `apiTokenId` ist 0 ohne
 * Token; bewusst kein Fremdschluessel, denn mit NULL griffe der
 * Primaerschluessel nicht. `missingScope` zaehlt Abrufe, die mit
 * eingeschalteter Sperre abgewiesen wuerden.
 */
#[ORM\Table(name: 'api_access_daily')]
#[ORM\Entity(readOnly: true)]
class ApiAccessDaily
{
    #[ORM\Id]
    #[ORM\Column(name: 'day', type: 'date_immutable')]
    protected \DateTimeImmutable $day;

    #[ORM\Id]
    #[ORM\Column(name: 'api_token_id', type: 'integer')]
    protected int $apiTokenId;

    #[ORM\Id]
    #[ORM\Column(name: 'route', type: 'string', length: 100)]
    protected string $route;

    #[ORM\Id]
    #[ORM\Column(name: 'method', type: 'string', length: 8)]
    protected string $method;

    #[ORM\Id]
    #[ORM\Column(name: 'status', type: 'smallint')]
    protected int $status;

    #[ORM\Column(name: 'hits', type: 'integer')]
    protected int $hits;

    #[ORM\Column(name: 'missing_scope', type: 'integer')]
    protected int $missingScope;

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getApiTokenId(): int
    {
        return $this->apiTokenId;
    }

    public function getRoute(): string
    {
        return $this->route;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getHits(): int
    {
        return $this->hits;
    }

    public function getMissingScope(): int
    {
        return $this->missingScope;
    }
}
