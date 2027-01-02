<?php declare(strict_types=1);

namespace App\Mcp\Tool;

use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;

/**
 * Fachlicher Fehler bei der Tool-Ausführung. Wird dem MCP-Client als
 * `isError`-Ergebnis (nicht als JSON-RPC-Protokollfehler) zurückgegeben.
 */
final class McpToolException extends \RuntimeException
{
    /**
     * Die uebergebenen Daten passen nicht zum erwarteten Objekt. Genannt wird das
     * Feld, nicht der Text der Ausnahme: Er enthaelt Interna.
     */
    public static function unreadable(SerializerException $exception): self
    {
        $path = $exception instanceof NotNormalizableValueException ? $exception->getPath() : null;

        return new self(
            null === $path || '' === $path
                ? 'Daten konnten nicht gelesen werden.'
                : sprintf('Daten konnten nicht gelesen werden: Das Feld "%s" hat einen ungültigen Wert.', $path),
            0,
            $exception,
        );
    }
}
