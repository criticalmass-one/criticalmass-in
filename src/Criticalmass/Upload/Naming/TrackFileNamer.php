<?php declare(strict_types=1);

namespace App\Criticalmass\Upload\Naming;

use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Vich\UploaderBundle\Mapping\PropertyMappingInterface;
use Vich\UploaderBundle\Naming\NamerInterface;

/**
 * Tracks liegen immer als `<uniqid>.gpx` ab: Gespeichert wird nur GPX, FIT und TCX sind
 * vorher umgewandelt (TrackFileNormalizer).
 *
 * Der Uniqid-Namer von Vich leitet die Endung aus dem Inhalt ab. Bei Text hängt sie damit
 * davon ab, was in der Datei steht — aus einem GPX konnte .txt oder .xml werden (#1395).
 *
 * @implements NamerInterface<object>
 */
#[Autoconfigure(public: true)]
final class TrackFileNamer implements NamerInterface
{
    /**
     * @param object|array<string, mixed> $object
     */
    public function name(object|array $object, PropertyMappingInterface $mapping): string
    {
        return str_replace('.', '', uniqid('', true)) . '.gpx';
    }
}
