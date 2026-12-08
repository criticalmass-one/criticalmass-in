<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Ride;
use App\Entity\Subride;
use App\Repository\RideRepository;

/**
 * Mini-Masses kopieren, wenn es nichts zu kopieren gibt.
 *
 * `RideRepository::getPreviousRideWithSubrides()` endet auf
 * `getOneOrNullResult()` — in einer Stadt, in der noch nie Mini-Masses
 * eingetragen wurden, gibt es keine fruehere Tour, und die Methode liefert
 * null. Das Template rechnete nicht damit und rief `object_path(null)` auf.
 *
 * Getroffen hat das echte Menschen: Am 06.09.2026 um 17:20 Uhr bekam jemand
 * aus Koeln auf `/koeln/2026-09-27/preparecopysubrides` einen 500er, direkt
 * von der Tourenseite kommend. Ein zweiter Fall liegt am 30.08.2026.
 *
 * Es ist dieselbe Familie wie der Fotofehler in #1522 — ein Controller, der
 * null durchreicht, und ein Template, das es nicht erwartet.
 */
class SubrideCopyWithoutPreviousRideTest extends AbstractControllerTestCase
{
    /**
     * Der Fall des Koelner Nutzers: nichts zu kopieren.
     *
     * Die Lage wird hergestellt statt gesucht — eine Tour, vor der es in ihrer
     * Stadt ueberhaupt keine gibt. Ein Test, der sich eine passende Tour aus
     * den Fixtures sucht, haengt sonst davon ab, was andere Tests vorher in
     * die Datenbank geschrieben haben; genau daran ist die erste Fassung im
     * Suitenlauf gescheitert, waehrend sie allein gruen war.
     */
    public function testThePageExplainsItselfWhenThereIsNothingToCopy(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get('doctrine')->getManager();

        $stadt = $entityManager->getRepository(\App\Entity\City::class)->findOneBy([]);
        self::assertNotNull($stadt, 'Die Fixtures liefern mindestens eine Stadt.');

        $erste = new Ride();
        $erste->setCity($stadt);
        $erste->setTitle('Die allererste Tour');
        $erste->setDateTime(new \DateTime('1990-01-01 18:00'));
        $erste->setCreatedAt(new \DateTime());
        $erste->setUpdatedAt(new \DateTime());
        $erste->setEnabled(true);
        $entityManager->persist($erste);
        $entityManager->flush();

        self::assertNull(
            static::getContainer()->get(RideRepository::class)->getPreviousRideWithSubrides($erste),
            'Vor der allerersten Tour kann es keinen Vorgaenger geben.'
        );

        $this->loginAs($client, $this->irgendeineEmail($entityManager));

        $client->request('GET', sprintf(
            '/%s/%s/preparecopysubrides',
            $stadt->getMainSlugString(),
            $erste->getDateTime()->format('Y-m-d')
        ));

        self::assertResponseIsSuccessful('Auch ohne Vorgaenger hat die Seite eine Antwort.');
        self::assertStringContainsString(
            'noch keine frühere Tour mit Mini-Masses',
            (string) $client->getResponse()->getContent(),
            'Und sagt, warum nichts zu holen ist.'
        );

        $entityManager->remove($erste);
        $entityManager->flush();
    }

    private function irgendeineEmail(\Doctrine\ORM\EntityManagerInterface $entityManager): string
    {
        $nutzer = $entityManager->getRepository(\App\Entity\User::class)->findOneBy([]);
        self::assertNotNull($nutzer, 'Die Fixtures liefern mindestens einen Nutzer.');

        return (string) $nutzer->getEmail();
    }

    /**
     * Der gute Fall bleibt: Gibt es einen Vorgaenger mit Mini-Masses, nennt
     * die Seite ihn beim Namen.
     *
     * Der Test legt sich diese Lage selbst an, statt sie in den Fixtures zu
     * suchen — sonst haette er sich uebersprungen, sobald die Fixtures sie
     * nicht mehr hergeben, und dabei gruen ausgesehen.
     */
    public function testTheRideToCopyFromIsNamedWhenThereIsOne(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get('doctrine')->getManager();

        $stadt = $entityManager->getRepository(\App\Entity\City::class)->findOneBy([]);
        self::assertNotNull($stadt, 'Die Fixtures liefern mindestens eine Stadt.');

        $vorgaenger = new Ride();
        $vorgaenger->setCity($stadt);
        $vorgaenger->setTitle('Tour mit Mini-Masses');
        $vorgaenger->setDateTime(new \DateTime('-2 months'));
        $vorgaenger->setCreatedAt(new \DateTime());
        $vorgaenger->setUpdatedAt(new \DateTime());
        $vorgaenger->setEnabled(true);
        $entityManager->persist($vorgaenger);

        $minimass = new Subride();
        $minimass->setRide($vorgaenger);
        $minimass->setTitle('Nordroute');
        $minimass->setDateTime(new \DateTime('-2 months'));
        $entityManager->persist($minimass);

        $spaeter = new Ride();
        $spaeter->setCity($stadt);
        $spaeter->setTitle('Tour ohne Mini-Masses');
        $spaeter->setDateTime(new \DateTime('+2 months'));
        $spaeter->setCreatedAt(new \DateTime());
        $spaeter->setUpdatedAt(new \DateTime());
        $spaeter->setEnabled(true);
        $entityManager->persist($spaeter);

        $entityManager->flush();

        $this->loginAs($client, $this->irgendeineEmail($entityManager));

        $client->request('GET', sprintf(
            '/%s/%s/preparecopysubrides',
            $stadt->getMainSlugString(),
            $spaeter->getDateTime()->format('Y-m-d')
        ));

        self::assertResponseIsSuccessful();

        // Welche Tour die Abfrage tatsaechlich waehlt, entscheidet sie selbst:
        // Es ist die juengste vor dieser, und das kann auch eine aus den
        // Fixtures sein. Geprueft wird deshalb gegen ihre Wahl, nicht gegen
        // einen geratenen Titel.
        $gewaehlt = static::getContainer()->get(RideRepository::class)
            ->getPreviousRideWithSubrides($spaeter);
        self::assertNotNull($gewaehlt, 'Jetzt gibt es einen Vorgaenger mit Mini-Masses.');

        $inhalt = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('können die folgenden Mini-Masses kopiert werden', $inhalt);
        self::assertStringContainsString((string) $gewaehlt->getTitle(), $inhalt);

        $entityManager->remove($minimass);
        $entityManager->remove($vorgaenger);
        $entityManager->remove($spaeter);
        $entityManager->flush();
    }

    /**
     * Der Knopf „Kopieren“ selbst: `/{stadt}/{alte Tour}/copysubrides/{neues Datum}`.
     *
     * Der `RideValueResolver` loest eine Tour nur fuer ein Argument namens
     * `$ride` auf. Die Aktion nannte ihres `$oldRide`; seit Symfony 8 springt
     * dafuer kein EntityValueResolver mehr ein, und der Aufruf endete mit 500
     * („requires the "$oldRide" argument that could not be resolved“).
     *
     * Die Uhrzeit der Mini-Mass wandert unveraendert mit, nur der Tag wechselt.
     */
    public function testTheSubridesAreCopiedToTheRideOfTheNewDate(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get('doctrine')->getManager();

        [$stadt, $alt, $neu] = $this->zweiTourenMitEinerMiniMass($entityManager);
        $altId = $alt->getId();
        $neuId = $neu->getId();

        $this->loginAs($client, $this->irgendeineEmail($entityManager));

        // Der Knopf der Vorbereitungsseite wird gedrueckt, damit Formular und
        // Aktion denselben Vertrag pruefen: POST, Feld `_token`, Token-ID
        // `subride_copy_<ID der Quelltour>`.
        $formular = $this->kopierFormular($client, $stadt);

        self::assertSame('POST', $formular->getMethod());
        self::assertStringEndsWith(
            sprintf('/%s/1991-03-01/copysubrides/1991-04-05', $stadt->getMainSlugString()),
            $formular->getUri()
        );

        $client->submit($formular);

        self::assertResponseRedirects(sprintf('/%s/1991-04-05', $stadt->getMainSlugString()));

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $entityManager->clear();

        $kopien = $entityManager->getRepository(Subride::class)->findBy(['ride' => $neuId]);
        self::assertCount(1, $kopien, 'Die eine Mini-Mass haengt jetzt auch an der neuen Tour.');
        self::assertSame('Nordroute', $kopien[0]->getTitle());
        self::assertSame(
            '1991-04-05 17:15:00',
            $kopien[0]->getDateTime()->format('Y-m-d H:i:s'),
            'Neuer Tag, alte Uhrzeit.'
        );
        self::assertCount(
            1,
            $entityManager->getRepository(Subride::class)->findBy(['ride' => $altId]),
            'Das Vorbild bleibt, wo es war.'
        );

        $this->raeumeAuf($entityManager, [$altId, $neuId]);
    }

    /**
     * Wer das Formular ein zweites Mal abschickt (Doppelklick, Zurueck-Knopf),
     * landet wieder auf der Tour, ohne dass die Mini-Masses doppelt entstehen:
     * Kopieren wird nur angeboten, solange die Zieltour keine hat.
     */
    public function testCopyingTwiceDoesNotDuplicateTheSubrides(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get('doctrine')->getManager();

        [$stadt, $alt, $neu] = $this->zweiTourenMitEinerMiniMass($entityManager);
        $ids = [$alt->getId(), $neu->getId()];

        $this->loginAs($client, $this->irgendeineEmail($entityManager));

        $formular = $this->kopierFormular($client, $stadt);

        $client->submit($formular);
        self::assertResponseRedirects(sprintf('/%s/1991-04-05', $stadt->getMainSlugString()));

        static::getContainer()->get('doctrine')->getManager()->clear();

        $client->submit($formular);
        self::assertResponseRedirects(sprintf('/%s/1991-04-05', $stadt->getMainSlugString()));

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $entityManager->clear();

        self::assertCount(
            1,
            $entityManager->getRepository(Subride::class)->findBy(['ride' => $ids[1]]),
            'Auch nach dem zweiten Abschicken haengt nur eine Mini-Mass an der neuen Tour.'
        );

        $this->raeumeAuf($entityManager, $ids);
    }

    /**
     * Kopieren schreibt, also nicht per GET: Ein Link oder ein vorab ladender
     * Browser darf nichts ausloesen.
     */
    public function testCopyingByGetIsNotAllowed(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get('doctrine')->getManager();

        [$stadt, $alt, $neu] = $this->zweiTourenMitEinerMiniMass($entityManager);
        $ids = [$alt->getId(), $neu->getId()];

        $this->loginAs($client, $this->irgendeineEmail($entityManager));

        $client->request('GET', sprintf('/%s/1991-03-01/copysubrides/1991-04-05', $stadt->getMainSlugString()));

        self::assertResponseStatusCodeSame(405);
        $this->assertNichtsKopiert($ids[1]);

        $this->raeumeAuf(static::getContainer()->get('doctrine')->getManager(), $ids);
    }

    /**
     * Ohne Token oder mit einem falschen ist Schluss, bevor etwas kopiert wird.
     *
     * @param array<string, string> $felder
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ungueltigeTokens')]
    public function testCopyingWithoutAValidTokenIsForbidden(array $felder): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get('doctrine')->getManager();

        [$stadt, $alt, $neu] = $this->zweiTourenMitEinerMiniMass($entityManager);
        $ids = [$alt->getId(), $neu->getId()];

        $this->loginAs($client, $this->irgendeineEmail($entityManager));

        $client->request(
            'POST',
            sprintf('/%s/1991-03-01/copysubrides/1991-04-05', $stadt->getMainSlugString()),
            $felder
        );

        self::assertResponseStatusCodeSame(403);
        $this->assertNichtsKopiert($ids[1]);

        $this->raeumeAuf(static::getContainer()->get('doctrine')->getManager(), $ids);
    }

    /**
     * @return iterable<string, array{0: array<string, string>}>
     */
    public static function ungueltigeTokens(): iterable
    {
        yield 'ohne Token' => [[]];
        yield 'falsches Token' => [['_token' => 'falsch']];
    }

    /**
     * Am Zieldatum gibt es keine Tour: Das ist eine Adresse, die auf nichts
     * zeigt, also 404 — vorher lief die Aktion mit null weiter.
     */
    public function testCopyingToADateWithoutARideIsNotFound(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get('doctrine')->getManager();

        [$stadt, $alt, $neu] = $this->zweiTourenMitEinerMiniMass($entityManager);
        $ids = [$alt->getId(), $neu->getId()];

        $this->loginAs($client, $this->irgendeineEmail($entityManager));

        // Das Token gilt der Quelltour, nicht dem Ziel — das Formular der
        // echten Zieltour liefert also ein gueltiges.
        $token = $this->kopierFormular($client, $stadt)->get('_token')->getValue();

        $client->request(
            'POST',
            sprintf('/%s/1991-03-01/copysubrides/1991-06-15', $stadt->getMainSlugString()),
            ['_token' => $token]
        );

        self::assertResponseStatusCodeSame(404);

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $this->raeumeAuf($entityManager, $ids);
    }

    /**
     * Ein Datum, das keines ist, ist ebenfalls 404 und kein Serverfehler.
     */
    public function testCopyingToSomethingThatIsNoDateIsNotFound(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get('doctrine')->getManager();

        [$stadt, $alt, $neu] = $this->zweiTourenMitEinerMiniMass($entityManager);
        $ids = [$alt->getId(), $neu->getId()];

        $this->loginAs($client, $this->irgendeineEmail($entityManager));

        // Das Token gilt der Quelltour, nicht dem Ziel — das Formular der
        // echten Zieltour liefert also ein gueltiges.
        $token = $this->kopierFormular($client, $stadt)->get('_token')->getValue();

        $client->request(
            'POST',
            sprintf('/%s/1991-03-01/copysubrides/irgendwann', $stadt->getMainSlugString()),
            ['_token' => $token]
        );

        self::assertResponseStatusCodeSame(404);

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $this->raeumeAuf($entityManager, $ids);
    }

    /**
     * Zwei Touren in einem Jahr, in dem die Fixtures nichts haben, die aeltere
     * mit einer Mini-Mass um 17:15 Uhr.
     *
     * @return array{0: \App\Entity\City, 1: Ride, 2: Ride}
     */
    private function zweiTourenMitEinerMiniMass(\Doctrine\ORM\EntityManagerInterface $entityManager): array
    {
        $stadt = $entityManager->getRepository(\App\Entity\City::class)->findOneBy([]);
        self::assertNotNull($stadt, 'Die Fixtures liefern mindestens eine Stadt.');

        $touren = [];

        foreach (['1991-03-01 12:00:00' => 'Tour mit Mini-Mass', '1991-04-05 12:00:00' => 'Tour danach'] as $zeit => $titel) {
            $tour = new Ride();
            $tour->setCity($stadt);
            $tour->setTitle($titel);
            $tour->setDateTime(new \DateTime($zeit));
            $tour->setCreatedAt(new \DateTime());
            $tour->setUpdatedAt(new \DateTime());
            $tour->setEnabled(true);
            $entityManager->persist($tour);
            $touren[] = $tour;
        }

        $minimass = new Subride();
        $minimass->setRide($touren[0]);
        $minimass->setTitle('Nordroute');
        $minimass->setDateTime(new \DateTime('1991-03-01 17:15:00'));
        $entityManager->persist($minimass);

        $entityManager->flush();

        // Der Test teilt sich den EntityManager mit dem Aufruf. Ohne clear()
        // bekaeme die Aktion die Tour von hier, deren Mini-Mass-Sammlung nie
        // befuellt wurde, statt sie wie im Betrieb aus der Datenbank zu laden.
        $entityManager->clear();

        return [$stadt, $touren[0], $touren[1]];
    }

    /**
     * Das Formular hinter dem Knopf „Kopieren“ auf der Vorbereitungsseite der
     * spaeteren Tour.
     */
    private function kopierFormular(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, \App\Entity\City $stadt): \Symfony\Component\DomCrawler\Form
    {
        $crawler = $client->request('GET', sprintf('/%s/1991-04-05/preparecopysubrides', $stadt->getMainSlugString()));

        self::assertResponseIsSuccessful();

        static::getContainer()->get('doctrine')->getManager()->clear();

        return $crawler->selectButton('Kopieren')->form();
    }

    private function assertNichtsKopiert(int $neuId): void
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $entityManager->clear();

        self::assertCount(
            0,
            $entityManager->getRepository(Subride::class)->findBy(['ride' => $neuId]),
            'An der neuen Tour haengt nichts.'
        );
    }

    /**
     * @param list<int> $rideIds
     */
    private function raeumeAuf(\Doctrine\ORM\EntityManagerInterface $entityManager, array $rideIds): void
    {
        foreach ($entityManager->getRepository(Subride::class)->findBy(['ride' => $rideIds]) as $subride) {
            $entityManager->remove($subride);
        }

        $entityManager->flush();

        foreach ($entityManager->getRepository(Ride::class)->findBy(['id' => $rideIds]) as $ride) {
            $entityManager->remove($ride);
        }

        $entityManager->flush();
    }
}
