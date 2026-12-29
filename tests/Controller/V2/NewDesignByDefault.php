<?php declare(strict_types=1);

namespace Tests\Controller\V2;

/**
 * Lässt die Tests der alten Ansicht unverändert gegen die neue laufen.
 */
trait NewDesignByDefault
{
    protected function setUp(): void
    {
        $_ENV['FEATURE_DESIGN_V2'] = 'true';
        $_ENV['DESIGN_DEFAULT'] = 'v2';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        unset($_ENV['FEATURE_DESIGN_V2'], $_ENV['DESIGN_DEFAULT']);
    }

    public function testTheNewDesignIsActive(): void
    {
        $client = static::createClient();
        $client->request('GET', '/login');

        self::assertSelectorExists('body.cm-v2');
    }
}
