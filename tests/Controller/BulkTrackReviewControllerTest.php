<?php declare(strict_types=1);

namespace Tests\Controller;

class BulkTrackReviewControllerTest extends AbstractControllerTestCase
{
    private const REVIEW_URL = '/trackupload/review';

    public function testReviewPageRedirectsToUnifiedReview(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', self::REVIEW_URL);

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
        $this->assertStringEndsWith('/upload/review', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testReviewPageRedirectsAnonymous(): void
    {
        $client = static::createClient();

        $client->request('GET', self::REVIEW_URL);

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }
}
