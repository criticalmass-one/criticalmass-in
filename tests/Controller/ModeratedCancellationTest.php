<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Ride;
use App\Enum\RideDisabledReasonEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Absagen und Beenden durch die Administration nimmt nur sie selbst zurueck.
 * Alles andere bleibt fuer jedes Konto aenderbar. Transaktions-isoliert.
 */
class ModeratedCancellationTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';
    private const string RIDE = '/hamburg/absage-test';

    private KernelBrowser $client;
    private int $rideId;
    private int $cycleId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em()->getConnection()->beginTransaction();

        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        $ride = (new Ride())
            ->setCity($city)
            ->setTitle('Absagetest')
            ->setSlug('absage-test')
            ->setDateTime(new \DateTime('+40 days'));
        $cycle = (new CityCycle())->setCity($city)->setDayOfWeek(5)->setWeekOfMonth(0)->setLatitude(53.5)->setLongitude(10.0)->setTime(new \DateTime('19:00'));
        $this->em()->persist($ride);
        $this->em()->persist($cycle);
        $this->em()->flush();

        $this->rideId = (int) $ride->getId();
        $this->cycleId = (int) $cycle->getId();
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function ride(): Ride
    {
        $this->em()->clear();

        return $this->em()->find(Ride::class, $this->rideId) ?? self::fail('Tour fehlt');
    }

    private function cycle(): CityCycle
    {
        $this->em()->clear();

        return $this->em()->find(CityCycle::class, $this->cycleId) ?? self::fail('Zyklus fehlt');
    }

    private function cancelRideAs(string $email): void
    {
        $this->loginAs($this->client, $email);
        $form = $this->client->request('GET', self::RIDE)->filter('#disable-modal form')->form();
        $form['ride_disable[disabledReason]'] = RideDisabledReasonEnum::cases()[0]->value;
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertFalse($this->ride()->isEnabled());
    }

    private function token(string $id): string
    {
        $session = $this->client->getRequest()->getSession();
        $session->set('_csrf/' . $id, 'token');
        $session->save();

        return 'token';
    }

    private function enableForms(): int
    {
        $crawler = $this->client->request('GET', self::RIDE);
        self::assertResponseIsSuccessful('Abgesagte Touren bleiben sichtbar.');

        return $crawler->filter('form[action$="/enable"]')->count();
    }

    public function testRideCancelledByAnAccountCanBeEnabledByAnother(): void
    {
        $this->cancelRideAs('cyclist@criticalmass.in');
        self::assertFalse($this->ride()->isDisabledByModeration());

        $this->loginAs($this->client, self::USER);
        self::assertSame(1, $this->enableForms());
        $this->client->submit($this->client->getCrawler()->filter('form[action$="/enable"]')->form());

        self::assertResponseRedirects();
        self::assertTrue($this->ride()->isEnabled());
    }

    public function testRideCancelledByAnAdministratorStaysCancelledForAccounts(): void
    {
        $this->cancelRideAs(self::ADMIN);
        self::assertTrue($this->ride()->isDisabledByModeration());
        $reason = $this->ride()->getDisabledReason();

        $this->loginAs($this->client, self::USER);
        self::assertSame(0, $this->enableForms());

        $this->client->request('POST', self::RIDE . '/enable', ['_token' => $this->token('ride_enable_' . $this->rideId)]);
        self::assertResponseStatusCodeSame(403);

        // Bearbeiten geht weiter, nur ohne den Schalter.
        $crawler = $this->client->request('GET', self::RIDE . '/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name="ride[enabled]"]'));

        $ride = $this->ride();
        self::assertFalse($ride->isEnabled());
        self::assertSame($reason, $ride->getDisabledReason());

        $this->loginAs($this->client, self::ADMIN);
        self::assertSame(1, $this->enableForms());
        $this->client->submit($this->client->getCrawler()->filter('form[action$="/enable"]')->form());

        $ride = $this->ride();
        self::assertTrue($ride->isEnabled());
        self::assertFalse($ride->isDisabledByModeration());
    }

    public function testCancelledRideStaysOpenForComments(): void
    {
        $this->cancelRideAs(self::ADMIN);
        $this->loginAs($this->client, self::USER);

        $crawler = $this->client->request('GET', self::RIDE);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('#modal-add-post')->count());
        self::assertTrue($this->ride()->isOpenForPosts());
    }

    public function testCycleWithoutRidesIsEndedAndKept(): void
    {
        $this->endCycleAs(self::USER);

        self::assertNotNull($this->cycle()->getDisabledAt());
        self::assertFalse($this->cycle()->isDisabledByModeration());

        $this->client->request('GET', sprintf('/hamburg/cycles/%d/edit', $this->cycleId));
        self::assertResponseIsSuccessful();
    }

    public function testCycleEndedByAnAdministratorIsClosedForAccounts(): void
    {
        $this->endCycleAs(self::ADMIN);
        self::assertTrue($this->cycle()->isDisabledByModeration());

        $this->loginAs($this->client, self::USER);

        foreach (['GET' => ['edit', 'execute'], 'POST' => ['edit', 'execute', 'execute-persist', 'disable']] as $method => $actions) {
            foreach ($actions as $action) {
                $this->client->request($method, sprintf('/hamburg/cycles/%d/%s', $this->cycleId, $action));
                self::assertResponseStatusCodeSame(403, $method . ' ' . $action);
            }
        }

        $this->loginAs($this->client, self::ADMIN);
        $this->client->request('GET', sprintf('/hamburg/cycles/%d/edit', $this->cycleId));
        self::assertResponseIsSuccessful();
    }

    public function testEndDateSetByAnAdministratorIsProtectedUntilExtended(): void
    {
        $this->loginAs($this->client, self::ADMIN);
        $this->saveValidUntil('2026-01-31');
        self::assertTrue($this->cycle()->isDisabledByModeration());

        $this->loginAs($this->client, self::USER);
        $crawler = $this->client->request('GET', '/hamburg/cycles/list');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(sprintf('a[href$="/cycles/%d/edit"]', $this->cycleId)));
        self::assertCount(1, $crawler->filter(sprintf('a[href$="/cycles/%d/list"]', $this->cycleId)));

        $this->loginAs($this->client, self::ADMIN);
        $this->saveValidUntil('');
        self::assertFalse($this->cycle()->isDisabledByModeration());
    }

    public function testFutureEndDateSetByAnAdministratorStaysWhileTheCycleIsEditable(): void
    {
        $end = (new \DateTime('+30 days'))->format('Y-m-d');
        $this->loginAs($this->client, self::ADMIN);
        $this->saveValidUntil($end);
        self::assertTrue($this->cycle()->isDisabledByModeration());

        // Auch ein untergeschobener Wert aendert das Enddatum nicht.
        $this->loginAs($this->client, self::USER);
        $crawler = $this->client->request('GET', sprintf('/hamburg/cycles/%d/edit', $this->cycleId));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[name="city_cycle[validUntil]"][disabled]'));
        $form = $crawler->filter('form[name="city_cycle"]')->form();
        $values = $form->getPhpValues();
        $values['city_cycle']['validUntil'] = '';
        $values['city_cycle']['location'] = 'Neuer Treffpunkt';
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseIsSuccessful();

        $cycle = $this->cycle();
        self::assertSame('Neuer Treffpunkt', $cycle->getLocation());
        self::assertSame($end, $cycle->getValidUntil()?->format('Y-m-d'));

        // Speichern ohne neues Enddatum laesst das Kennzeichen stehen.
        $this->loginAs($this->client, self::ADMIN);
        $this->saveValidUntil($end);
        self::assertTrue($this->cycle()->isDisabledByModeration());
        $this->saveValidUntil('');
        self::assertFalse($this->cycle()->isDisabledByModeration());
    }

    #[TestWith(['v1'])]
    #[TestWith(['v2'])]
    public function testOnlyAdministratorsEndACycleWithAnAdministratorsEndDate(string $design): void
    {
        $end = (new \DateTime('+30 days'))->format('Y-m-d');
        $this->loginAs($this->client, self::ADMIN);
        $this->saveValidUntil($end);
        $disable = sprintf('form[action$="/cycles/%d/disable"]', $this->cycleId);

        $this->loginAs($this->client, self::USER);
        $this->client->getCookieJar()->set(new Cookie('cm_design', $design));
        $crawler = $this->client->request('GET', '/hamburg/cycles/list');
        self::assertCount(1, $crawler->filter(sprintf('a[href$="/cycles/%d/edit"]', $this->cycleId)));
        self::assertCount(0, $crawler->filter($disable));
        $this->client->request('POST', sprintf('/hamburg/cycles/%d/disable', $this->cycleId));
        self::assertResponseStatusCodeSame(403);
        self::assertSame($end, $this->cycle()->getValidUntil()?->format('Y-m-d'));

        $this->loginAs($this->client, self::ADMIN);
        self::assertCount(1, $this->client->request('GET', '/hamburg/cycles/list')->filter($disable));
    }

    public function testEndDateSetByAnAccountStaysOpenForOthers(): void
    {
        $this->loginAs($this->client, self::USER);
        $this->saveValidUntil((new \DateTime('+30 days'))->format('Y-m-d'));
        self::assertFalse($this->cycle()->isDisabledByModeration());

        $this->loginAs($this->client, 'cyclist@criticalmass.in');
        $this->saveValidUntil('');
        self::assertNull($this->cycle()->getValidUntil());
    }

    private function saveValidUntil(string $date): void
    {
        $crawler = $this->client->request('GET', sprintf('/hamburg/cycles/%d/edit', $this->cycleId));
        $form = $crawler->filter('form[name="city_cycle"]')->form();
        $form['city_cycle[validUntil]'] = $date;
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
    }

    private function endCycleAs(string $email): void
    {
        $this->loginAs($this->client, $email);
        $crawler = $this->client->request('GET', '/hamburg/cycles/list');
        $this->client->submit($crawler->filter(sprintf('form[action$="/cycles/%d/disable"]', $this->cycleId))->form());
        self::assertResponseRedirects();
    }

    /**
     * Fuehrt $sql aus, nachdem die naechste Anfrage Tour oder Zyklus geladen und die Rechte
     * geprueft hat: der Stand, den eine gleichzeitige Aenderung hinterlaesst.
     *
     * @param list<mixed> $parameters
     */
    private function changeMeanwhile(string $sql, array $parameters): void
    {
        $done = false;
        static::getContainer()->get('event_dispatcher')->addListener(
            KernelEvents::CONTROLLER_ARGUMENTS,
            function () use (&$done, $sql, $parameters): void {
                if (!$done) {
                    $done = true;
                    $this->em()->getConnection()->executeStatement($sql, $parameters);
                }
            },
            -1000,
        );
    }

    private function cancelMeanwhileAsAdministration(): void
    {
        $this->changeMeanwhile(
            'UPDATE ride SET enabled = false, disabledbymoderation = true, disabledreasonmessage = ? WHERE id = ?',
            ['Grund der Administration', $this->rideId],
        );
    }

    public function testEnablingRespectsACancellationMadeInTheMeantime(): void
    {
        $this->cancelRideAs(self::USER);
        $this->enableForms();
        $token = $this->token('ride_enable_' . $this->rideId);
        $this->cancelMeanwhileAsAdministration();

        $this->client->request('POST', self::RIDE . '/enable', ['_token' => $token]);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->ride()->isEnabled());
        self::assertTrue($this->ride()->isDisabledByModeration());
    }

    public function testEditingRespectsACancellationMadeInTheMeantime(): void
    {
        $this->cancelRideAs(self::USER);
        $form = $this->client->request('GET', self::RIDE . '/edit')->filter('form[name="ride"]')->form();
        $values = $form->getPhpValues();
        $values['ride']['enabled'] = '1';
        $this->cancelMeanwhileAsAdministration();

        $this->client->request('POST', $form->getUri(), $values);

        self::assertFalse($this->ride()->isEnabled());
        self::assertTrue($this->ride()->isDisabledByModeration());
    }

    public function testCancellingRespectsACancellationMadeInTheMeantime(): void
    {
        $this->loginAs($this->client, self::USER);
        $form = $this->client->request('GET', self::RIDE)->filter('#disable-modal form')->form([
            'ride_disable[disabledReason]' => RideDisabledReasonEnum::cases()[0]->value,
            'ride_disable[disabledReasonMessage]' => 'Anderer Grund',
        ]);
        $this->cancelMeanwhileAsAdministration();

        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertSame('Grund der Administration', $this->ride()->getDisabledReasonMessage());
    }

    public function testEditingACycleRespectsAnEndDateSetInTheMeantime(): void
    {
        $end = (new \DateTime('+30 days'))->format('Y-m-d');
        $this->loginAs($this->client, self::USER);
        $form = $this->client->request('GET', sprintf('/hamburg/cycles/%d/edit', $this->cycleId))->filter('form[name="city_cycle"]')->form([
            'city_cycle[validUntil]' => (new \DateTime('+300 days'))->format('Y-m-d'),
        ]);
        $this->changeMeanwhile('UPDATE city_cycle SET validuntil = ?, disabledbymoderation = true WHERE id = ?', [$end, $this->cycleId]);

        $this->client->submit($form);

        self::assertSame($end, $this->cycle()->getValidUntil()?->format('Y-m-d'));
        self::assertTrue($this->cycle()->isDisabledByModeration());
    }

    public function testEndingACycleRespectsAnEndDateSetInTheMeantime(): void
    {
        $this->loginAs($this->client, self::USER);
        $form = $this->client->request('GET', '/hamburg/cycles/list')->filter(sprintf('form[action$="/cycles/%d/disable"]', $this->cycleId))->form();
        $this->changeMeanwhile('UPDATE city_cycle SET validuntil = ?, disabledbymoderation = true WHERE id = ?', [(new \DateTime('+30 days'))->format('Y-m-d'), $this->cycleId]);

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->cycle()->getDisabledAt());
    }
}
