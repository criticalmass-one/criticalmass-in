<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\FitService;

/**
 * Baut FIT-Dateien für Tests — auch präparierte, wie sie ein Angreifer schicken würde.
 */
final class FitFileBuilder
{
    /** FIT-Zeit beginnt am 31.12.1989. */
    public const int FIT_EPOCH_OFFSET = 631065600;

    private string $body = '';

    /**
     * @param list<array{0: int, 1: int, 2: int}> $fields [Feldnummer, Größe, Basistyp]
     */
    public function definition(int $localType, int $globalMessage, array $fields, bool $bigEndian = false): self
    {
        $this->body .= chr(0x40 | $localType) . "\x00" . chr($bigEndian ? 1 : 0) . pack($bigEndian ? 'n' : 'v', $globalMessage) . chr(count($fields));

        foreach ($fields as [$number, $size, $baseType]) {
            $this->body .= chr($number) . chr($size) . chr($baseType);
        }

        return $this;
    }

    public function data(int $localType, string $payload): self
    {
        $this->body .= chr($localType & 0x0F) . $payload;

        return $this;
    }

    public function compressedTimestampData(int $localType, int $offset, string $payload): self
    {
        $this->body .= chr(0x80 | (($localType & 0x03) << 5) | ($offset & 0x1F)) . $payload;

        return $this;
    }

    public function raw(string $bytes): self
    {
        $this->body .= $bytes;

        return $this;
    }

    public function build(): string
    {
        $header = chr(14) . chr(0x10) . pack('v', 2100) . pack('V', strlen($this->body)) . '.FIT' . "\x00\x00";

        return $header . $this->body . "\x00\x00";
    }

    public static function semicircles(float $degrees): int
    {
        return (int) round($degrees * 2147483648 / 180.0);
    }

    /**
     * Die Datei aus dem Fund G1: eine Record-Definition mit einem einzigen uint8-Feld
     * (Puls) und danach $records Datennachrichten zu je 2 Byte.
     */
    public static function tinyRecords(int $records): string
    {
        return (new self())
            ->definition(0, 20, [[3, 1, 0x02]])
            ->raw(str_repeat("\x00\x64", $records))
            ->build();
    }

    /**
     * Die Datei aus dem Review zu G1: eine Definition mit 255 Feldern der Größe 0, danach
     * $messages Datennachrichten zu je einem Byte. Gezippt etwa 1 KB.
     *
     * @param int $fieldNumber Nummer der 255 Felder — 2 ist bei Records die Höhe, bei Sessions unbekannt
     */
    public static function zeroSizeFields(int $globalMessage, int $messages, int $fieldNumber = 2): string
    {
        return (new self())
            ->definition(0, $globalMessage, array_fill(0, 255, [$fieldNumber, 0, 0x84]))
            ->raw(str_repeat("\x00", $messages))
            ->build();
    }

    /**
     * Records mit Zeit und Lage, eine Sekunde und gut 100 m auseinander.
     */
    public static function positionRecords(int $records, int $startUnix = 1717268400): string
    {
        $body = '';
        $fitStart = $startUnix - self::FIT_EPOCH_OFFSET;

        for ($i = 0; $i < $records; ++$i) {
            $body .= "\x00" . pack('V', $fitStart + $i) . pack('V', self::semicircles(53.5 + $i * 0.001) & 0xFFFFFFFF) . pack('V', self::semicircles(10.0) & 0xFFFFFFFF);
        }

        return (new self())
            ->definition(0, 20, [[253, 4, 0x86], [0, 4, 0x85], [1, 4, 0x85]])
            ->raw($body)
            ->build();
    }

    public static function write(string $content, string $suffix = '.fit'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fit_test_');
        unlink($path);
        $path .= $suffix;
        file_put_contents($path, $content);

        return $path;
    }
}
