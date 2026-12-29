<?php declare(strict_types=1);

namespace Tests\Validator;

use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Criticalmass\Geo\TrackFile\TrackFileLimits;
use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use App\Validator\Constraint\ValidTrackFile;
use App\Validator\ValidTrackFileValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Tests\Criticalmass\Geo\FitService\FitFileBuilder;

/**
 * @extends ConstraintValidatorTestCase<ValidTrackFileValidator>
 */
final class ValidTrackFileValidatorTest extends ConstraintValidatorTestCase
{
    private const string FIT_FIXTURE = __DIR__ . '/../Criticalmass/Geo/FitService/fixtures/road-cycling.fit';

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function createValidator(): ValidTrackFileValidator
    {
        return new ValidTrackFileValidator(new TrackFileNormalizer(new FitToGpxConverter(), new TcxToGpxConverter()));
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'valid_track_');
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $originalName, null, null, true);
    }

    private static function trkpts(int $count, float $startLat = 53.0, float $startLon = 10.0): string
    {
        $points = '';

        for ($i = 0; $i < $count; ++$i) {
            $time = (new \DateTimeImmutable('2024-01-01 12:00:00', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', $i))->format('Y-m-d\TH:i:s\Z');
            $points .= sprintf('<trkpt lat="%.6f" lon="%.6f"><time>%s</time></trkpt>', $startLat + $i * 0.001, $startLon + $i * 0.001, $time);
        }

        return $points;
    }

    private static function gpx(string $trackContent): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1"><trk>' . $trackContent . '</trk></gpx>';
    }

    private static function tcx(int $count): string
    {
        $trackpoints = '';

        for ($i = 0; $i < $count; ++$i) {
            $time = (new \DateTimeImmutable('2024-01-01 12:00:00', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', $i))->format('Y-m-d\TH:i:s\Z');
            $trackpoints .= sprintf('<Trackpoint><Time>%s</Time><Position><LatitudeDegrees>%.6f</LatitudeDegrees><LongitudeDegrees>%.6f</LongitudeDegrees></Position></Trackpoint>', $time, 53.0 + $i * 0.001, 10.0 + $i * 0.001);
        }

        return '<?xml version="1.0" encoding="UTF-8"?><TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2"><Activities><Activity Sport="Biking"><Id>2024-01-01T12:00:00Z</Id><Lap StartTime="2024-01-01T12:00:00Z"><Track>'
            . $trackpoints
            . '</Track></Lap></Activity></Activities></TrainingCenterDatabase>';
    }

    private function assertSingleViolation(string $expectedTemplate): void
    {
        $violations = $this->context->getViolations();

        self::assertCount(1, $violations);
        self::assertSame($expectedTemplate, $violations[0]->getMessageTemplate());
    }

    #[Test]
    public function nullIsValid(): void
    {
        $this->validator->validate(null, new ValidTrackFile());

        $this->assertNoViolation();
    }

    // --- gültige Dateien je Format ---------------------------------------------------

    #[Test]
    public function validGpxIsAccepted(): void
    {
        $this->validator->validate($this->upload(self::gpx('<trkseg>' . self::trkpts(60) . '</trkseg>'), 'ride.gpx'), new ValidTrackFile());

        $this->assertNoViolation();
    }

    #[Test]
    public function gpxWithoutExtensionIsTreatedAsGpx(): void
    {
        $this->validator->validate($this->upload(self::gpx('<trkseg>' . self::trkpts(60) . '</trkseg>'), 'upload'), new ValidTrackFile());

        $this->assertNoViolation();
    }

    #[Test]
    public function gpxWithMultipleSegmentsIsAccepted(): void
    {
        $gpx = self::gpx('<trkseg>' . self::trkpts(30) . '</trkseg><trkseg>' . self::trkpts(30, 54.0, 11.0) . '</trkseg>');

        $this->validator->validate($this->upload($gpx, 'ride.gpx'), new ValidTrackFile());

        $this->assertNoViolation();
    }

    #[Test]
    public function validFitIsAcceptedBeforeConversion(): void
    {
        $this->validator->validate(new UploadedFile(self::FIT_FIXTURE, 'road-cycling.fit', null, null, true), new ValidTrackFile());

        $this->assertNoViolation();
    }

    #[Test]
    public function validTcxIsAccepted(): void
    {
        $this->validator->validate($this->upload(self::tcx(60), 'ride.tcx'), new ValidTrackFile());

        $this->assertNoViolation();
    }

    #[Test]
    public function gzippedGpxIsAccepted(): void
    {
        $this->validator->validate($this->upload((string) gzencode(self::gpx('<trkseg>' . self::trkpts(60) . '</trkseg>')), 'ride.gpx.gz'), new ValidTrackFile());

        $this->assertNoViolation();
    }

    #[Test]
    public function gzippedFitIsAccepted(): void
    {
        $this->validator->validate($this->upload((string) gzencode((string) file_get_contents(self::FIT_FIXTURE)), '12345.fit.gz'), new ValidTrackFile());

        $this->assertNoViolation();
    }

    #[Test]
    public function gzippedTcxIsAccepted(): void
    {
        $this->validator->validate($this->upload((string) gzencode(self::tcx(60)), '12345.tcx.gz'), new ValidTrackFile());

        $this->assertNoViolation();
    }

    // --- ungültige GPX-Dateien -------------------------------------------------------

    #[Test]
    public function gpxThatIsNoXmlIsRejected(): void
    {
        $constraint = new ValidTrackFile();
        $this->validator->validate($this->upload('this is not xml at all', 'ride.gpx'), $constraint);

        $this->assertSingleViolation($constraint->noXmlMessage);
    }

    #[Test]
    public function xmlWithoutTrackPointsIsRejected(): void
    {
        $constraint = new ValidTrackFile();
        $this->validator->validate($this->upload('<?xml version="1.0"?><gpx version="1.1"><wpt lat="53.0" lon="10.0"/></gpx>', 'ride.gpx'), $constraint);

        $this->assertSingleViolation($constraint->noGpxStructureMessage);
    }

    #[Test]
    public function gpxWithTooFewPointsAcrossSegmentsIsRejected(): void
    {
        $constraint = new ValidTrackFile();
        $gpx = self::gpx('<trkseg>' . self::trkpts(20) . '</trkseg><trkseg>' . self::trkpts(20, 54.0, 11.0) . '</trkseg>');

        $this->validator->validate($this->upload($gpx, 'ride.gpx'), $constraint);

        $this->assertSingleViolation($constraint->notEnoughCoordsMessage);
    }

    #[Test]
    public function gpxWithInvalidCoordinateInSecondSegmentIsRejected(): void
    {
        $constraint = new ValidTrackFile();
        $gpx = self::gpx('<trkseg>' . self::trkpts(30) . '</trkseg><trkseg><trkpt lat="invalid" lon="10.0"><time>2024-01-01T12:00:00Z</time></trkpt>' . self::trkpts(29, 54.0, 11.0) . '</trkseg>');

        $this->validator->validate($this->upload($gpx, 'ride.gpx'), $constraint);

        $this->assertSingleViolation($constraint->noLatitudeLongitudeMessage);
    }

    #[Test]
    public function gpxWithMissingTimeInSecondSegmentIsRejected(): void
    {
        $constraint = new ValidTrackFile();
        $gpx = self::gpx('<trkseg>' . self::trkpts(30) . '</trkseg><trkseg><trkpt lat="54.000000" lon="11.000000"></trkpt>' . self::trkpts(29, 54.001, 11.001) . '</trkseg>');

        $this->validator->validate($this->upload($gpx, 'ride.gpx'), $constraint);

        $this->assertSingleViolation($constraint->noDateTimeMessage);
    }

    #[Test]
    public function gpxWithBrokenTimeIsRejected(): void
    {
        $constraint = new ValidTrackFile();
        $gpx = self::gpx('<trkseg><trkpt lat="53.000000" lon="10.000000"><time>kein Datum</time></trkpt>' . self::trkpts(60) . '</trkseg>');

        $this->validator->validate($this->upload($gpx, 'ride.gpx'), $constraint);

        $this->assertSingleViolation($constraint->noDateTimeMessage);
    }

    #[Test]
    public function gpxWithCoordinateOutOfRangeIsRejected(): void
    {
        $constraint = new ValidTrackFile();
        $gpx = self::gpx('<trkseg><trkpt lat="123.0" lon="10.0"><time>2024-01-01T12:00:00Z</time></trkpt>' . self::trkpts(60) . '</trkseg>');

        $this->validator->validate($this->upload($gpx, 'ride.gpx'), $constraint);

        $this->assertSingleViolation($constraint->noLatitudeLongitudeMessage);
    }

    #[Test]
    public function gpxWithIntegerCoordinatesIsAccepted(): void
    {
        $gpx = self::gpx('<trkseg><trkpt lat="53" lon="-0"><time>2024-01-01T11:59:00Z</time></trkpt>' . self::trkpts(60) . '</trkseg>');

        $this->validator->validate($this->upload($gpx, 'ride.gpx'), new ValidTrackFile());

        $this->assertNoViolation();
    }

    // --- ungültige Dateien der anderen Formate ---------------------------------------

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function unreadableFiles(): iterable
    {
        yield 'FIT' => ['this is clearly not a FIT file', 'ride.fit', 'FIT'];
        yield 'TCX ohne XML' => ['this is not xml', 'ride.tcx', 'TCX'];
        yield 'TCX ohne Aktivität' => ['<?xml version="1.0"?><TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2"/>', 'ride.tcx', 'TCX'];
        yield 'FIT.GZ mit kaputtem Inhalt' => [(string) gzencode('not a fit file'), 'ride.fit.gz', 'FIT'];
        yield 'TCX.GZ mit kaputtem Inhalt' => [(string) gzencode('not a tcx file'), 'ride.tcx.gz', 'TCX'];
    }

    #[Test]
    #[DataProvider('unreadableFiles')]
    public function unreadableFileIsRejected(string $content, string $originalName, string $format): void
    {
        $constraint = new ValidTrackFile();
        $this->validator->validate($this->upload($content, $originalName), $constraint);

        $this->assertSingleViolation($constraint->unreadableMessage);
        self::assertSame($format, $this->context->getViolations()[0]->getParameters()['{{ format }}']);
    }

    #[Test]
    public function gzippedGarbageInsideIsRejected(): void
    {
        $constraint = new ValidTrackFile();
        $this->validator->validate($this->upload((string) gzencode('still not a track'), 'ride.gpx.gz'), $constraint);

        $this->assertSingleViolation($constraint->noXmlMessage);
    }

    #[Test]
    public function tcxWithTooFewPointsIsRejected(): void
    {
        $constraint = new ValidTrackFile();
        $this->validator->validate($this->upload(self::tcx(10), 'ride.tcx'), $constraint);

        $this->assertSingleViolation($constraint->notEnoughCoordsMessage);
    }

    /**
     * Fund G1: eine präparierte .fit.gz von wenigen hundert Byte hielt einen Worker über
     * eine Minute fest — und auf der Tourseite wurde sie zweimal geparst.
     */
    #[Test]
    public function craftedFitGzIsRejectedQuickly(): void
    {
        $constraint = new ValidTrackFile();
        $start = microtime(true);

        $this->validator->validate($this->upload((string) gzencode(FitFileBuilder::tinyRecords(TrackFileLimits::MAX_POINTS + 1), 9), 'evil.fit.gz'), $constraint);

        self::assertLessThan(1.0, microtime(true) - $start);
        $this->assertSingleViolation($constraint->unreadableMessage);
        self::assertSame(TrackFileLimits::tooManyPointsMessage(), $this->context->getViolations()[0]->getParameters()['{{ reason }}']);
    }

    #[Test]
    public function oversizedGpxIsRejectedWithoutParsing(): void
    {
        $constraint = new ValidTrackFile();
        $this->validator->validate($this->upload(str_repeat(' ', TrackFileLimits::maxContentBytes('gpx') + 1), 'ride.gpx'), $constraint);

        $this->assertSingleViolation($constraint->unreadableMessage);
        self::assertSame(TrackFileLimits::tooLargeMessage(TrackFileLimits::maxContentBytes('gpx')), $this->context->getViolations()[0]->getParameters()['{{ reason }}']);
    }
}
