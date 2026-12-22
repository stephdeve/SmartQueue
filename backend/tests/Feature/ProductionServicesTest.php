<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\TestCase;

/**
 * Services externes gratuits utilisés en production : e-mail (Brevo, API HTTPS).
 */
class ProductionServicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_reset_email_is_sent_through_the_brevo_https_api(): void
    {
        $requests = [];
        $this->app->instance(HttpClientInterface::class, new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requests) {
                $requests[] = compact('method', 'url', 'options');

                return new MockResponse('{"messageId":"<1@smtp-relay.brevo.com>"}', ['http_code' => 201]);
            }
        ));
        config([
            'mail.default' => 'brevo',
            'mail.mailers.brevo.key' => 'cle-de-test',
            'mail.from.address' => 'no-reply@smartq.test',
            'mail.from.name' => 'SmartQ',
        ]);

        $user = User::factory()->create(['email' => 'awa@example.com']);
        $this->postJson('/api/auth/forgot', ['email' => $user->email])->assertOk();

        $this->assertCount(1, $requests);
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame('https://api.brevo.com/v3/smtp/email', $requests[0]['url']);
        $this->assertContains('api-key: cle-de-test', $requests[0]['options']['headers']);

        $payload = json_decode($requests[0]['options']['body'], true);
        $this->assertSame('awa@example.com', $payload['to'][0]['email']);
        $this->assertSame('no-reply@smartq.test', $payload['sender']['email']);
        $this->assertStringContainsString('reset-password?token=', $payload['htmlContent']);
    }
}
