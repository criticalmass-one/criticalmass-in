<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Metadata;

/**
 * Entfernt Metadaten aus einer Bilddatei, ohne die Bilddaten neu zu kodieren:
 * Die Datei wird in ihre Abschnitte zerlegt und ohne die Metadaten wieder
 * zusammengesetzt. Alles, was die Bildpunkte bestimmt, wird Byte fuer Byte
 * uebernommen.
 *
 * Behalten wird nur eine feste Liste von Abschnitten; Unbekanntes faellt weg.
 * Zwei Angaben ueber das Bild bleiben, weil es sonst anders aussaehe:
 *
 *   Die Drehkennung, als einziger Eintrag eines neu gebauten EXIF-Blocks.
 *   Kleine Originale verkleinert Liip nicht, ihre Fassung liegt also ungedreht
 *   in der Datei, und der Browser dreht sie.
 *
 *   Das Farbprofil (ICC). Dieselben kleinen Fassungen tragen noch die Farbwerte
 *   der Quelle, etwa in Display P3 oder Adobe RGB; ohne Profil hielte der
 *   Browser sie fuer sRGB und zeigte falsche Farben. Ein Profil beschreibt ein
 *   Geraet oder einen Farbraum, nicht die Aufnahme.
 *
 * Was hinter dem Ende des Bildes steht (weitere Einzelbilder mit eigenem EXIF,
 * angehaengte Videos), faellt ebenfalls weg.
 */
class MetadataStripper
{
    /** Zeichenkette, an der ein Aufnahmeort in XMP oder in Textfeldern erkennbar ist. */
    private const string LOCATION_TEXT = 'GPSLatitude';

    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const array PNG_CHUNKS = [
        'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'bKGD', 'hIST', 'sPLT', 'pHYs',
        'gAMA', 'cHRM', 'sRGB', 'iCCP', 'cICP', 'mDCV', 'cLLI', 'sBIT',
        'acTL', 'fcTL', 'fdAT',
    ];

    private const array WEBP_CHUNKS = ['VP8X', 'VP8 ', 'VP8L', 'ALPH', 'ANIM', 'ANMF', 'ICCP'];
    private const array WEBP_FRAME_CHUNKS = ['VP8 ', 'VP8L', 'ALPH'];
    private const int WEBP_FLAG_EXIF = 0x08;
    private const int WEBP_FLAG_XMP = 0x04;

    /** Schleifenzaehler und Farbprofil; XMP und alles andere faellt weg. */
    private const array GIF_APPLICATIONS = ['NETSCAPE2.0', 'ANIMEXTS1.0', 'ICCRGBG1012'];

    /**
     * @throws UnreadableImageException
     */
    public function strip(string $bytes): StrippedImage
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => $this->stripJpeg($bytes),
            str_starts_with($bytes, self::PNG_SIGNATURE) => $this->stripPng($bytes),
            str_starts_with($bytes, 'RIFF') && 'WEBP' === substr($bytes, 8, 4) => $this->stripWebp($bytes),
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => $this->stripGif($bytes),
            default => throw new UnreadableImageException('unknown image format'),
        };
    }

    private function stripJpeg(string $bytes): StrippedImage
    {
        $length = \strlen($bytes);
        $position = 2;
        $head = '';
        $body = '';
        $orientation = 0;
        $hadLocation = false;
        $hadExif = false;
        $hasFrame = false;
        $hasScan = false;

        while (true) {
            if ($position >= $length || "\xFF" !== $bytes[$position]) {
                throw new UnreadableImageException('damaged JPEG structure');
            }

            // Vor einer Marke duerfen beliebig viele Fuellbytes stehen.
            $position += strspn($bytes, "\xFF", $position);

            if ($position >= $length) {
                throw new UnreadableImageException('truncated JPEG');
            }

            $marker = \ord($bytes[$position]);
            ++$position;

            if (0xD9 === $marker) {
                break;
            }

            if ($marker < 0xC0 || ($marker >= 0xD0 && $marker <= 0xD8)) {
                throw new UnreadableImageException('damaged JPEG structure');
            }

            if ($position + 2 > $length) {
                throw new UnreadableImageException('truncated JPEG');
            }

            $size = self::uint16BigEndian($bytes, $position);

            if ($size < 2 || $position + $size > $length) {
                throw new UnreadableImageException('truncated JPEG');
            }

            $payload = substr($bytes, $position + 2, $size - 2);
            $position += $size;

            if ($marker >= 0xE0 || 0xC8 === $marker) {
                $kept = self::keptJpegSegment($marker, $payload);

                if (null !== $kept) {
                    // Der JFIF-Kopf steht vor dem EXIF-Block, alles andere dahinter.
                    if (0xE0 === $marker) {
                        $head = '' === $head ? self::jpegSegment($marker, $kept) : $head;
                    } else {
                        $body .= self::jpegSegment($marker, $kept);
                    }

                    continue;
                }

                if (0xE1 === $marker && !$hadExif && str_starts_with($payload, ExifBlock::JPEG_PREFIX)) {
                    $hadExif = true;
                    $orientation = ExifBlock::orientation($payload);
                    $hadLocation = $hadLocation || ExifBlock::hasLocation($payload);
                }

                $hadLocation = $hadLocation || str_contains($payload, self::LOCATION_TEXT);

                continue;
            }

            $body .= self::jpegSegment($marker, $payload);
            // DHT (C4) und DAC (CC) liegen im selben Bereich wie die Bildkoepfe.
            $hasFrame = $hasFrame || ($marker <= 0xCF && 0xC4 !== $marker && 0xCC !== $marker);

            if (0xDA !== $marker) {
                continue;
            }

            // Bilddaten: bis zur naechsten Marke, die kein maskiertes FF und kein Neustart ist.
            if (1 !== preg_match('/\xFF++[^\x00\x01\xD0-\xD7]/s', $bytes, $match, \PREG_OFFSET_CAPTURE, $position)) {
                throw new UnreadableImageException('truncated JPEG');
            }

            $end = $match[0][1];
            $body .= substr($bytes, $position, $end - $position);
            $position = $end;
            $hasScan = true;
        }

        if (!$hasFrame || !$hasScan) {
            throw new UnreadableImageException('JPEG without image data');
        }

        $exif = ExifBlock::withOrientation($orientation);

        if (null !== $exif) {
            $head .= self::jpegSegment(0xE1, ExifBlock::JPEG_PREFIX . $exif);
        }

        return new StrippedImage("\xFF\xD8" . $head . $body . "\xFF\xD9", $hadLocation);
    }

    private static function keptJpegSegment(int $marker, string $payload): ?string
    {
        // JFIF: Dichte ja, das darin moegliche Vorschaubild nein.
        if (0xE0 === $marker && str_starts_with($payload, "JFIF\0") && \strlen($payload) >= 14) {
            return substr($payload, 0, 12) . "\0\0";
        }

        if (0xE2 === $marker && str_starts_with($payload, "ICC_PROFILE\0")) {
            return $payload;
        }

        // Adobe: sagt dem Dekodierer, wie die Farbkanaele gemeint sind (RGB, CMYK).
        if (0xEE === $marker && str_starts_with($payload, 'Adobe') && \strlen($payload) >= 12) {
            return substr($payload, 0, 12);
        }

        return null;
    }

    private static function jpegSegment(int $marker, string $payload): string
    {
        return "\xFF" . \chr($marker) . pack('n', \strlen($payload) + 2) . $payload;
    }

    private function stripPng(string $bytes): StrippedImage
    {
        $length = \strlen($bytes);
        $position = 8;
        $chunks = [];
        $orientation = 0;
        $hadLocation = false;
        $hasImageData = false;

        do {
            if ($position + 12 > $length) {
                throw new UnreadableImageException('truncated PNG');
            }

            $size = self::uint32BigEndian($bytes, $position);
            $type = substr($bytes, $position + 4, 4);

            if ($position + 12 + $size > $length) {
                throw new UnreadableImageException('truncated PNG');
            }

            if (crc32(substr($bytes, $position + 4, $size + 4)) !== self::uint32BigEndian($bytes, $position + 8 + $size)) {
                throw new UnreadableImageException('damaged PNG');
            }

            if ([] === $chunks && 'IHDR' !== $type) {
                throw new UnreadableImageException('damaged PNG');
            }

            if (\in_array($type, self::PNG_CHUNKS, true)) {
                $chunks[] = substr($bytes, $position, $size + 12);
                $hasImageData = $hasImageData || 'IDAT' === $type;
            } elseif (ctype_upper($type[0])) {
                throw new UnreadableImageException('unknown critical PNG chunk');
            } else {
                $payload = substr($bytes, $position + 8, $size);

                if ('eXIf' === $type) {
                    $orientation = ExifBlock::orientation($payload);
                    $hadLocation = $hadLocation || ExifBlock::hasLocation($payload);
                }

                $hadLocation = $hadLocation || str_contains($payload, self::LOCATION_TEXT);
            }

            $position += $size + 12;
        } while ('IEND' !== $type);

        if (!$hasImageData) {
            throw new UnreadableImageException('PNG without image data');
        }

        $exif = ExifBlock::withOrientation($orientation);

        if (null !== $exif) {
            // Direkt hinter dem Bildkopf: vor den Bilddaten, wie es die Norm verlangt.
            array_splice($chunks, 1, 0, [pack('N', \strlen($exif)) . 'eXIf' . $exif . pack('N', crc32('eXIf' . $exif))]);
        }

        return new StrippedImage(self::PNG_SIGNATURE . implode('', $chunks), $hadLocation);
    }

    private function stripWebp(string $bytes): StrippedImage
    {
        $end = self::uint32LittleEndian($bytes, 4) + 8;

        if ($end > \strlen($bytes)) {
            throw new UnreadableImageException('truncated WebP');
        }

        $header = null;
        $chunks = '';
        $orientation = 0;
        $hadLocation = false;
        $hasImageData = false;

        foreach (self::webpChunks($bytes, 12, $end) as [$type, $payload]) {
            if ('VP8X' === $type) {
                if (\strlen($payload) < 10) {
                    throw new UnreadableImageException('damaged WebP');
                }

                $header ??= $payload;
            } elseif ('ANMF' === $type) {
                $chunks .= self::webpChunk($type, self::webpFrame($payload));
                $hasImageData = true;
            } elseif (\in_array($type, self::WEBP_CHUNKS, true)) {
                $chunks .= self::webpChunk($type, $payload);
                $hasImageData = $hasImageData || 'VP8 ' === $type || 'VP8L' === $type;
            } else {
                if ('EXIF' === $type) {
                    $orientation = ExifBlock::orientation($payload);
                    $hadLocation = $hadLocation || ExifBlock::hasLocation($payload);
                }

                $hadLocation = $hadLocation || str_contains($payload, self::LOCATION_TEXT);
            }
        }

        if (!$hasImageData) {
            throw new UnreadableImageException('WebP without image data');
        }

        if (null !== $header) {
            $exif = ExifBlock::withOrientation($orientation);
            $flags = \ord($header[0]) & ~(self::WEBP_FLAG_EXIF | self::WEBP_FLAG_XMP);

            if (null !== $exif) {
                $flags |= self::WEBP_FLAG_EXIF;
                $chunks .= self::webpChunk('EXIF', $exif);
            }

            $chunks = self::webpChunk('VP8X', \chr($flags) . substr($header, 1)) . $chunks;
        }

        return new StrippedImage('RIFF' . pack('V', \strlen($chunks) + 4) . 'WEBP' . $chunks, $hadLocation);
    }

    /** Ein Einzelbild einer Animation: 16 Byte Kopf, dann eigene Abschnitte. */
    private static function webpFrame(string $payload): string
    {
        $frame = substr($payload, 0, 16);

        foreach (self::webpChunks($payload, 16, \strlen($payload)) as [$type, $content]) {
            if (\in_array($type, self::WEBP_FRAME_CHUNKS, true)) {
                $frame .= self::webpChunk($type, $content);
            }
        }

        return $frame;
    }

    /**
     * @return iterable<array{string, string}>
     */
    private static function webpChunks(string $bytes, int $position, int $end): iterable
    {
        while ($position < $end) {
            if ($position + 8 > $end) {
                throw new UnreadableImageException('truncated WebP');
            }

            $size = self::uint32LittleEndian($bytes, $position + 4);

            if ($position + 8 + $size > $end) {
                throw new UnreadableImageException('truncated WebP');
            }

            yield [substr($bytes, $position, 4), substr($bytes, $position + 8, $size)];

            $position += 8 + $size + ($size & 1);
        }
    }

    private static function webpChunk(string $type, string $payload): string
    {
        return $type . pack('V', \strlen($payload)) . $payload . (\strlen($payload) & 1 ? "\0" : '');
    }

    private function stripGif(string $bytes): StrippedImage
    {
        $length = \strlen($bytes);

        if ($length < 14) {
            throw new UnreadableImageException('truncated GIF');
        }

        $position = 13 + self::gifColorTableSize(\ord($bytes[10]));
        $kept = substr($bytes, 0, $position);
        $graphicControl = '';
        $hadLocation = false;
        $hasImageData = false;

        while (true) {
            if ($position + 1 >= $length && ';' !== ($bytes[$position] ?? '')) {
                throw new UnreadableImageException('truncated GIF');
            }

            $start = $position;
            $marker = $bytes[$position];

            if (';' === $marker) {
                break;
            }

            if (',' === $marker) {
                if ($position + 10 > $length) {
                    throw new UnreadableImageException('truncated GIF');
                }

                // Bildkopf, Farbtabelle, ein Byte Codelaenge, Datenbloecke.
                $position = self::skipGifBlocks($bytes, $position + 11 + self::gifColorTableSize(\ord($bytes[$position + 9])));
                $kept .= $graphicControl . substr($bytes, $start, $position - $start);
                $graphicControl = '';
                $hasImageData = true;

                continue;
            }

            if ('!' !== $marker) {
                throw new UnreadableImageException('damaged GIF');
            }

            $label = \ord($bytes[$position + 1]);
            $position = self::skipGifBlocks($bytes, $position + 2);
            $extension = substr($bytes, $start, $position - $start);

            if (0xF9 === $label) {
                $graphicControl = $extension;
            } elseif (0xFF === $label && \in_array(substr($extension, 3, 11), self::GIF_APPLICATIONS, true)) {
                $kept .= $extension;
            } else {
                // Ein Textblock (01) verbraucht die Steuerangaben davor.
                $graphicControl = 0x01 === $label ? '' : $graphicControl;
                $hadLocation = $hadLocation || str_contains($extension, self::LOCATION_TEXT);
            }
        }

        if (!$hasImageData) {
            throw new UnreadableImageException('GIF without image data');
        }

        return new StrippedImage($kept . ';', $hadLocation);
    }

    private static function gifColorTableSize(int $flags): int
    {
        return $flags & 0x80 ? 3 * (2 ** (($flags & 0x07) + 1)) : 0;
    }

    private static function skipGifBlocks(string $bytes, int $position): int
    {
        $length = \strlen($bytes);

        while ($position < $length) {
            $size = \ord($bytes[$position]);
            $position += $size + 1;

            if (0 === $size) {
                return $position;
            }
        }

        throw new UnreadableImageException('truncated GIF');
    }

    private static function uint16BigEndian(string $bytes, int $offset): int
    {
        return (\ord($bytes[$offset]) << 8) | \ord($bytes[$offset + 1]);
    }

    private static function uint32BigEndian(string $bytes, int $offset): int
    {
        return (self::uint16BigEndian($bytes, $offset) << 16) | self::uint16BigEndian($bytes, $offset + 2);
    }

    private static function uint32LittleEndian(string $bytes, int $offset): int
    {
        if ($offset + 4 > \strlen($bytes)) {
            throw new UnreadableImageException('truncated WebP');
        }

        return \ord($bytes[$offset]) | (\ord($bytes[$offset + 1]) << 8) | (\ord($bytes[$offset + 2]) << 16) | (\ord($bytes[$offset + 3]) << 24);
    }
}
