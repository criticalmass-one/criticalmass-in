<?php declare(strict_types=1);

namespace App\Entity;

use App\EntityInterface\PostableInterface;
use App\EntityInterface\RouteableInterface;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use App\Criticalmass\Router\Attribute as Routing;

#[ORM\Table(name: 'thread')]
#[ORM\Entity(repositoryClass: 'App\Repository\ThreadRepository')]
class Thread implements RouteableInterface, PostableInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    protected ?int $id = null;

    #[Routing\RouteParameter(name: 'boardSlug')]
    #[ORM\ManyToOne(targetEntity: 'Board')]
    #[ORM\JoinColumn(name: 'board_id', referencedColumnName: 'id')]
    protected ?Board $board = null;

    #[Routing\RouteParameter(name: 'citySlug')]
    #[ORM\ManyToOne(targetEntity: 'City')]
    #[ORM\JoinColumn(name: 'city_id', referencedColumnName: 'id')]
    protected ?City $city = null;

    // Gilt auch beim Bearbeiten: Der Slug entsteht aus dem Titel und hat nur
    // 255 Zeichen Platz (BoardController::uniqueThreadSlug()).
    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $title = null;

    #[Routing\RouteParameter(name: 'threadSlug')]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    protected ?string $slug = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    protected ?int $postNumber = 0;

    #[ORM\OneToOne(targetEntity: 'Post')]
    #[ORM\JoinColumn(name: 'firstpost_id', referencedColumnName: 'id', unique: true)]
    protected ?Post $firstPost = null;

    #[ORM\OneToOne(targetEntity: 'Post')]
    #[ORM\JoinColumn(name: 'lastpost_id', referencedColumnName: 'id', unique: true)]
    protected ?Post $lastPost = null;

    #[ORM\Column(type: 'boolean', nullable: true)]
    protected ?bool $enabled = true;

    /**
     * Geschlossene Themen bleiben lesbar, nehmen aber keine Antworten mehr an.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $locked = false;

    /**
     * Angeheftete Themen stehen unabhängig vom letzten Beitrag oben in der Liste.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $sticky = false;

    public function __construct()
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setTitle(?string $title = null): Thread
    {
        $this->title = $title;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setEnabled(bool $enabled): Thread
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isLocked(): bool
    {
        return $this->locked;
    }

    public function setLocked(bool $locked): Thread
    {
        $this->locked = $locked;

        return $this;
    }

    public function isSticky(): bool
    {
        return $this->sticky;
    }

    public function setSticky(bool $sticky): Thread
    {
        $this->sticky = $sticky;

        return $this;
    }

    public function getEnabled(): bool
    {
        return $this->enabled ?? true;
    }

    /**
     * Nimmt das Thema Beitraege an, und gehen dazu Mails an die Abonnenten?
     * Nur, wenn weder das Thema noch sein Board oder seine Stadt abgeschaltet
     * ist (Sicherheitspruefung F26).
     */
    public function isOpenForPosts(): bool
    {
        return $this->getEnabled()
            && (null === $this->board || $this->board->getEnabled())
            && (null === $this->city || $this->city->getEnabled());
    }

    public function setCity(?City $city = null): Thread
    {
        $this->city = $city;

        return $this;
    }

    public function getCity(): ?City
    {
        return $this->city;
    }

    public function setBoard(?Board $board = null): Thread
    {
        $this->board = $board;

        return $this;
    }

    public function getBoard(): ?Board
    {
        return $this->board;
    }

    public function setFirstPost(?Post $firstPost = null): Thread
    {
        $this->firstPost = $firstPost;

        return $this;
    }

    public function getFirstPost(): ?Post
    {
        return $this->firstPost;
    }

    public function setLastPost(?Post $lastPost = null): Thread
    {
        $this->lastPost = $lastPost;

        return $this;
    }

    public function getLastPost(): ?Post
    {
        return $this->lastPost;
    }

    public function setPostNumber(int $postNumber): Thread
    {
        $this->postNumber = $postNumber;

        return $this;
    }

    public function getPostNumber(): int
    {
        return $this->postNumber ?? 0;
    }

    public function incPostNumber(): Thread
    {
        ++$this->postNumber;

        return $this;
    }

    public function decPostNumber(): Thread
    {
        $this->postNumber = max(0, ($this->postNumber ?? 0) - 1);

        return $this;
    }

    public function setSlug(string $slug): Thread
    {
        $this->slug = $slug;

        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function __toString(): string
    {
        return $this->title;
    }
}
