<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator;

use Imagine\Image\Box;
use Imagine\Image\BoxInterface;
use Imagine\Image\ImageInterface;
use Imagine\Image\Point;
use Imagine\Image\PointInterface;
use Imagine\Imagick\Image as ImagickImage;

class PhotoManipulator extends AbstractPhotoManipulator
{
    /**
     * Eine Flaeche traegt hoechstens so viele Kacheln an der langen Seite —
     * gleich, wie gross sie ist. Ein Gesicht oder Kennzeichen laesst sich aus
     * hoechstens 25 Farbwerten nicht zurueckgewinnen.
     */
    public const int MAX_CELLS_PER_SIDE = 5;

    /** Kleinere Kacheln gaeben bei kleinen Flaechen das Bild fast unveraendert wieder. */
    public const int MIN_CELL_SIZE = 8;

    public function rotate(int $angle): PhotoManipulatorInterface
    {
        $this->image->rotate($angle);

        return $this;
    }

    public function censor(array $areaDataList, int $displayWidth): PhotoManipulatorInterface
    {
        $areas = CensorAreaList::parse($areaDataList, $displayWidth);

        if (null === $areas) {
            throw new \InvalidArgumentException('Invalid censor areas.');
        }

        $imageSize = $this->image->getSize();
        $factor = $imageSize->getWidth() / $displayWidth;

        $mosaics = [];

        foreach ($areas as $area) {
            // Nach aussen runden: Abgeschnittene Nachkommastellen liessen rechts
            // und unten einen Streifen des Originals stehen.
            $left = (int) floor($area['x'] * $factor);
            $top = (int) floor($area['y'] * $factor);

            // Auf das Bild zuschneiden: Ein Bereich ueber den Rand hinaus liess crop() scheitern.
            $right = min((int) ceil(($area['x'] + $area['width']) * $factor), $imageSize->getWidth());
            $bottom = min((int) ceil(($area['y'] + $area['height']) * $factor), $imageSize->getHeight());

            // Der Faktor stammt aus der Breite, die Hoehe der gezeigten Fassung
            // ist aber gerundet: Eine Flaeche bis an deren unteren Rand endete
            // im Original sonst bis zu einen Anzeigepunkt vor dem Bildrand.
            if ($imageSize->getHeight() - $bottom < (int) ceil($factor)) {
                $bottom = $imageSize->getHeight();
            }

            if ($right <= $left || $bottom <= $top) {
                continue;
            }

            $topLeftPoint = new Point($left, $top);
            $dimension = new Box($right - $left, $bottom - $top);

            // Alle Farben stammen aus dem unveraenderten Bild; erst danach wird
            // eingefuegt. Sich ueberlappende Flaechen beeinflussen sich so nicht.
            $mosaics[] = [$topLeftPoint, $dimension, $this->mosaicTiles($topLeftPoint, $dimension)];
        }

        if ([] === $mosaics) {
            throw new CensorAreaOutsideImageException('No censor area lies within the image.');
        }

        foreach ($mosaics as [$topLeftPoint, $dimension, $tiles]) {
            $this->applyMosaicArea($topLeftPoint, $dimension, $tiles);
        }

        $orientation = $this->orientation();

        // Eingebettetes Vorschaubild und Aufnahmeort (EXIF) zeigten sonst weiter
        // den Stand vor dem Zensieren. Die EXIF-Werte stehen in der Datenbank.
        $this->image->strip();

        $this->restoreOrientation($orientation);

        return $this;
    }

    /**
     * Die im Bild vermerkte Drehung (EXIF), 0 ohne Angabe. Nur Imagick kennt
     * sie; GD schreibt nie Metadaten.
     */
    private function orientation(): int
    {
        if (!$this->image instanceof ImagickImage) {
            return 0;
        }

        try {
            return $this->image->getImagick()->getImageOrientation();
        } catch (\ImagickException) {
            return 0;
        }
    }

    /**
     * Kleine Originale liefert Liip unveraendert aus, samt Drehkennung: Der
     * Browser zeigt sie aufrecht. Fiele die Kennung mit den uebrigen Metadaten
     * weg, laege das Foto nach dem Zensieren auf der Seite. Sie kommt deshalb
     * als einziger EXIF-Eintrag zurueck in die Datei.
     */
    private function restoreOrientation(int $orientation): void
    {
        if ($orientation < 2 || $orientation > 8 || !$this->image instanceof ImagickImage) {
            return;
        }

        // TIFF-Kopf (Little Endian), ein Verzeichnis mit einem Eintrag: 0x0112 Orientation, SHORT.
        $exif = "Exif\0\0II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);

        try {
            $imagick = $this->image->getImagick();
            $imagick->setImageProfile('exif', $exif);
            $imagick->setImageOrientation($orientation);
        } catch (\ImagickException) {
            // Ohne Kennung ist das Bild zensiert und vollstaendig, nur womoeglich gedreht.
        }
    }

    /**
     * Zerlegt die Flaeche in einfarbige Kacheln.
     *
     * @return list<array{PointInterface, ImageInterface}> Position im Bild und Kachel
     */
    protected function mosaicTiles(PointInterface $topLeftPoint, BoxInterface $dimension): array
    {
        $width = $dimension->getWidth();
        $height = $dimension->getHeight();

        $cellSize = max(self::MIN_CELL_SIZE, (int) ceil(max($width, $height) / self::MAX_CELLS_PER_SIDE));
        $columns = (int) ceil($width / $cellSize);
        $rows = (int) ceil($height / $cellSize);

        // Ein Bildpunkt je Kachel: der Mittelwert ihres Inhalts.
        $colors = $this->image->copy()
            ->crop($topLeftPoint, $dimension)
            ->resize(new Box($columns, $rows), ImageInterface::FILTER_BOX);

        $tiles = [];

        for ($row = 0; $row < $rows; ++$row) {
            for ($column = 0; $column < $columns; ++$column) {
                $offsetX = $column * $cellSize;
                $offsetY = $row * $cellSize;

                // Die Kachel entsteht durch Vergroessern eines einzelnen
                // Bildpunkts und wird deckend eingefuegt — ohne Zeichnen, also
                // ohne Kantenglaettung, durch die Inhalt durchscheinen koennte.
                $tile = $colors->copy()
                    ->crop(new Point($column, $row), new Box(1, 1))
                    ->resize(new Box(min($cellSize, $width - $offsetX), min($cellSize, $height - $offsetY)), ImageInterface::FILTER_POINT);

                $tiles[] = [new Point($topLeftPoint->getX() + $offsetX, $topLeftPoint->getY() + $offsetY), $tile];
            }
        }

        return $tiles;
    }

    /**
     * @param list<array{PointInterface, ImageInterface}> $tiles
     */
    protected function applyMosaicArea(PointInterface $topLeftPoint, BoxInterface $dimension, array $tiles): void
    {
        foreach ($tiles as [$position, $tile]) {
            $this->image->paste($tile, $position);
        }
    }
}
