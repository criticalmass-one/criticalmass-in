<?php declare(strict_types=1);

namespace Tests\Controller\Api\Security;

use App\Entity\City;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Controller\Api\AbstractApiControllerTestCase;

/**
 * Schreibzugriffe auf /api nur angemeldet oder mit gueltigem Dienst-Token;
 * Lesen bleibt oeffentlich.
 *
 * Als Ziel dient POST /api/city/{slug}/activity mit kaputtem Rumpf: Wer an der
 * Zugriffskontrolle vorbeikommt, bekommt vom Controller 400 ("Invalid JSON"),
 * ohne dass etwas gespeichert wird. 401 heisst: die Anfrage kam nie an.
 */
class ApiWriteAccessTest extends AbstractApiControllerTestCase
{
    private function activityPath(): string
    {
        $city = $this->entityManager->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        return sprintf('/api/city/%s/activity', $city->getMainSlugString());
    }

    private function postBrokenActivity(): void
    {
        $this->client->request('POST', $this->activityPath(), [], [], ['CONTENT_TYPE' => 'application/json'], 'kein json');
    }

    #[TestDox('Anonymes Schreiben auf /api endet in 401 als JSON, nicht in einer Umleitung auf /login')]
    public function testAnonymousWriteIsRejectedWith401(): void
    {
        $this->postBrokenActivity();

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertStringContainsString('X-Criticalmass-Token', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('Anonymes PUT auf den Wetter-Endpunkt (weather-fetcher ohne Token) endet in 401')]
    public function testAnonymousPutIsRejected(): void
    {
        $this->client->request('PUT', '/api/hamburg/2011-06-24/weather', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');

        self::assertResponseStatusCodeSame(401);
    }

    #[TestDox('Ein falsches Dienst-Token endet in 401')]
    public function testWrongServiceTokenIsRejected(): void
    {
        $this->actAsOwnService('falsch');
        $this->postBrokenActivity();

        self::assertResponseStatusCodeSame(401);
    }

    #[TestDox('Mit gueltigem Dienst-Token kommt die Anfrage beim Controller an')]
    public function testValidServiceTokenPassesAccessControl(): void
    {
        $this->actAsOwnService();
        $this->postBrokenActivity();

        self::assertResponseStatusCodeSame(400);
    }

    #[TestDox('Angemeldet kommt die Anfrage beim Controller an (Browser mit Sitzung)')]
    public function testLoggedInUserPassesAccessControl(): void
    {
        $this->loginAsApiUser();
        $this->postBrokenActivity();

        self::assertResponseStatusCodeSame(400);
    }

    #[TestDox('Lesen bleibt ohne Anmeldung moeglich')]
    public function testAnonymousReadIsAllowed(): void
    {
        $this->client->request('GET', '/api/city');

        self::assertResponseIsSuccessful();
    }

    #[TestDox('Ein falsches Token stoert Lesezugriffe nicht')]
    public function testWrongTokenDoesNotBreakReads(): void
    {
        $this->actAsOwnService('falsch');
        $this->client->request('GET', '/api/city');

        self::assertResponseIsSuccessful();
    }
}
