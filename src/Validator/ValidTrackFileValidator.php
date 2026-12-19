<?php declare(strict_types=1);

namespace App\Validator;

use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use App\Validator\Constraint\ValidTrackFile;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class ValidTrackFileValidator extends ConstraintValidator
{
    public function __construct(
        private readonly TrackFileNormalizer $trackFileNormalizer,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidTrackFile) {
            throw new UnexpectedTypeException($constraint, ValidTrackFile::class);
        }

        // Ohne Datei gibt es nichts zu prüfen; Pflichtfeld ist Sache von NotNull/NotBlank.
        if (null === $value || '' === $value) {
            return;
        }

        if (!$value instanceof File) {
            throw new UnexpectedTypeException($value, File::class);
        }

        $originalName = $value instanceof UploadedFile ? $value->getClientOriginalName() : $value->getFilename();

        try {
            $normalized = $this->trackFileNormalizer->normalize($value->getPathname(), $originalName);
        } catch (\RuntimeException $exception) {
            $this->context->buildViolation($constraint->unreadableMessage)
                ->setParameter('{{ format }}', strtoupper(TrackFileNormalizer::detectFormat($originalName)))
                ->setParameter('{{ reason }}', $exception->getMessage())
                ->addViolation();

            return;
        }

        $this->validateGpx($normalized->gpxXml, $constraint);
    }

    private function validateGpx(string $gpxXml, ValidTrackFile $constraint): void
    {
        // LIBXML_NONET: keine Netzzugriffe; Entitäten werden bewusst nicht ersetzt (kein XXE).
        $previous = libxml_use_internal_errors(true);

        try {
            $gpx = new \SimpleXMLElement($gpxXml, LIBXML_NONET);
        } catch (\Exception) {
            $this->context->buildViolation($constraint->noXmlMessage)->addViolation();

            return;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $points = [];

        foreach ($gpx->trk as $track) {
            foreach ($track->trkseg as $segment) {
                foreach ($segment->trkpt as $point) {
                    $points[] = $point;
                }
            }
        }

        if (0 === count($points)) {
            $this->context->buildViolation($constraint->noGpxStructureMessage)->addViolation();

            return;
        }

        if (count($points) <= ValidTrackFile::MINIMUM_POINTS) {
            $this->context->buildViolation($constraint->notEnoughCoordsMessage)
                ->setParameter('{{ limit }}', (string) ValidTrackFile::MINIMUM_POINTS)
                ->addViolation();

            return;
        }

        foreach ($points as $point) {
            if (!self::isCoordinate((string) $point['lat'], 90.0) || !self::isCoordinate((string) $point['lon'], 180.0)) {
                $this->context->buildViolation($constraint->noLatitudeLongitudeMessage)->addViolation();

                return;
            }
        }

        foreach ($points as $point) {
            $time = trim((string) $point->time);

            if ('' === $time) {
                $this->context->buildViolation($constraint->noDateTimeMessage)->addViolation();

                return;
            }

            try {
                new \DateTimeImmutable($time);
            } catch (\Exception) {
                $this->context->buildViolation($constraint->noDateTimeMessage)->addViolation();

                return;
            }
        }
    }

    private static function isCoordinate(string $value, float $limit): bool
    {
        $value = trim($value);

        return is_numeric($value) && abs((float) $value) <= $limit;
    }
}
