<?php declare(strict_types=1);

namespace Tests\Command\Cycles;

use App\Command\Cycles\GenerateRidesCommand;
use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Ride;
use App\Serializer\CriticalSerializerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class GenerateRidesCommandTest extends KernelTestCase
{
    public static function setUpBeforeClass(): void
    {
        // Baut den Container bei leerem Cache vorab auf; danach laesst sich http_client ersetzen.
        self::bootKernel();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        unset($_ENV['CRITICALMASS_RIDE_GENERATOR_TOKEN'], $_SERVER['CRITICALMASS_RIDE_GENERATOR_TOKEN']);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function generatorTokenProvider(): iterable
    {
        yield 'kein Token' => ['', []];
        yield 'Token gesetzt' => ['generator-token', ['X-API-Token: generator-token']];
    }

    /**
     * @param list<string> $expectedHeaders
     */
    #[DataProvider('generatorTokenProvider')]
    public function testSendsTheGeneratorTokenOnlyWhenConfigured(string $token, array $expectedHeaders): void
    {
        $_ENV['CRITICALMASS_RIDE_GENERATOR_TOKEN'] = $_SERVER['CRITICALMASS_RIDE_GENERATOR_TOKEN'] = $token;

        $kernel = self::bootKernel();

        $requests = [];
        self::getContainer()->set('http_client', new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $requests[] = [$method, $url, $options['headers']];

                return new MockResponse('[]');
            }
        ));

        $tester = new CommandTester((new Application($kernel))->find('criticalmass:cycles:generate-rides'));
        $month = (new \DateTimeImmutable('first day of next month'))->format('Y-m');
        $tester->execute(['--from' => $month, '--until' => $month, '--city' => 'hamburg', '--dry-run' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertCount(1, $requests);

        [$method, $url, $headers] = $requests[0];
        self::assertSame('POST', $method);
        self::assertStringEndsWith('/api/preview', $url);
        self::assertContains('Content-Type: application/json', $headers);
        self::assertSame($expectedHeaders, array_values(preg_grep('/^X-API-Token:/i', $headers)));
    }

    public function testAStoredRideWithoutADateAndAFailingCityDoNotStopTheOthers(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->getConnection()->beginTransaction();

        try {
            $cities = $em->createQuery('SELECT c FROM ' . City::class . ' c JOIN ' . CityCycle::class . ' y WITH y.city = c WHERE c.enabled = true AND y.disabledAt IS NULL')->getResult();
            self::assertGreaterThan(1, count($cities));

            foreach ($cities as $city) {
                $em->persist((new Ride())->setCity($city)->setTitle('Ohne Datum'));
            }

            $em->flush();
            $title = 'Erzeugt ' . bin2hex(random_bytes(4));
            $preview = (string) json_encode([['title' => $title, 'dateTime' => '2031-05-07 17:00:00'], ['title' => $title]]);

            // Bei der ersten Stadt scheitert die Pruefung selbst.
            $inner = self::getContainer()->get('validator');
            $failingCity = null;
            $validator = $this->createStub(ValidatorInterface::class);
            $validator->method('validate')->willReturnCallback(static function (Ride $ride) use ($inner, &$failingCity): ConstraintViolationListInterface {
                $failingCity ??= $ride->getCity();

                if ($ride->getCity() === $failingCity) {
                    throw new \LogicException('Pruefung gescheitert');
                }

                return $inner->validate($ride);
            });

            $tester = new CommandTester(new GenerateRidesCommand(
                $em,
                new MockHttpClient(static fn (): MockResponse => new MockResponse($preview)),
                self::getContainer()->get(CriticalSerializerInterface::class),
                $validator,
                'https://generator.example',
                '',
            ));
            $status = $tester->execute(['--from' => '2031-05', '--until' => '2031-05']);

            self::assertSame(Command::FAILURE, $status);
            self::assertInstanceOf(City::class, $failingCity);
            self::assertStringContainsString('No rides generated for: ' . $failingCity->getMainSlugString(), $tester->getDisplay());

            $rides = $em->getRepository(Ride::class)->findBy(['title' => $title]);
            self::assertGreaterThan(0, count($rides));
            self::assertNotContains($failingCity, array_map(static fn (Ride $ride): ?City => $ride->getCity(), $rides));
            self::assertNotContains(null, array_map(static fn (Ride $ride): ?\DateTime => $ride->getDateTime(), $rides));
        } finally {
            $em->getConnection()->rollBack();
        }
    }
}
