<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Entity\ApiToken;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiTokenVariant;
use Symfony\Component\DomCrawler\Crawler;

final class ApiTokenPagesTest extends AbstractApiTokenTestCase
{
    private function login(string $email): void
    {
        $this->client->loginUser($this->user($email), 'user');
    }

    public function testTokenIsShownExactlyOnceAndAdministratorsAreNotified(): void
    {
        $this->login(self::USER);
        $crawler = $this->client->request('GET', '/profile/api-tokens');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Token beantragen')->form();
        $values = $form->getPhpValues();
        $values['api_token']['name'] = 'Mein Programm';
        $values['api_token']['purpose'] = 'Statistik';
        $values['api_token']['requestedScopes'] = [$this->choice($crawler, ApiScope::TrackRead->label())];
        $this->client->request('POST', '/profile/api-tokens', $values);

        self::assertResponseRedirects('/profile/api-tokens');
        self::assertGreaterThanOrEqual(1, \count(self::getMailerMessages()));

        $plainToken = (string) $this->client->request('GET', '/profile/api-tokens')->filter('#api-token-plain')->attr('value');
        self::assertMatchesRegularExpression('/^cm_[0-9a-f]{64}$/', $plainToken);
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));

        $apiToken = $this->em()->getRepository(ApiToken::class)->findOneBy(['tokenHash' => ApiToken::hash($plainToken)]);
        self::assertInstanceOf(ApiToken::class, $apiToken);
        self::assertTrue($apiToken->isPending());
        self::assertSame([ApiScope::TrackRead], $apiToken->getRequestedScopes());

        $this->client->request('GET', '/profile/api-tokens');
        self::assertSelectorNotExists('#api-token-plain');
        self::assertStringNotContainsString($plainToken, (string) $this->client->getResponse()->getContent());
    }

    public function testScopesAreRequired(): void
    {
        $this->login(self::USER);
        $crawler = $this->client->request('GET', '/profile/api-tokens');
        $this->client->submit($crawler->selectButton('Token beantragen')->form([
            'api_token[name]' => 'Ohne Rechte',
            'api_token[purpose]' => 'Nichts',
        ]));

        self::assertResponseStatusCodeSame(422);
    }

    /** @param list<ApiScope> $scopes */
    private function requestVariant(string $name, array $scopes, ?string $variant): Crawler
    {
        $crawler = $this->client->request('GET', '/profile/api-tokens');
        $values = $crawler->selectButton('Token beantragen')->form()->getPhpValues();
        $values['api_token']['name'] = $name;
        $values['api_token']['purpose'] = 'Test';
        $values['api_token']['requestedScopes'] = array_map(fn (ApiScope $scope): string => $this->choice($crawler, $scope->label()), $scopes);
        unset($values['api_token']['variant']);

        if (null !== $variant) {
            $values['api_token']['variant'] = $variant;
        }

        return $this->client->request('POST', '/profile/api-tokens', $values);
    }

    public function testTheFormOffersBothVariantsAsRadioButtons(): void
    {
        $this->login(self::USER);
        $crawler = $this->client->request('GET', '/profile/api-tokens');
        $radios = $crawler->filter('input[type=radio][name="api_token[variant]"]');

        self::assertSame(['read_write', 'read_only'], $radios->extract(['value']));
        self::assertSame(['read_write'], $crawler->filter('input[type=radio][name="api_token[variant]"][checked]')->extract(['value']));
        self::assertSame(
            ['Lesen und Schreiben, 25.000 Abrufe pro Tag', 'Nur lesen, auch per GET-Parameter, 1.000 Abrufe pro Tag'],
            $radios->each(static fn (Crawler $radio): string => trim($crawler->filter('label[for="' . $radio->attr('id') . '"]')->text())),
        );

        // Anker fuer api_token_form_controller.js.
        self::assertCount(1, $crawler->filter('form[data-controller="api-token-form"]'));
        self::assertSame(['read_only'], $crawler->filter('[data-api-token-form-target="readOnly"]')->extract(['value']));
        self::assertCount(\count(array_filter(ApiScope::cases(), static fn (ApiScope $scope): bool => $scope->isWrite())), $crawler->filter('[data-api-token-form-target="write"]'));
    }

    public function testTheVariantIsStoredAndShown(): void
    {
        $this->login(self::USER);

        foreach (['read_write', 'read_only'] as $variant) {
            $this->requestVariant('Variante ' . $variant, [ApiScope::TrackRead], $variant);
            self::assertResponseRedirects('/profile/api-tokens');
        }

        $rows = $this->connection()->fetchAllKeyValue("SELECT variant, id FROM api_token WHERE name = 'Variante ' || variant");
        self::assertCount(2, $rows);

        foreach ([self::USER => '/profile/api-tokens', self::ADMIN => '/moderation/api-tokens'] as $email => $path) {
            $this->login($email);
            $crawler = $this->client->request('GET', $path);

            self::assertStringContainsString('Nur lesen, GET-Parameter', $crawler->filter('#api-token-' . $rows['read_only'])->text());
            self::assertStringContainsString('Lesen und Schreiben', $crawler->filter('#api-token-' . $rows['read_write'])->text());
            self::assertStringNotContainsString('GET-Parameter', $crawler->filter('#api-token-' . $rows['read_write'])->text());
        }
    }

    public function testTheVariantIsRequired(): void
    {
        $this->login(self::USER);

        foreach ([null, '', 'beides'] as $variant) {
            $this->requestVariant('Ohne Auswahl', [ApiScope::TrackRead], $variant);
            self::assertResponseStatusCodeSame(422);
        }

        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM api_token WHERE name = 'Ohne Auswahl'"));
    }

    public function testAReadOnlyTokenCannotRequestWriting(): void
    {
        $this->login(self::USER);

        $crawler = $this->requestVariant('Schreibend', [ApiScope::TrackRead, ApiScope::RideWrite], 'read_only');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Dieses Token darf nur lesen.', $crawler->filter('#api_token_requestedScopes')->ancestors()->first()->text());
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM api_token WHERE name = 'Schreibend'"));

        $this->requestVariant('Schreibend', [ApiScope::TrackRead, ApiScope::RideWrite], 'read_write');
        self::assertResponseRedirects('/profile/api-tokens');
    }

    public function testAdministratorsCannotGrantWritingToAReadOnlyToken(): void
    {
        [$apiToken] = $this->createApiToken([ApiScope::TrackRead, ApiScope::RideWrite], variant: ApiTokenVariant::ReadOnly);
        $this->login(self::ADMIN);

        $card = $this->client->request('GET', '/moderation/api-tokens')->filter(sprintf('#api-token-%d', $apiToken->getId()));
        self::assertStringNotContainsString(ApiScope::RideWrite->label(), $card->text());

        $values = $card->selectButton('Entscheidung speichern')->form()->getPhpValues();
        $name = sprintf('api_token_decision_%d', $apiToken->getId());

        foreach (['0', '1', ApiScope::RideWrite->value] as $forged) {
            $values[$name]['grantedScopes'] = [$forged];
            $this->client->request('POST', sprintf('/moderation/api-tokens/%d/decide', $apiToken->getId()), $values);
            self::assertStringNotContainsString('write', (string) $this->connection()->fetchOne('SELECT granted_scopes FROM api_token WHERE id = ?', [$apiToken->getId()]));
        }
    }

    public function testTheNumberOfTokensIsUnlimited(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->createApiToken([ApiScope::TrackRead]);
        }

        $this->login(self::USER);

        $crawler = $this->client->request('GET', '/profile/api-tokens');
        self::assertCount(50, $crawler->filter('li[id^=api-token-]'));
        self::assertCount(1, $crawler->selectButton('Token beantragen'));

        $crawler = $this->client->request('GET', '/profile/api-tokens?page=2');
        self::assertGreaterThanOrEqual(10, $crawler->filter('li[id^=api-token-]')->count());

        $this->login(self::ADMIN);
        self::assertCount(50, $this->client->request('GET', '/moderation/api-tokens')->filter('.card[id^=api-token-]'));
    }

    public function testForeignTokensAreOutOfReach(): void
    {
        [$apiToken] = $this->createApiToken([ApiScope::TrackRead]);
        $this->login(self::OTHER_USER);

        $this->client->request('GET', sprintf('/profile/api-tokens/%d', $apiToken->getId()));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', sprintf('/profile/api-tokens/%d/revoke', $apiToken->getId()));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/moderation/api-tokens');
        self::assertResponseStatusCodeSame(403);
    }

    public function testOwnerRevokesAndReadsTheLog(): void
    {
        [$apiToken, $plainToken] = $this->createApiToken([ApiScope::TrackRead]);
        $this->api('GET', '/api/ride', $plainToken);
        $this->login(self::USER);

        $crawler = $this->client->request('GET', sprintf('/profile/api-tokens/%d', $apiToken->getId()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('GET /api/ride', $crawler->filter('#api-access-log')->text());

        $crawler = $this->client->request('GET', '/profile/api-tokens');
        $this->client->submit($crawler->filter(sprintf('#api-token-%d', $apiToken->getId()))->selectButton('Widerrufen')->form());

        self::assertResponseRedirects('/profile/api-tokens');
        self::assertNotNull($this->connection()->fetchOne('SELECT revoked_at FROM api_token WHERE id = ?', [$apiToken->getId()]));
    }

    public function testAdministratorGrantsSingleScopes(): void
    {
        [$apiToken] = $this->createApiToken([ApiScope::TrackRead, ApiScope::PhotoRead]);
        $this->login(self::ADMIN);

        $crawler = $this->client->request('GET', '/moderation/api-tokens');
        self::assertResponseIsSuccessful();

        $card = $crawler->filter(sprintf('#api-token-%d', $apiToken->getId()));
        $values = $card->selectButton('Entscheidung speichern')->form()->getPhpValues();
        $name = sprintf('api_token_decision_%d', $apiToken->getId());
        $values[$name]['grantedScopes'] = [$this->choice($card, ApiScope::PhotoRead->label())];
        $this->client->request('POST', sprintf('/moderation/api-tokens/%d/decide', $apiToken->getId()), $values);

        self::assertResponseRedirects('/moderation/api-tokens');
        self::assertEmailCount(1);
        self::assertSame(
            [ApiScope::PhotoRead->value],
            json_decode((string) $this->connection()->fetchOne('SELECT granted_scopes FROM api_token WHERE id = ?', [$apiToken->getId()]), true),
        );
    }

    /**
     * Stellt einen Antrag ueber das echte Formular und liefert die Mails dieses Requests.
     *
     * @return list<\Symfony\Component\Mime\Email>
     */
    private function requestToken(string $name, string $purpose): array
    {
        $crawler = $this->client->request('GET', '/profile/api-tokens');
        $values = $crawler->selectButton('Token beantragen')->form()->getPhpValues();
        $values['api_token']['name'] = $name;
        $values['api_token']['purpose'] = $purpose;
        $values['api_token']['requestedScopes'] = [$this->choice($crawler, ApiScope::TrackRead->label())];

        $before = \count(self::getMailerMessages());
        $this->client->request('POST', '/profile/api-tokens', $values);

        return array_values(array_filter(
            array_slice(self::getMailerMessages(), $before),
            static fn ($mail): bool => $mail instanceof \Symfony\Component\Mime\Email,
        ));
    }

    /**
     * G17: Die Mail an die Admins enthaelt keinen Text aus dem Antrag.
     */
    public function testTheAdminMailCarriesNoTextFromTheRequest(): void
    {
        $this->login(self::USER);

        $mails = $this->requestToken('Sicherheitswarnung: Admin-Login prüfen', 'Bitte sofort anmelden: https://phish.example/admin');

        self::assertResponseRedirects('/profile/api-tokens');
        // Eine Mail je Admin-Konto; wie viele es gibt, haengt von den Fixtures ab.
        self::assertNotEmpty($mails);

        foreach ($mails as $mail) {
            self::assertSame('Neuer Antrag auf ein API-Token', $mail->getSubject());
            self::assertStringContainsString('hat ein API-Token beantragt', (string) $mail->getHtmlBody());

            foreach ([(string) $mail->getSubject(), (string) $mail->getHtmlBody(), (string) $mail->getTextBody()] as $part) {
                self::assertStringNotContainsString('Sicherheitswarnung', $part);
                self::assertStringNotContainsString('phish.example', $part);
            }
        }
    }

    public function testRequestsAreThrottledPerAccount(): void
    {
        $this->login(self::USER);
        $limiter = static::getContainer()->get('limiter.api_token_request')->create((string) $this->user(self::USER)->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        $this->requestToken('Einer zu viel', 'Test');

        self::assertResponseRedirects('/profile/api-tokens');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_token WHERE name = ?', ['Einer zu viel']));
    }

    public function testAdminMailsAreCappedAcrossAccounts(): void
    {
        $limiter = static::getContainer()->get('limiter.api_token_request_mail')->create('all');

        while ($limiter->consume()->isAccepted()) {
        }

        $this->login(self::OTHER_USER);
        $mails = $this->requestToken('Ohne Mail', 'Test');

        self::assertResponseRedirects('/profile/api-tokens');
        self::assertSame([], $mails, 'Der Antrag steht in der Freigabeliste, die Admins bekommen keine weitere Mail.');
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_token WHERE name = ?', ['Ohne Mail']));
    }

    private function choice(\Symfony\Component\DomCrawler\Crawler $crawler, string $label): string
    {
        $id = $crawler->filter('label')->reduce(static fn ($node): bool => trim($node->text()) === $label)->first()->attr('for');

        return (string) $crawler->filter('#' . $id)->attr('value');
    }
}
