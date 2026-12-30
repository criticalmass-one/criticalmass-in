<?php declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Ein bei maps.jetzt bestelltes Kartenbild einer Strecke. Geschrieben und gelesen nur ueber
 * StaticMapImageRegistry.
 *
 * Die Strecke selbst steht hier nur als Hash. Nur solange die Adresse eines zurueckgezogenen
 * Bilds unbekannt ist, haelt `payload` fest, womit sie sich erfragen laesst.
 */
#[ORM\Table(name: 'static_map_image')]
#[ORM\Entity(readOnly: true)]
#[ORM\Index(name: 'static_map_image_route_idx', columns: ['route_hash'])]
#[ORM\Index(name: 'static_map_image_withdrawn_idx', columns: ['withdrawn_at'])]
class StaticMapImage
{
    #[ORM\Id]
    #[ORM\Column(name: 'cache_key', type: 'string', length: 64)]
    protected string $cacheKey;

    #[ORM\Column(name: 'route_hash', type: 'string', length: 32)]
    protected string $routeHash;

    #[ORM\Column(name: 'filename', type: 'string', length: 255, nullable: true)]
    protected ?string $filename = null;

    #[ORM\Column(name: 'payload', type: 'text', nullable: true)]
    protected ?string $payload = null;

    /** Gesetzt, wenn das Bild weg soll; nach dem Entfernen faellt die Zeile. */
    #[ORM\Column(name: 'withdrawn_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $withdrawnAt = null;

    #[ORM\Column(name: 'attempts', type: 'integer', options: ['default' => 0])]
    protected int $attempts = 0;
}
