<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Design\DesignChoice;
use App\Entity\City;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Tests\Controller\AbstractControllerTestCase;

/** Neue Ansicht ueber das Cookie; alles in einer Transaktion, die am Ende zurueckgerollt wird. */
abstract class AbstractV2TestCase extends AbstractControllerTestCase
{
    protected const string USER = 'testuser@criticalmass.in';
    protected const string ADMIN = 'admin@criticalmass.in';

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['FEATURE_DESIGN_V2'] = 'true';

        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->useDesign(DesignChoice::V2);
        $this->em()->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        unset($_ENV['FEATURE_DESIGN_V2']);
        $connection = $this->em()->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    protected function useDesign(string $design): void
    {
        $this->client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, $design));
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function hamburg(): City
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        return $city;
    }

    protected function assertNewDesign(): void
    {
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
    }
}
