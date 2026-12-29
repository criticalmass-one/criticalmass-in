<?php declare(strict_types=1);

namespace App\Serializer;

/**
 * Eine Entity sollte ohne Serialisierungsgruppen ausgegeben werden. Das ist
 * ein Programmierfehler: Ohne Gruppen gehen alle Getter und Relationen hinaus.
 */
class UngroupedSerializationException extends \LogicException
{
}
