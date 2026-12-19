<?php declare(strict_types=1);

namespace App\Criticalmass\YearReview;

use Imagine\Gd\Font;
use Imagine\Gd\Imagine;
use Imagine\Image\Box;
use Imagine\Image\ImageInterface;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;

/**
 * Teilbares Bild des persönlichen Jahresrückblicks, 1080×1350 (Instagram-Hochformat).
 * Zeigt den Benutzernamen; ausgeliefert wird es nur an den Nutzer selbst.
 */
class UserYearReviewImageRenderer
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

    public function render(UserYearReview $review, string $username): string
    {
        $image = (new Imagine())->create(new Box(self::WIDTH, self::HEIGHT), $this->palette->color(self::BACKGROUND));
        $contentWidth = self::WIDTH - 2 * self::MARGIN;

        $image->draw()->text($username, $this->font($this->fittingSize($username, 52, 30, $contentWidth), self::FOREGROUND), new Point(self::MARGIN, self::MARGIN));
        $image->draw()->text((string) $review->year, $this->font(150, self::FOREGROUND), new Point(self::MARGIN - 6, 150));

        $this->drawTiles($image, $review, 390);
        $this->drawMonths($image, $review, 1010);

        $footer = $this->font(26, self::MUTED);
        $box = $footer->box('criticalmass.in');
        $image->draw()->text('criticalmass.in', $footer, new Point(self::WIDTH - self::MARGIN - $box->getWidth(), self::HEIGHT - self::MARGIN - $box->getHeight()));

        return $image->get('png');
    }

    private function drawTiles(ImageInterface $image, UserYearReview $review, int $top): void
    {
        $cities = count($review->cities);
        $tiles = [
            [$this->number($review->rideCount()), 1 === $review->rideCount() ? 'Tour' : 'Touren'],
            [$this->number($cities), 1 === $cities ? 'Stadt' : 'Städte'],
        ];

        if ($review->trackCount > 0) {
            $tiles[] = [$this->number((int) round($review->trackKilometers)) . ' km', 'mitgefahren'];
        } else {
            $tiles[] = [sprintf('%d/12', $review->monthsWithRides()), 'Monate mit Tour'];
        }

        $tiles[] = $review->photoCount > 0
            ? [$this->number($review->photoCount), 'Fotos']
            : [$this->number($review->longestMonthStreak()), 'Monate in Folge'];

        $gap = 24;
        $tileWidth = (int) ((self::WIDTH - 2 * self::MARGIN - $gap) / 2);
        $tileHeight = 270;
        $labelFont = $this->font(26, self::MUTED);

        foreach ($tiles as $index => [$value, $label]) {
            $x = self::MARGIN + ($index % 2) * ($tileWidth + $gap);
            $y = $top + intdiv($index, 2) * ($tileHeight + $gap);

            $image->draw()->rectangle(new Point($x, $y), new Point($x + $tileWidth, $y + $tileHeight), $this->palette->color(self::TILE), true);
            $image->draw()->text($value, $this->font($this->fittingSize($value, 76, 40, $tileWidth - 64), self::FOREGROUND), new Point($x + 32, $y + 48));
            $image->draw()->text($label, $labelFont, new Point($x + 32, $y + 170));
        }
    }

    private function drawMonths(ImageInterface $image, UserYearReview $review, int $top): void
    {
        $gap = 12;
        $size = (int) ((self::WIDTH - 2 * self::MARGIN - 11 * $gap) / 12);

        foreach (self::MONTH_LETTERS as $index => $letter) {
            $x = self::MARGIN + $index * ($size + $gap);
            $active = ($review->ridesPerMonth[$index + 1] ?? 0) > 0;

            $image->draw()->rectangle(new Point($x, $top), new Point($x + $size, $top + $size), $this->palette->color($active ? self::FOREGROUND : self::EMPTY_MONTH), true);

            $font = $this->font(26, $active ? self::BACKGROUND : self::FOREGROUND);
            $box = $font->box($letter);
            $image->draw()->text($letter, $font, new Point($x + (int) (($size - $box->getWidth()) / 2), $top + (int) (($size - $box->getHeight()) / 2)));
        }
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
