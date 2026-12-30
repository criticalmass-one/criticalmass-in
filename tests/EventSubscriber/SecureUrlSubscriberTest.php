<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\Criticalmass\Captcha\CaptchaInterface;
use App\EventSubscriber\SecureUrlSubscriber;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mime\Email;

final class SecureUrlSubscriberTest extends WebTestCase
{
    public function testTheLoginLinkUsesHttpsWhateverTheRequestSays(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::getContainer()->set(CaptchaInterface::class, new class implements CaptchaInterface {
            public function checkCaptcha(Request $request): bool
            {
                return true;
            }
        });
        // In Produktion registriert ihn der Container.
        self::getContainer()->get('event_dispatcher')->addSubscriber(new SecureUrlSubscriber(self::getContainer()->get('router')->getContext()));

        $form = $client->request('GET', 'http://localhost/login')->filter('input[name="login[email]"]')->closest('form')->form();
        $form['login[email]'] = 'cyclist@criticalmass.in';
        $client->submit($form);

        self::assertFalse($client->getRequest()->isSecure());
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString('https://localhost/login_check?', (string) $mail->getHtmlBody());
        self::assertStringNotContainsString('http://localhost/login_check', (string) $mail->getHtmlBody());
    }

    public function testTheSchemeSurvivesASubRequest(): void
    {
        self::bootKernel();
        $context = self::getContainer()->get('router')->getContext();
        self::getContainer()->get('event_dispatcher')->addSubscriber(new SecureUrlSubscriber($context));

        $request = Request::create('http://localhost/login');
        self::getContainer()->get('request_stack')->push($request);
        self::getContainer()->get('http_kernel')->handle(Request::create('http://localhost/robots-gibt-es-nicht'), HttpKernelInterface::SUB_REQUEST);

        self::assertSame('https', $context->getScheme());
    }

    public function testItIsRegisteredInProductionOnly(): void
    {
        $attributes = (new \ReflectionClass(SecureUrlSubscriber::class))->getAttributes(When::class);

        self::assertSame(['prod'], array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->env, $attributes));
    }
}
