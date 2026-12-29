<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Entity\ApiToken;
use App\Security\ApiToken\ApiScope;

final class ApiTokenModerationTest extends AbstractV2TestCase
{
    /** @param list<ApiScope> $scopes */
    private function token(array $scopes = [ApiScope::RideRead, ApiScope::CityRead]): ApiToken
    {
        $token = (new ApiToken($this->getUser(self::USER)))->setName('Kartenprojekt')->setPurpose('Touren zeigen')->setRequestedScopes($scopes);
        $token->generate();
        $this->em()->persist($token);
        $this->em()->flush();

        return $token;
    }

    private function log(ApiToken $token): void
    {
        $this->em()->getConnection()->insert('api_access_log', [
            'created_at' => '2026-12-01 10:00:00', 'method' => 'GET', 'path' => '/api/hamburg', 'status' => 403,
            'duration_ms' => 12, 'ip' => '192.0.2.0', 'missing_scope' => 'track:read', 'api_token_id' => $token->getId(),
        ]);
    }

    public function testAdministratorDecidesAndRevokes(): void
    {
        $token = $this->token();
        $id = (int) $token->getId();
        $this->loginAs($this->client, self::ADMIN);

        $card = $this->client->request('GET', '/moderation/api-tokens')->filter('#api-token-' . $id);
        $this->assertNewDesign();
        self::assertStringContainsString('wartet auf Freigabe', $card->text());
        self::assertStringNotContainsString('matomo-init', (string) $this->client->getResponse()->getContent());

        $form = $card->selectButton('Entscheidung speichern')->form();
        $values = $form->getPhpValues();
        $values[$form->getName()]['grantedScopes'] = [$card->filter('input[type="checkbox"]')->first()->attr('value')];
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects();

        $card = $this->client->followRedirect()->filter('#api-token-' . $id);
        self::assertStringContainsString('freigegeben', $card->text());
        self::assertCount(1, $this->em()->find(ApiToken::class, $id)->getGrantedScopes());

        $this->client->submit($card->selectButton('Widerrufen')->form());
        self::assertResponseRedirects();
        self::assertStringContainsString('widerrufen', $this->client->followRedirect()->filter('#api-token-' . $id)->text());
    }

    public function testAccessLogForAdministratorAndOwner(): void
    {
        $token = $this->token();
        $this->log($token);

        foreach ([self::ADMIN => '/moderation/api-tokens/%d', self::USER => '/profile/api-tokens/%d'] as $email => $path) {
            $this->loginAs($this->client, $email);
            $this->client->request('GET', sprintf($path, $token->getId()));

            $this->assertNewDesign();
            self::assertSelectorTextContains('#api-access-log', '/api/hamburg');
            self::assertSelectorTextContains('#api-access-log', 'track:read');
            self::assertSelectorExists(sprintf('.cm-crumb a[href="%s"]', \dirname($path)));
            self::assertStringNotContainsString('matomo-init', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testUsersDoNotReachTheModerationPage(): void
    {
        $this->loginAs($this->client, self::USER);
        $this->client->request('GET', '/moderation/api-tokens');

        self::assertResponseStatusCodeSame(403);
    }
}
