<?php

use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

// ClockMock muss das namespaced time() anlegen, BEVOR irgendein Test Code aus
// diesem Namespace ausfuehrt: PHP merkt sich beim ersten Aufruf, welches time()
// eine Aufrufstelle meint. Laeuft vorher z. B. ein Test der Staedteliste ohne
// Mock, bleibt die Stelle fuer den ganzen Lauf beim globalen time(), und ein
// spaeteres ClockMock::register() im Test wirkt nicht mehr. Solange keine Uhr
// gestellt ist (withClockMock(false)), liefert der Mock die echte Zeit.
ClockMock::register(App\Repository\RideRepository::class);
ClockMock::register(App\Criticalmass\ApiToken\ApiTokenDailyLimit::class);
ClockMock::register(App\Entity\PlannedRoute::class);

if (file_exists(dirname(__DIR__).'/config/bootstrap.php')) {
    require dirname(__DIR__).'/config/bootstrap.php';
} elseif (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

// Note: Fixtures should be loaded manually before running tests if needed:
// php bin/console doctrine:database:drop --env=test --force
// php bin/console doctrine:database:create --env=test
// php bin/console doctrine:schema:create --env=test
// php bin/console doctrine:fixtures:load --env=test --no-interaction
