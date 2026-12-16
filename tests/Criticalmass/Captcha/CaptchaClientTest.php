<?php declare(strict_types=1);

namespace Tests\Criticalmass\Captcha;

use App\Criticalmass\Captcha\CaptchaClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

final class CaptchaClientTest extends TestCase
{
    private const string SOLUTION = '{"sitekey":"site-key","salt":"abc","nonce":42}';

    public function testAcceptedSolutionPassesAndSendsVisitorData(): void
    {
        $sent = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = ['method' => $method, 'url' => $url, 'body' => json_decode($options['body'], true)];

            return new MockResponse('{"success":true,"verdict":"human"}', ['http_code' => 200]);
        });

        self::assertTrue($this->captcha($httpClient)->checkCaptcha($this->request(self::SOLUTION)));
        self::assertSame('POST', $sent['method']);
        self::assertSame('https://captcha.example.com/api/v1/verify', $sent['url']);
        self::assertSame('api-secret', $sent['body']['secret']);
        self::assertSame('site-key', $sent['body']['sitekey']);
        self::assertSame(42, $sent['body']['solution']['nonce']);
        self::assertSame('203.0.113.7', $sent['body']['remoteip']);
        self::assertSame('TestBrowser/1.0', $sent['body']['useragent']);
    }

    public function testRejectedSolutionFails(): void
    {
        $httpClient = new MockHttpClient(new MockResponse('{"success":false,"error":"invalid_pow"}', ['http_code' => 400]));

        self::assertFalse($this->captcha($httpClient)->checkCaptcha($this->request(self::SOLUTION)));
    }

    public function testMissingSolutionIsSentAsEmptyObject(): void
    {
        $body = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$body): MockResponse {
            $body = $options['body'];

            return new MockResponse('{"success":false}', ['http_code' => 400]);
        });

        self::assertFalse($this->captcha($httpClient)->checkCaptcha($this->request(null)));
        self::assertStringContainsString('"solution":{}', (string) $body);
    }

    public function testInvalidJsonFailsWithoutAskingTheServer(): void
    {
        $httpClient = new MockHttpClient(function (): MockResponse {
            self::fail('The captcha server must not be asked');
        });

        self::assertFalse($this->captcha($httpClient)->checkCaptcha($this->request('not json')));
    }

    public function testUnreachableServerFails(): void
    {
        $httpClient = new MockHttpClient(function (): MockResponse {
            throw new TransportException('Connection refused');
        });

        self::assertFalse($this->captcha($httpClient)->checkCaptcha($this->request(self::SOLUTION)));
    }

    public function testWrongSecretFails(): void
    {
        $httpClient = new MockHttpClient(new MockResponse('{"success":false,"error":"invalid_secret"}', ['http_code' => 403]));

        self::assertFalse($this->captcha($httpClient)->checkCaptcha($this->request(self::SOLUTION)));
    }

    private function captcha(MockHttpClient $httpClient): CaptchaClient
    {
        return new CaptchaClient($httpClient, new NullLogger(), 'https://captcha.example.com/', 'site-key', 'api-secret');
    }

    private function request(?string $solution): Request
    {
        return new Request(
            request: null === $solution ? [] : [CaptchaClient::SOLUTION_FIELD => $solution],
            server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_USER_AGENT' => 'TestBrowser/1.0'],
        );
    }
}
