<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

abstract class AbstractControllerTestCase extends WebTestCase
{
    protected function getUser(string $email): User
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    protected function loginAs(KernelBrowser $client, string $email): void
    {
        $user = $this->getUser($email);
        $this->resetForumLimiters($user);
        $client->loginUser($user, 'user');
    }

    /**
     * Die Forum-Drosseln zaehlen je Konto und ueberdauern den Testlauf
     * (var/cache/test). Viele Tests eroeffnen Themen mit denselben Fixture-Konten;
     * ohne Zuruecksetzen hinge ihr Ergebnis von der Reihenfolge ab.
     */
    protected function resetForumLimiters(User $user): void
    {
        $container = static::getContainer();

        foreach (['forum_post', 'forum_thread'] as $limiter) {
            $container->get('limiter.' . $limiter)->create((string) $user->getId())->reset();
        }

        foreach (['forum_notification', 'create_city', 'create_cycle', 'create_ride', 'create_subride', 'ride_change'] as $limiter) {
            $container->get('limiter.' . $limiter)->create('user-' . $user->getId())->reset();
        }
    }

    /**
     * Oeffnet einen Anmeldelink wie aus der Mail und bestaetigt die Zwischenseite.
     * Der GET allein meldet nicht an (login_link.check_post_only).
     */
    protected function consumeLoginLink(KernelBrowser $client, string $link): void
    {
        $crawler = $client->request('GET', $link);

        self::assertResponseIsSuccessful();

        $client->submit($crawler->selectButton('Anmelden')->form());
    }

    protected function loginViaForm(KernelBrowser $client, string $username, string $password): KernelBrowser
    {
        $crawler = $client->request('GET', '/login');

        // Check if we got redirected
        if ($client->getResponse()->isRedirection()) {
            $crawler = $client->followRedirect();
        }

        // Find the login form
        $form = $crawler->filter('form')->form();

        $form->setValues([
            '_username' => $username,
            '_password' => $password,
        ]);

        $client->submit($form);

        if ($client->getResponse()->isRedirection()) {
            $client->followRedirect();
        }

        return $client;
    }
}