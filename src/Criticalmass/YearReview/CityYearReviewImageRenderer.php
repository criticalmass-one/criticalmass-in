<?php declare(strict_types=1);

namespace App\Criticalmass\YearReview;

use Imagine\Gd\Font;
use Imagine\Gd\Imagine;
use Imagine\Image\Box;
use Imagine\Image\ImageInterface;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;

/**
 * Teilbares Bild des Jahresrückblicks einer Stadt, 1080×1350 (Instagram-Hochformat).
 */
class CityYearReviewImageRenderer
{
    private const string FONT_FILE = '/assets/fonts/Verdana/Bold.ttf';
    private const int WIDTH = 1080;
    private const int HEIGHT = 1350;
    private const int MARGIN = 72;
    private const string BACKGROUND = '337ab7';
    private const string TILE = '2b6699';
    private const string FOREGROUND = 'ffffff';
    private const string MUTED = 'd6e4f0';
    private const string EMPTY_MONTH = '4f8dc4';
    private const array MONTH_LETTERS = ['J', 'F', 'M', 'A', 'M', 'J', 'J', 'A', 'S', 'O', 'N', 'D'];

    private RGB $palette;

    public function __construct(private readonly string $projectDirectory)
    {
        $this->palette = new RGB();
    }

    public function render(CityYearReview $review): string
    {
        $image = (new Imagine())->create(new Box(self::WIDTH, self::HEIGHT), $this->palette->color(self::BACKGROUND));
        $contentWidth = self::WIDTH - 2 * self::MARGIN;

        $title = $review->city->getTitle() ?: 'Critical Mass ' . $review->city->getCity();
        $titleFont = $this->font($this->fittingSize($title, 52, 32, $contentWidth), self::FOREGROUND);
        $image->draw()->text($title, $titleFont, new Point(self::MARGIN, self::MARGIN));

        $yearFont = $this->font(150, self::FOREGROUND);
        $image->draw()->text((string) $review->year, $yearFont, new Point(self::MARGIN - 6, 150));

        $this->drawTiles($image, $review, 390);
        $this->drawMonths($image, $review, 1010);

        $footer = $this->font(26, self::MUTED);
        $box = $footer->box('criticalmass.in');
        $image->draw()->text('criticalmass.in', $footer, new Point(self::WIDTH - self::MARGIN - $box->getWidth(), self::HEIGHT - self::MARGIN - $box->getHeight()));

        return $image->get('png');
    }

    private function drawTiles(ImageInterface $image, CityYearReview $review, int $top): void
    {
        $tiles = [
            [$this->number($review->rideCount()), 1 === $review->rideCount() ? 'Tour' : 'Touren'],
            [sprintf('%d/12', $review->monthsWithRides()), 'Monate mit Tour'],
        ];

        if ($review->criticalMapsRides > 0) {
            $tiles[] = [$this->number($review->mostDevices ? (int) $review->mostDevices->value : 0), 'Geräte in der größten Gruppe'];
            $tiles[] = [$this->number((int) round($review->groupRouteKilometers)) . ' km', 'gemeinsam gefahren'];
        } else {
            $tiles[] = [$this->number($review->photoCount), 'Fotos'];
            $tiles[] = [$this->number($review->trackCount), 'Tracks'];
        }

        $gap = 24;
        $tileWidth = (int) ((self::WIDTH - 2 * self::MARGIN - $gap) / 2);
        $tileHeight = 270;
        $labelFont = $this->font(26, self::MUTED);

        foreach ($tiles as $index => [$value, $label]) {
            $x = self::MARGIN + ($index % 2) * ($tileWidth + $gap);
            $y = $top + intdiv($index, 2) * ($tileHeight + $gap);

            $image->draw()->rectangle(new Point($x, $y), new Point($x + $tileWidth, $y + $tileHeight), $this->palette->color(self::TILE), true);
            $valueFont = $this->font($this->fittingSize($value, 76, 40, $tileWidth - 64), self::FOREGROUND);
            $image->draw()->text($value, $valueFont, new Point($x + 32, $y + 48));

            $lineY = $y + 170;
            foreach ($this->wrap($label, $labelFont, $tileWidth - 64) as $line) {
                $image->draw()->text($line, $labelFont, new Point($x + 32, $lineY));
                $lineY += 38;
            }
        }
    }

    private function drawMonths(ImageInterface $image, CityYearReview $review, int $top): void
    {
        $gap = 12;
        $size = (int) ((self::WIDTH - 2 * self::MARGIN - 11 * $gap) / 12);
        $letterFont = $this->font(26, self::FOREGROUND);

        foreach (self::MONTH_LETTERS as $index => $letter) {
            $x = self::MARGIN + $index * ($size + $gap);
            $active = ($review->ridesPerMonth[$index + 1] ?? 0) > 0;

            $image->draw()->rectangle(
                new Point($x, $top),
                new Point($x + $size, $top + $size),
                $this->palette->color($active ? self::FOREGROUND : self::EMPTY_MONTH),
                true,
            );

            $font = $active ? $this->font(26, self::BACKGROUND) : $letterFont;
            $box = $font->box($letter);
            $image->draw()->text($letter, $font, new Point(
                $x + (int) (($size - $box->getWidth()) / 2),
                $top + (int) (($size - $box->getHeight()) / 2),
            ));
        }
    }

    /**
     * @return list<string>
     */
    private function wrap(string $text, Font $font, int $maxWidth): array
    {
        $lines = [];
        $current = '';

        foreach (explode(' ', $text) as $word) {
            $candidate = '' === $current ? $word : $current . ' ' . $word;

            if ('' !== $current && $font->box($candidate)->getWidth() > $maxWidth) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }

        $lines[] = $current;

        return $lines;
    }

    private function fittingSize(string $text, int $size, int $minSize, int $maxWidth): int
    {
        while ($size > $minSize && $this->font($size, self::FOREGROUND)->box($text)->getWidth() > $maxWidth) {
            $size -= 2;
        }

        return $size;
    }

    private function number(int $value): string
    {
        return number_format($value, 0, ',', '.');
    }

    private function font(int $size, string $color): Font
    {
        return new Font($this->projectDirectory . self::FONT_FILE, $size, $this->palette->color($color));
    }
}
