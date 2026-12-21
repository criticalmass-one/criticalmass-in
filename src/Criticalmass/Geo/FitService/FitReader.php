<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\FitService;

use App\Criticalmass\Geo\TrackFile\TrackFileLimits;

/**
 * Liest aus einer Garmin-FIT-Datei genau das, was criticalmass.in braucht: die
 * Record-Nachrichten (Lage, Zeit, Höhe, Tempo, Puls, Trittfrequenz, Leistung,
 * Temperatur) und die Sportart der Session.
 *
 * Ersetzt adriangibbons/php-fit-file-analysis. Die Bibliothek ist aufgegeben und rechnete
 * je Record `max()` über alle bisherigen Zeitstempel — eine präparierte Datei aus
 * 150.000 Records zu je 2 Byte (als .fit.gz unter 400 Byte) hielt einen PHP-Worker damit
 * über eine Minute fest. Dieser Leser läuft in linearer Zeit, liest nur die bekannten
 * Felder und bricht ab, sobald eine Datei die Grenzen aus TrackFileLimits überschreitet.
 *
 * Die Ausgabe entspricht dem, was der Konverter bisher von der Bibliothek bekam: je Feld
 * ein Array „Unix-Zeitstempel => Wert“, Lage in Grad (fünf Nachkommastellen), Höhe in
 * Metern, Tempo in m/s. Bewusst nicht übernommen sind Entwicklerfelder (Connect IQ) und
 * die HR-Nachrichten, die Brustgurte beim Schwimmen nachreichen.
 *
 * Aufbau nach „Flexible & Interoperable Data Transfer (FIT) Protocol“, Abschnitt 4.
 */
final class FitReader
{
    /** Sekunden zwischen 01.01.1970 und 31.12.1989, dem Nullpunkt der FIT-Zeit. */
    private const int FIT_EPOCH_OFFSET = 631065600;

    /** Nachrichten je Datei, gleich welcher Art — eine Datennachricht kann nur ein Byte lang sein. */
    public const int MAX_MESSAGES = 1_000_000;

    private const int MESG_SESSION = 18;
    private const int MESG_RECORD = 20;

    private const int FIELD_TIMESTAMP = 253;
    private const int SESSION_FIELD_SPORT = 5;

    /**
     * Record-Felder: Nummer => [Name, Skala, Versatz].
     */
    private const array RECORD_FIELDS = [
        0 => ['position_lat', 1, 0],
        1 => ['position_long', 1, 0],
        2 => ['altitude', 5, 500],
        3 => ['heart_rate', 1, 0],
        4 => ['cadence', 1, 0],
        6 => ['speed', 1000, 0],
        7 => ['power', 1, 0],
        13 => ['temperature', 1, 0],
        73 => ['enhanced_speed', 1000, 0],
        78 => ['enhanced_altitude', 5, 500],
    ];

    /**
     * Basistypen: Nummer => [Bytes, vorzeichenbehaftet, ungültiger Rohwert].
     * Zeichenketten (7) und Gleitkommazahlen (136, 137) kommen in den gelesenen Feldern
     * nicht vor; sie werden übersprungen.
     */
    private const array BASE_TYPES = [
        0x00 => [1, false, 0xFF],        // enum
        0x01 => [1, true, 0x7F],         // sint8
        0x02 => [1, false, 0xFF],        // uint8
        0x83 => [2, true, 0x7FFF],       // sint16
        0x84 => [2, false, 0xFFFF],      // uint16
        0x85 => [4, true, 0x7FFFFFFF],   // sint32
        0x86 => [4, false, 0xFFFFFFFF],  // uint32
        0x0A => [1, false, 0x00],        // uint8z
        0x0D => [1, false, 0xFF],        // byte
        0x8B => [2, false, 0x0000],      // uint16z
        0x8C => [4, false, 0x00000000],  // uint32z
    ];

    /** Wie bisher die Bibliothek: Großschreibung, Leerzeichen statt Unterstrich. */
    private const array SPORTS = [
        0 => 'Generic',
        1 => 'Running',
        2 => 'Cycling',
        3 => 'Transition',
        4 => 'Fitness equipment',
        5 => 'Swimming',
        6 => 'Basketball',
        7 => 'Soccer',
        8 => 'Tennis',
        9 => 'American football',
        10 => 'Training',
        11 => 'Walking',
        12 => 'Cross country skiing',
        13 => 'Alpine skiing',
        14 => 'Snowboarding',
        15 => 'Rowing',
        16 => 'Mountaineering',
        17 => 'Hiking',
        18 => 'Multisport',
        19 => 'Paddling',
        254 => 'All',
    ];

    /**
     * @throws \RuntimeException wenn die Datei keine FIT-Datei ist oder eine Grenze überschreitet
     */
    public function readFile(string $path): FitActivity
    {
        $size = @filesize($path);
        $limit = TrackFileLimits::maxContentBytes('fit');

        if (false === $size) {
            throw new \RuntimeException('Die FIT-Datei konnte nicht gelesen werden.');
        }

        if ($size > $limit) {
            throw new \RuntimeException(TrackFileLimits::tooLargeMessage($limit));
        }

        $content = @file_get_contents($path);

        if (false === $content) {
            throw new \RuntimeException('Die FIT-Datei konnte nicht gelesen werden.');
        }

        return $this->read($content);
    }

    /**
     * @throws \RuntimeException wenn der Inhalt keine FIT-Datei ist oder eine Grenze überschreitet
     */
    public function read(string $content): FitActivity
    {
        $length = strlen($content);
        $limit = TrackFileLimits::maxContentBytes('fit');

        if ($length > $limit) {
            throw new \RuntimeException(TrackFileLimits::tooLargeMessage($limit));
        }

        if ($length < 12) {
            throw new \RuntimeException('Das ist keine FIT-Datei.');
        }

        $headerSize = ord($content[0]);

        if ((12 !== $headerSize && 14 !== $headerSize) || $length < $headerSize || '.FIT' !== substr($content, 8, 4)) {
            throw new \RuntimeException('Das ist keine FIT-Datei.');
        }

        $dataSize = unpack('V', $content, 4)[1];

        if ($dataSize <= 0) {
            throw new \RuntimeException('Die FIT-Datei enthält keine Daten.');
        }

        // Nur die erste Datei einer Kette; eine abgeschnittene Datei wird bis zu ihrem Ende gelesen.
        $end = min($headerSize + $dataSize, $length);
        $position = $headerSize;

        /** @var array<int, array{bigEndian: bool, global: int, fields: array<int, array{0: int, 1: int, 2: int}>, size: int, timestamp: array{0: int, 1: int, 2: int}|null}> $definitions */
        $definitions = [];
        /** @var array<string, array<int, float|int>> $records */
        $records = [];
        $sport = null;
        $messages = 0;
        $recordCount = 0;
        $lastTimestamp = null;
        $maxTimestamp = null;

        while ($position < $end) {
            if (++$messages > self::MAX_MESSAGES) {
                throw new \RuntimeException('Die FIT-Datei enthält zu viele Nachrichten.');
            }

            $header = ord($content[$position]);
            ++$position;

            $compressedOffset = null;

            if ($header & 0x80) {
                // Datennachricht mit verkürztem Zeitstempel: lokaler Typ in Bit 5–6, Versatz in Bit 0–4.
                $localType = ($header >> 5) & 0x03;
                $compressedOffset = $header & 0x1F;
                $isDefinition = false;
                $hasDeveloperData = false;
            } else {
                $localType = $header & 0x0F;
                $isDefinition = (bool) ($header & 0x40);
                $hasDeveloperData = (bool) ($header & 0x20);
            }

            if ($isDefinition) {
                if ($position + 5 > $end) {
                    break;
                }

                $bigEndian = 1 === ord($content[$position + 1]);
                $global = unpack($bigEndian ? 'n' : 'v', $content, $position + 2)[1];
                $fieldCount = ord($content[$position + 4]);
                $position += 5;

                if ($position + 3 * $fieldCount > $end) {
                    break;
                }

                // Nur die gelesenen Felder werden mit ihrem Versatz gemerkt, höchstens eines je
                // Feldnummer. Eine Definition darf 255 Felder der Größe 0 erklären; ihre
                // Datennachrichten sind dann ein Byte lang. Liefe jede davon über alle erklärten
                // Felder, kostete eine 1-KB-Datei Sekunden.
                /** @var array<int, array{0: int, 1: int, 2: int}> $readFields */
                $readFields = [];
                $messageSize = 0;

                for ($i = 0; $i < $fieldCount; ++$i) {
                    $fieldNumber = ord($content[$position]);
                    $fieldSize = ord($content[$position + 1]);

                    if (self::FIELD_TIMESTAMP === $fieldNumber || isset(self::RECORD_FIELDS[$fieldNumber]) || self::SESSION_FIELD_SPORT === $fieldNumber) {
                        $readFields[$fieldNumber] = [$messageSize, $fieldSize, ord($content[$position + 2])];
                    }

                    $messageSize += $fieldSize;
                    $position += 3;
                }

                if ($hasDeveloperData) {
                    if ($position + 1 > $end) {
                        break;
                    }

                    $developerFieldCount = ord($content[$position]);
                    ++$position;

                    if ($position + 3 * $developerFieldCount > $end) {
                        break;
                    }

                    // Entwicklerfelder werden nicht gelesen, nur übersprungen.
                    for ($i = 0; $i < $developerFieldCount; ++$i) {
                        $messageSize += ord($content[$position + 1]);
                        $position += 3;
                    }
                }

                $timestampField = $readFields[self::FIELD_TIMESTAMP] ?? null;

                if (self::MESG_RECORD === $global) {
                    $fields = [];

                    foreach ($readFields as $fieldNumber => $field) {
                        if (isset(self::RECORD_FIELDS[$fieldNumber])) {
                            $fields[$fieldNumber] = $field;
                        }
                    }
                } elseif (self::MESG_SESSION === $global && isset($readFields[self::SESSION_FIELD_SPORT])) {
                    $fields = [self::SESSION_FIELD_SPORT => $readFields[self::SESSION_FIELD_SPORT]];
                } else {
                    $fields = [];
                }

                $definitions[$localType] = ['bigEndian' => $bigEndian, 'global' => $global, 'fields' => $fields, 'size' => $messageSize, 'timestamp' => $timestampField];

                continue;
            }

            $definition = $definitions[$localType] ?? null;

            if (null === $definition) {
                throw new \RuntimeException('Die FIT-Datei ist beschädigt (Daten ohne Definition).');
            }

            if ($position + $definition['size'] > $end) {
                break;
            }

            if (self::MESG_RECORD === $definition['global']) {
                if (++$recordCount > TrackFileLimits::MAX_POINTS) {
                    throw new \RuntimeException(TrackFileLimits::tooManyPointsMessage());
                }

                $values = [];
                $timestamp = null;

                if (null !== $definition['timestamp']) {
                    [$fieldOffset, $fieldSize, $baseType] = $definition['timestamp'];
                    $raw = self::decode($content, $position + $fieldOffset, $fieldSize, $baseType, $definition['bigEndian']);

                    if (null !== $raw) {
                        $timestamp = $raw + self::FIT_EPOCH_OFFSET;
                    }
                }

                // Höchstens die zehn bekannten Record-Felder, gleich wie viele die Definition erklärt.
                foreach ($definition['fields'] as $number => [$fieldOffset, $fieldSize, $baseType]) {
                    $raw = self::decode($content, $position + $fieldOffset, $fieldSize, $baseType, $definition['bigEndian']);

                    if (null !== $raw) {
                        [$name, $scale, $offset] = self::RECORD_FIELDS[$number];
                        $values[$name] = 1 === $scale && 0 === $offset ? $raw : $raw / $scale - $offset;
                    }
                }

                if (null !== $compressedOffset && null !== $lastTimestamp) {
                    // Die unteren fünf Bit des Zeitstempels; ein kleinerer Versatz heißt Überlauf.
                    $fitTime = $lastTimestamp - self::FIT_EPOCH_OFFSET;
                    $lowBits = $fitTime & 0x1F;
                    $timestamp = $fitTime - $lowBits + $compressedOffset + ($compressedOffset >= $lowBits ? 0 : 32) + self::FIT_EPOCH_OFFSET;
                } elseif (null === $timestamp) {
                    if ([] === $values) {
                        $position += $definition['size'];

                        continue;
                    }

                    // Ohne Zeitstempel: eine Sekunde nach dem bisher spätesten, wie zuvor die Bibliothek.
                    $timestamp = null !== $maxTimestamp ? $maxTimestamp + 1 : 0;
                }

                $lastTimestamp = $timestamp;
                $maxTimestamp = null === $maxTimestamp ? $timestamp : max($maxTimestamp, $timestamp);

                foreach ($values as $name => $value) {
                    if ('position_lat' === $name || 'position_long' === $name) {
                        $value = round($value * (180.0 / 2147483648), 5);
                    }

                    $records[$name][$timestamp] = $value;
                }
            } elseif (self::MESG_SESSION === $definition['global'] && null === $sport && isset($definition['fields'][self::SESSION_FIELD_SPORT])) {
                // Ein einziges Feld je Session-Nachricht, nicht alle erklärten.
                [$fieldOffset, $fieldSize, $baseType] = $definition['fields'][self::SESSION_FIELD_SPORT];
                $raw = self::decode($content, $position + $fieldOffset, $fieldSize, $baseType, $definition['bigEndian']);

                if (null !== $raw) {
                    $sport = self::SPORTS[$raw] ?? 'unknown';
                }
            } elseif (null !== $definition['timestamp']) {
                // Andere Nachrichten mit Zeitstempel (Events, Laps) setzen die Basis für verkürzte Zeitstempel.
                [$fieldOffset, $fieldSize, $baseType] = $definition['timestamp'];
                $raw = self::decode($content, $position + $fieldOffset, $fieldSize, $baseType, $definition['bigEndian']);

                if (null !== $raw) {
                    $lastTimestamp = $raw + self::FIT_EPOCH_OFFSET;
                }
            }

            $position += $definition['size'];
        }

        return new FitActivity($records, $sport);
    }

    /**
     * Liest einen ganzzahligen Wert; null bei unbekanntem Typ oder dem „ungültig“-Wert des Typs.
     * Bei Feldern, die ein Array sind, zählt das erste Element.
     */
    private static function decode(string $content, int $position, int $fieldSize, int $baseType, bool $bigEndian): ?int
    {
        $type = self::BASE_TYPES[$baseType] ?? null;

        if (null === $type || $fieldSize < $type[0]) {
            return null;
        }

        [$bytes, $signed, $invalid] = $type;

        $raw = match ($bytes) {
            1 => ord($content[$position]),
            2 => unpack($bigEndian ? 'n' : 'v', $content, $position)[1],
            default => unpack($bigEndian ? 'N' : 'V', $content, $position)[1],
        };

        if ($raw === $invalid) {
            return null;
        }

        if ($signed && $raw >= 1 << ($bytes * 8 - 1)) {
            $raw -= 1 << ($bytes * 8);
        }

        return $raw;
    }
}
