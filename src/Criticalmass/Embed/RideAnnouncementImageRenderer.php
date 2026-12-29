<?php declare(strict_types=1);

namespace App\Criticalmass\Embed;

use App\Entity\City;
use App\Entity\Ride;
use Imagine\Gd\Font;
use Imagine\Gd\Imagine;
use Imagine\Image\Box;
use Imagine\Image\ImageInterface;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;

/**
 * Zeichnet die nächste Tour einer Stadt als Bild, zum Einbinden auf fremden
 * Seiten (Vereinsseite, Linktree, Forum-Signatur, Instagram-Story).
 */
class RideAnnouncementImageRenderer
{
    private const string FONT_FILE = '/assets/fonts/Verdana/Bold.ttf';
    private const string BACKGROUND = '337ab7';
    private const string FOREGROUND = 'ffffff';
    private const string MUTED = 'd6e4f0';
    private const string FOOTER = 'criticalmass.in';

    public function __construct(private readonly string $projectDirectory)
    {
    }

    public function render(City $city, ?Ride $ride, AnnouncementFormat $format): string
    {
        $palette = new RGB();
        $image = (new Imagine())->create(new Box($format->width(), $format->height()), $palette->color(self::BACKGROUND));

        $margin = (int) round($format->width() * 0.06);
        $maxWidth = $format->width() - 2 * $margin;
        $scale = $format->width() / 1200;

        $footerFont = new Font($this->fontFile(), (int) round(24 * $scale), $palette->color(self::MUTED));
        $footerWidth = $footerFont->box(self::FOOTER)->getWidth();
        $isBanner = AnnouncementFormat::Banner === $format;

        // [Text, Schriftgröße, Farbe, höchstens Zeilen, Breite]
        $lines = [];
        $title = $this->cityTitle($city);
        $lines[] = $isBanner
            ? [$title, $this->fittingSize($title, 54 * $scale, 36 * $scale, $maxWidth), self::FOREGROUND, 1, $maxWidth]
            : [$title, 54 * $scale, self::FOREGROUND, 2, $maxWidth];

        if ($ride && $ride->getDateTime()) {
            $local = (clone $ride->getDateTime())->setTimezone(new \DateTimeZone($city->getTimezone() ?? 'Europe/Berlin'));

            $lines[] = [$this->formatDate($local), 34 * $scale, self::FOREGROUND, 1, $maxWidth];

            $timeAndPlace = sprintf('%s Uhr', $local->format('H:i'));

            if ($ride->getLocation()) {
                $timeAndPlace .= ' · ' . $ride->getLocation();
            }

            // Im Banner steht der Schriftzug rechts unten in derselben Höhe.
            $lines[] = $isBanner
                ? [$timeAndPlace, 28 * $scale, self::MUTED, 1, $maxWidth - $footerWidth - (int) round(30 * $scale)]
                : [$timeAndPlace, 28 * $scale, self::MUTED, 3, $maxWidth];
        } else {
            $lines[] = ['Derzeit kein Termin', 34 * $scale, self::MUTED, 1, $maxWidth];
        }

        $y = $format === AnnouncementFormat::Square ? (int) round($format->height() * 0.30) : $margin;

        foreach ($lines as [$text, $size, $color, $maxLines, $width]) {
            $font = new Font($this->fontFile(), (int) round($size), $palette->color($color));

            foreach ($this->wrap($text, $font, $width, $maxLines) as $line) {
                $image->draw()->text($line, $font, new Point($margin, $y));
                $y += (int) round($font->box($line)->getHeight() * 1.45);
            }

            $y += (int) round(10 * $scale);
        }

        $this->drawFooter($image, $footerFont, $format, $margin);

        return $image->get('png');
    }

    private function drawFooter(ImageInterface $image, Font $font, AnnouncementFormat $format, int $margin): void
    {
        $box = $font->box(self::FOOTER);

        $image->draw()->text(self::FOOTER, $font, new Point(
            $format->width() - $margin - $box->getWidth(),
            $format->height() - $margin - $box->getHeight()
        ));
    }

    private function cityTitle(City $city): string
    {
        $title = $city->getTitle();

        if ($title) {
            return $title;
        }

        return sprintf('Critical Mass %s', $city->getCity());
    }

    private function formatDate(\DateTimeInterface $dateTime): string
    {
        $formatter = new \IntlDateFormatter('de_DE', \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, $dateTime->getTimezone(), null, 'EEEE, d. MMMM y');

        return (string) $formatter->format($dateTime);
    }

    /**
     * Bricht an Wortgrenzen um. Was über $maxLines hinausgeht, endet mit „…“.
     *
     * @return list<string>
     */
    private function wrap(string $text, Font $font, int $maxWidth, int $maxLines): array
    {
        $lines = [];
        $current = '';

        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $candidate = '' === $current ? $word : $current . ' ' . $word;

            if ($font->box($candidate)->getWidth() <= $maxWidth) {
                $current = $candidate;
                continue;
            }

            if ('' !== $current) {
                $lines[] = $current;
            }

            $current = $this->truncate($word, $font, $maxWidth);
        }

        if ('' !== $current) {
            $lines[] = $current;
        }

        if (count($lines) <= $maxLines) {
            return $lines;
        }

        $kept = array_slice($lines, 0, $maxLines);
        $kept[$maxLines - 1] = $this->truncate($kept[$maxLines - 1] . ' …', $font, $maxWidth);

        return $kept;
    }

    private function truncate(string $text, Font $font, int $maxWidth): string
    {
        while (mb_strlen($text) > 1 && $font->box($text)->getWidth() > $maxWidth) {
            $text = rtrim(mb_substr(rtrim($text, ' …'), 0, -1)) . '…';
        }

        return $text;
    }

    /** Verkleinert die Schrift, bis der Text in eine Zeile passt, höchstens bis $minSize. */
    private function fittingSize(string $text, float $size, float $minSize, int $maxWidth): float
    {
        $color = (new RGB())->color(self::FOREGROUND);

        while ($size > $minSize && (new Font($this->fontFile(), (int) round($size), $color))->box($text)->getWidth() > $maxWidth) {
            $size -= 2;
        }

        return $size;
    }

    private function fontFile(): string
    {
        return $this->projectDirectory . self::FONT_FILE;
    }
}
