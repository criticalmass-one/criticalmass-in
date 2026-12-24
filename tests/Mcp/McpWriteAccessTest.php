<?php declare(strict_types=1);

namespace Tests\Mcp;

/**
 * Die Zustimmung zu einem Schreib-Scope allein genuegt nicht: Ohne ROLE_ADMIN
 * bleiben nur die lesenden Werkzeuge.
 */
final class McpWriteAccessTest extends AbstractMcpTestCase
{
    public function testUserCannotWriteDespiteGrantedScope(): void
    {
        $city = $this->createCity('Unveraendert');
        // Nur city:write anzufragen, lehnt /authorize fuer Nicht-Admins gleich
        // ab (es bliebe nichts zuzustimmen); mit einem Lese-Scope gibt es ein
        // Token, aber ohne den Schreib-Scope.
        $token = $this->obtainAccessToken('city:read city:write');

        $result = $this->callTool($token, 'update_city', [
            'citySlug' => $city->getMainSlugString(),
            'city' => ['title' => 'Uebernommen'],
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Fehlender Scope', $result['text']);

        $cityId = $city->getId();
        $this->em()->clear();
        self::assertSame(
            'Critical Mass Unveraendert',
            $this->em()->getRepository(\App\Entity\City::class)->find($cityId)?->getTitle(),
        );
    }

    public function testUserSeesOnlyReadTools(): void
    {
        $token = $this->obtainAccessToken('ride:read ride:write photo:write');

        $names = array_column($this->rpc($token, 'tools/list')['result']['tools'], 'name');

        self::assertContains('get_ride', $names);
        self::assertNotContains('create_ride', $names);
        self::assertNotContains('delete_photo', $names);
    }
}
