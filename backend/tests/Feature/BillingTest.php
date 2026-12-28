<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\PaymentReceived;
use App\Services\FedaPayClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Règlement des abonnements par FedaPay (API simulée par Http::fake : aucun appel
 * réel). Le montant vient du serveur, le statut est toujours relu auprès de FedaPay,
 * et un règlement ne prolonge l'abonnement qu'une fois.
 */
class BillingTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://sandbox-api.fedapay.com/v1';

    private Establishment $establishment;
    private User $admin;
    private User $staff;

    /** Champs de la transaction renvoyée par GET /transactions/777 */
    private array $retrieved = [];

    private bool $fedapayDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.timezone' => 'Africa/Porto-Novo',
            'app.frontend_url' => 'https://smartq.example',
            'services.fedapay.secret_key' => 'sk_sandbox_test',
            'services.fedapay.environment' => 'sandbox',
            'services.fedapay.webhook_secret' => null,
        ]);
        date_default_timezone_set('Africa/Porto-Novo');
        Carbon::setTestNow(Carbon::parse('2027-01-10 09:00:00'));
        Notification::fake();
        Http::preventStrayRequests();
        // Un seul faux, qui lit l'état du test : avec Http::fake, le premier faux
        // enregistré qui correspond répond, un second appel ne le remplacerait pas.
        Http::fake(function (HttpRequest $r) {
            if ($this->fedapayDown) {
                return Http::response(['message' => 'Erreur'], 500);
            }

            return match (true) {
                $r->method() === 'POST' && $r->url() === self::API.'/transactions' => Http::response(['v1/transaction' => [
                    'id' => 777, 'klass' => 'v1/transaction', 'status' => 'pending', 'amount' => $r['amount'],
                ]], 201),
                $r->method() === 'POST' && $r->url() === self::API.'/transactions/777/token' => Http::response([
                    'token' => 'TOKEN', 'url' => 'https://process.fedapay.com/TOKEN',
                ]),
                $r->method() === 'GET' && $r->url() === self::API.'/transactions/777' => Http::response(['v1/transaction' => $this->retrieved + [
                    'id' => 777, 'status' => 'pending', 'amount' => 60000,
                ]]),
                default => Http::response(['message' => 'Introuvable'], 404),
            };
        });

        $this->establishment = Establishment::create(['name' => 'Banque X', 'lat' => 6.37, 'lng' => 2.39, 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => 'admin', 'establishment_id' => $this->establishment->id, 'email' => 'admin@x.test']);
        $this->staff = User::factory()->create(['role' => 'super_admin', 'email' => 'equipe@smartq.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function subscription(string $status, ?string $end, string $plan = 'starter', array $meta = []): Subscription
    {
        return Subscription::create([
            'establishment_id' => $this->establishment->id,
            'plan' => $plan,
            'status' => $status,
            'current_period_start' => $end ? Carbon::parse($end)->subDays(30) : null,
            'current_period_end' => $end ? Carbon::parse($end) : null,
            'meta' => $meta,
        ]);
    }

    /** Transaction que FedaPay renverra à la prochaine lecture (forme « v1/transaction » du SDK). */
    private function fakeFedaPay(array $retrieved = []): void
    {
        $this->retrieved = $retrieved;
    }

    private function checkout(string $plan = 'professional', string $cycle = 'month'): Payment
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/billing/checkout', ['plan' => $plan, 'billing_cycle' => $cycle, 'amount' => 1])
            ->assertCreated()
            ->assertJsonPath('url', 'https://process.fedapay.com/TOKEN');

        return Payment::query()->latest('id')->firstOrFail();
    }

    private function approved(Payment $payment, array $extra = []): array
    {
        return $extra + ['status' => 'approved', 'amount' => $payment->amount, 'merchant_reference' => $payment->reference];
    }

    public function test_billing_lists_server_side_amounts_for_every_offer(): void
    {
        $this->subscription('trial', '2027-01-23 10:00:00');
        Sanctum::actingAs($this->admin);

        $res = $this->getJson('/api/admin/billing')->assertOk()
            ->assertJsonPath('online_payment', true)
            ->assertJsonPath('sandbox', true)
            ->assertJsonPath('subscription.status', 'trial');

        $options = collect($res->json('options'))->keyBy(fn ($o) => $o['plan'].'-'.$o['billing_cycle']);
        $this->assertSame(40000, $options['starter-month']['amount']);
        $this->assertSame(384000, $options['starter-year']['amount']);
        $this->assertSame(60000, $options['professional-month']['amount']);
        $this->assertSame(576000, $options['professional-year']['amount']);
        $this->assertSame(90000, $options['enterprise-month']['amount']);
        $this->assertSame(200, $options['starter-month']['tickets_per_day']);
        $this->assertSame(400, $options['professional-month']['tickets_per_day']);
        $this->assertNull($options['enterprise-month']['tickets_per_day']);
        $this->assertSame(864000, $options['enterprise-year']['amount']);
    }

    public function test_without_a_fedapay_key_online_payment_is_closed(): void
    {
        config(['services.fedapay.secret_key' => null]);
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/billing')->assertOk()->assertJsonPath('online_payment', false);
        $this->postJson('/api/admin/billing/checkout', ['plan' => 'starter', 'billing_cycle' => 'month'])
            ->assertStatus(422)
            ->assertJsonPath('error.message', 'Le paiement en ligne n\'est pas encore ouvert. Contactez l\'équipe SmartQ pour régler votre abonnement.');
        $this->assertSame(0, Payment::count());
    }

    public function test_enterprise_is_paid_online_at_its_catalog_price(): void
    {
        $payment = $this->checkout('enterprise', 'month');

        $this->assertSame(90000, $payment->amount);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/transactions' && $r['amount'] === 90000);
    }

    public function test_unknown_offer_is_refused(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/billing/checkout', ['plan' => 'gratuit', 'billing_cycle' => 'month'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('plan', 'error.details');
        $this->assertSame(0, Payment::count());
    }

    public function test_checkout_creates_the_transaction_with_the_server_amount(): void
    {
        $this->fakeFedaPay();
        $payment = $this->checkout('professional', 'month');

        $this->assertSame('pending', $payment->status);
        $this->assertSame('777', $payment->provider_transaction_id);
        $this->assertSame(60000, $payment->amount);
        $this->assertSame($this->establishment->id, $payment->establishment_id);

        Http::assertSent(function (HttpRequest $r) use ($payment) {
            return $r->url() === self::API.'/transactions'
                && $r->hasHeader('Authorization', 'Bearer sk_sandbox_test')
                && $r['amount'] === 60000
                && $r['currency'] === ['iso' => 'XOF']
                && $r['callback_url'] === 'https://smartq.example/dashboard/billing'
                && $r['merchant_reference'] === $payment->reference
                && $r['custom_metadata']['payment_id'] === $payment->id;
        });
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/transactions/777/token');
    }

    public function test_fedapay_failure_gives_a_clear_message(): void
    {
        $this->fedapayDown = true;
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/billing/checkout', ['plan' => 'starter', 'billing_cycle' => 'month'])
            ->assertStatus(422)
            ->assertJsonPath('error.message', 'Le service de paiement ne répond pas pour le moment. Réessayez dans quelques minutes.');
        $this->assertSame('failed', Payment::firstOrFail()->status);
    }

    public function test_payment_during_trial_starts_after_the_trial_and_applies_once(): void
    {
        $this->subscription('trial', '2027-01-23 10:00:00', 'starter', ['billing_cycle' => 'month']);
        $this->fakeFedaPay();
        $payment = $this->checkout('professional', 'month');
        $this->fakeFedaPay($this->approved($payment, ['approved_at' => '2027-01-10T09:05:00+01:00']));

        $this->postJson('/api/admin/billing/verify', ['transaction_id' => '777'])->assertOk()
            ->assertJsonPath('payment.status', 'approved')
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.plan', 'professional');

        $sub = Subscription::firstOrFail();
        $this->assertSame('2027-01-23 10:00:00', $sub->current_period_start->format('Y-m-d H:i:s'));
        $this->assertSame('2027-02-23 10:00:00', $sub->current_period_end->format('Y-m-d H:i:s'));

        // Deuxième retour, webhook et passage planifié : aucune prolongation de plus
        $this->postJson('/api/admin/billing/verify', ['transaction_id' => '777'])->assertOk();
        $this->postJson('/api/webhooks/fedapay', ['name' => 'transaction.approved', 'entity' => ['id' => 777]])->assertOk();
        $this->artisan('payments:sync')->assertSuccessful();
        $this->assertSame('2027-02-23 10:00:00', $sub->fresh()->current_period_end->format('Y-m-d H:i:s'));

        Notification::assertSentToTimes($this->admin, PaymentReceived::class, 1);
        Notification::assertSentToTimes($this->staff, PaymentReceived::class, 1);
        Notification::assertSentTo($this->admin, PaymentReceived::class, function ($n) {
            $mail = $n->toMail($this->admin);

            return $mail->subject === 'Paiement reçu : votre abonnement SmartQ est actif'
                && str_contains(implode(' ', $mail->introLines), '60 000 FCFA')
                && str_contains(implode(' ', $mail->introLines), 'mardi 23 février 2027');
        });
    }

    public function test_status_in_the_return_address_is_never_trusted(): void
    {
        $sub = $this->subscription('trial', '2027-01-23 10:00:00');
        $this->fakeFedaPay();
        $this->checkout('starter', 'month');

        // FedaPay répond « pending », même si l'adresse disait « approved »
        $this->postJson('/api/admin/billing/verify', ['transaction_id' => '777', 'status' => 'approved'])->assertOk()
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('subscription.status', 'trial');
        $this->assertSame('2027-01-23 10:00:00', $sub->fresh()->current_period_end->format('Y-m-d H:i:s'));
        Notification::assertNothingSent();
    }

    public function test_amount_mismatch_activates_nothing(): void
    {
        $this->subscription('past_due', '2027-01-05 10:00:00');
        $this->fakeFedaPay();
        $payment = $this->checkout('professional', 'month');
        $this->fakeFedaPay($this->approved($payment, ['amount' => 100]));

        $this->postJson('/api/admin/billing/verify', ['transaction_id' => '777'])->assertOk()
            ->assertJsonPath('payment.status', 'failed')
            ->assertJsonPath('subscription.status', 'past_due');
        Notification::assertNothingSent();
    }

    public function test_late_payment_starts_today_for_a_year_and_settles_the_change_request(): void
    {
        $this->subscription('past_due', '2027-01-05 10:00:00', 'starter', ['plan_change_request' => ['plan' => 'professional']]);
        $this->fakeFedaPay();
        $payment = $this->checkout('professional', 'year');
        $this->assertSame(576000, $payment->amount);
        $this->fakeFedaPay($this->approved($payment, ['status' => 'transferred']));

        $this->postJson('/api/admin/billing/verify', ['transaction_id' => '777'])->assertOk();

        $sub = Subscription::firstOrFail();
        $this->assertSame('active', $sub->status);
        $this->assertSame('2027-01-10 09:00:00', $sub->current_period_start->format('Y-m-d H:i:s'));
        $this->assertSame('2028-01-10 09:00:00', $sub->current_period_end->format('Y-m-d H:i:s'));
        $this->assertSame('year', $sub->meta['billing_cycle']);
        $this->assertArrayNotHasKey('plan_change_request', $sub->meta);
    }

    public function test_early_renewal_of_an_active_subscription_extends_from_its_end(): void
    {
        $sub = $this->subscription('active', '2027-01-15 10:00:00', 'starter', ['billing_cycle' => 'month']);
        $start = $sub->current_period_start->format('Y-m-d H:i:s');
        $this->fakeFedaPay();
        $payment = $this->checkout('starter', 'month');
        $this->fakeFedaPay($this->approved($payment));

        $this->postJson('/api/admin/billing/verify', ['transaction_id' => '777'])->assertOk();

        $sub->refresh();
        $this->assertSame($start, $sub->current_period_start->format('Y-m-d H:i:s'));
        $this->assertSame('2027-02-15 10:00:00', $sub->current_period_end->format('Y-m-d H:i:s'));
    }

    public function test_an_admin_cannot_verify_another_establishment_payment(): void
    {
        $this->fakeFedaPay();
        $this->checkout('starter', 'month');

        $other = Establishment::create(['name' => 'Autre', 'lat' => 6.3, 'lng' => 2.3, 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'establishment_id' => $other->id]));

        $this->postJson('/api/admin/billing/verify', ['transaction_id' => '777'])->assertNotFound();
    }

    public function test_agents_have_no_access_to_billing(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'agent', 'establishment_id' => $this->establishment->id]));

        $this->getJson('/api/admin/billing')->assertForbidden();
        $this->postJson('/api/admin/billing/checkout', ['plan' => 'starter', 'billing_cycle' => 'month'])->assertForbidden();
    }

    public function test_webhook_signature_is_checked_when_a_secret_is_set(): void
    {
        config(['services.fedapay.webhook_secret' => 'wh_sandbox_secret']);
        $this->subscription('trial', '2027-01-23 10:00:00');
        $this->fakeFedaPay();
        $payment = $this->checkout('starter', 'month');
        $this->fakeFedaPay($this->approved($payment));

        $body = json_encode(['name' => 'transaction.approved', 'entity' => ['id' => 777, 'status' => 'approved']]);
        $t = (string) now()->timestamp;
        $send = fn (string $sig) => $this->call('POST', '/api/webhooks/fedapay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_FEDAPAY_SIGNATURE' => $sig,
        ], $body);

        $send("t={$t},s=".hash_hmac('sha256', "{$t}.{$body}", 'mauvaise-cle'))->assertStatus(400);
        $this->assertNull($payment->fresh()->applied_at);

        $send("t={$t},s=".hash_hmac('sha256', "{$t}.{$body}", 'wh_sandbox_secret'))->assertOk();
        $this->assertNotNull($payment->fresh()->applied_at);
        $this->assertSame('active', Subscription::firstOrFail()->status);
    }

    public function test_webhook_without_secret_still_rereads_the_status_from_fedapay(): void
    {
        $this->subscription('trial', '2027-01-23 10:00:00');
        $this->fakeFedaPay();
        $payment = $this->checkout('starter', 'month');

        // Un faux « approved » envoyé par n'importe qui : FedaPay répond « pending »
        $this->postJson('/api/webhooks/fedapay', ['name' => 'transaction.approved', 'entity' => ['id' => 777, 'status' => 'approved']])
            ->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);

        // Transaction inconnue : acquittée, sans appel à FedaPay
        $calls = count(Http::recorded());
        $this->postJson('/api/webhooks/fedapay', ['name' => 'transaction.approved', 'entity' => ['id' => 999]])->assertOk();
        $this->assertCount($calls, Http::recorded());
    }

    public function test_scheduled_sync_confirms_a_payment_whose_return_was_missed(): void
    {
        $this->subscription('trial', '2027-01-23 10:00:00');
        $this->fakeFedaPay();
        $payment = $this->checkout('starter', 'month');

        Carbon::setTestNow(now()->addMinutes(5));
        $this->fakeFedaPay($this->approved($payment));
        $this->artisan('payments:sync')->assertSuccessful();

        $this->assertNotNull($payment->fresh()->applied_at);
        $this->assertSame('2027-02-23 10:00:00', Subscription::firstOrFail()->current_period_end->format('Y-m-d H:i:s'));
    }

    public function test_signature_check_rejects_old_timestamps(): void
    {
        $body = '{"name":"transaction.approved"}';
        $t = 1_800_000_000;
        $sig = hash_hmac('sha256', "{$t}.{$body}", 'k');

        $this->assertTrue(FedaPayClient::verifyWebhookSignature($body, "t={$t},s={$sig}", 'k', $t + 60));
        $this->assertFalse(FedaPayClient::verifyWebhookSignature($body, "t={$t},s={$sig}", 'k', $t + 301));
        $this->assertFalse(FedaPayClient::verifyWebhookSignature($body.' ', "t={$t},s={$sig}", 'k', $t));
        $this->assertFalse(FedaPayClient::verifyWebhookSignature($body, "s={$sig}", 'k', $t));
    }
}
