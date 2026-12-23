<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\TestCase;

/**
 * Services externes gratuits utilisés en production : e-mail par API HTTPS (Gmail
 * ou Brevo), le plan gratuit de Render bloquant le SMTP.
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

    /**
     * Client HTTP simulé pour Google : jeton d'accès, puis envoi par l'API Gmail.
     *
     * @param  array<int, array<string, mixed>>  $requests
     */
    private function fakeGoogle(array &$requests, ?MockResponse $tokenResponse = null): void
    {
        $this->app->instance(HttpClientInterface::class, new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requests, $tokenResponse) {
                $requests[] = compact('method', 'url', 'options');

                if ($url === 'https://oauth2.googleapis.com/token') {
                    return $tokenResponse ?? new MockResponse('{"access_token":"ya29.jeton-test","expires_in":3599}');
                }

                return new MockResponse('{"id":"18c0ffee","threadId":"18c0ffee"}');
            }
        ));
        config([
            'mail.default' => 'gmail',
            'mail.mailers.gmail.client_id' => 'client-test.apps.googleusercontent.com',
            'mail.mailers.gmail.client_secret' => 'secret-test',
            'mail.mailers.gmail.refresh_token' => '1//refresh-test',
            'mail.from.address' => 'smartq.test@gmail.com',
            'mail.from.name' => 'SmartQ',
        ]);
    }

    /** Message RFC 2822 envoyé à Gmail (champ raw en base64url), décodé. */
    private function gmailRawMessage(array $request): string
    {
        $raw = json_decode($request['options']['body'], true)['raw'];

        return quoted_printable_decode(base64_decode(strtr($raw, '-_', '+/')));
    }

    public function test_password_reset_email_is_sent_through_the_gmail_https_api(): void
    {
        $requests = [];
        $this->fakeGoogle($requests);

        $user = User::factory()->create(['email' => 'awa@example.com']);
        $this->postJson('/api/auth/forgot', ['email' => $user->email])->assertOk();

        $this->assertCount(2, $requests);

        // 1. Jeton d'accès obtenu avec le jeton d'actualisation.
        $this->assertSame('https://oauth2.googleapis.com/token', $requests[0]['url']);
        parse_str($requests[0]['options']['body'], $form);
        $this->assertSame('refresh_token', $form['grant_type']);
        $this->assertSame('1//refresh-test', $form['refresh_token']);
        $this->assertSame('client-test.apps.googleusercontent.com', $form['client_id']);

        // 2. Message envoyé par l'API Gmail, avec ce jeton.
        $this->assertSame('POST', $requests[1]['method']);
        $this->assertSame('https://gmail.googleapis.com/gmail/v1/users/me/messages/send', $requests[1]['url']);
        $this->assertContains('Authorization: Bearer ya29.jeton-test', $requests[1]['options']['headers']);

        $message = $this->gmailRawMessage($requests[1]);
        $this->assertStringContainsString('To: awa@example.com', $message);
        $this->assertStringContainsString('From: SmartQ <smartq.test@gmail.com>', $message);
        $this->assertStringContainsString('reset-password?token=', $message);
    }

    public function test_gmail_access_token_is_reused_and_bcc_recipients_are_kept(): void
    {
        $requests = [];
        $this->fakeGoogle($requests);

        Mail::raw('Premier message', fn ($m) => $m->to('awa@example.com')->subject('Un'));
        Mail::raw('Second message', fn ($m) => $m->to('kofi@example.com')->bcc('archive@example.com')->subject('Deux'));

        $urls = array_column($requests, 'url');
        $this->assertSame(1, count(array_keys($urls, 'https://oauth2.googleapis.com/token')), 'un seul jeton pour les deux envois');
        $this->assertCount(3, $requests);

        $this->assertStringNotContainsString('Bcc:', $this->gmailRawMessage($requests[1]));
        $second = $this->gmailRawMessage($requests[2]);
        $this->assertStringStartsWith('Bcc: archive@example.com', $second);
        $this->assertStringContainsString('To: kofi@example.com', $second);
    }

    public function test_a_revoked_gmail_refresh_token_fails_clearly_without_leaking_it(): void
    {
        $requests = [];
        $this->fakeGoogle($requests, new MockResponse(
            '{"error":"invalid_grant","error_description":"Token has been expired or revoked."}',
            ['http_code' => 400],
        ));

        try {
            Mail::raw('Bonjour', fn ($m) => $m->to('awa@example.com')->subject('Test'));
            $this->fail('Un jeton révoqué doit faire échouer l\'envoi.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('invalid_grant', $e->getMessage());
            $this->assertStringContainsString('GMAIL_REFRESH_TOKEN', $e->getMessage());
            $this->assertStringNotContainsString('1//refresh-test', $e->getMessage());
            $this->assertStringNotContainsString('secret-test', $e->getMessage());
        }

        $this->assertCount(1, $requests, 'aucun envoi sans jeton d\'accès');

        // Côté utilisateur, la demande de réinitialisation répond toujours 200.
        $user = User::factory()->create(['email' => 'kofi@example.com']);
        $this->postJson('/api/auth/forgot', ['email' => $user->email])->assertOk();
    }
}
