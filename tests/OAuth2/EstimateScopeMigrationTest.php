<?php declare(strict_types=1);

namespace Tests\OAuth2;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use Psr\Log\NullLogger;

final class EstimateScopeMigrationTest extends AbstractOAuth2FlowTestCase
{
    public function testRegisteredClientsMayRequestTheNewScope(): void
    {
        $rides = $this->registerClient(['ride:read', 'ride:write']);
        $current = $this->registerClient(['ride:read', 'estimate:read']);
        $cities = $this->registerClient(['city:read']);

        $this->migrate('up');

        self::assertSame(['ride:read', 'ride:write', 'estimate:read'], $this->scopes($rides));
        self::assertSame(['ride:read', 'estimate:read'], $this->scopes($current));
        self::assertSame(['city:read'], $this->scopes($cities));

        $this->client->loginUser($this->createUser(), 'user');
        $token = $this->exchangeCode($rides, $this->obtainCode($rides, 'ride:read estimate:read'));
        self::assertSame(['ride:read', 'estimate:read'], self::scopesOf($token['access_token']));

        $this->migrate('down');

        self::assertSame(['ride:read', 'ride:write'], $this->scopes($rides));
        self::assertSame(['city:read'], $this->scopes($cities));
    }

    /**
     * @return list<string>
     */
    private function scopes(string $clientId): array
    {
        $this->em()->clear();

        return array_map(strval(...), $this->em()->find(Client::class, $clientId)?->getScopes() ?? []);
    }

    private function migrate(string $direction): void
    {
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261224211500.php';

        // Ueber den Namen, weil migrations/ nicht im Autoloader steht.
        $class = 'DoctrineMigrations\\Version20261224211500';
        $migration = new $class($this->em()->getConnection(), new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->em()->getConnection()->executeStatement($query->getStatement());
        }
    }
}
