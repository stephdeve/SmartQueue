<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\SubscriptionReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Commande subscriptions:check : rappels J-7 et J-1 à l'admin, puis « Paiement en
 * retard » avec e-mail à l'admin et à l'équipe SmartQ. Chaque e-mail une seule fois.
 */
class SubscriptionsCheckTest extends TestCase
{
    use RefreshDatabase;

    private Establishment $establishment;
    private User $admin;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Africa/Porto-Novo', 'app.frontend_url' => 'https://smartq.example']);
        date_default_timezone_set('Africa/Porto-Novo');
        Carbon::setTestNow(Carbon::parse('2027-01-10 09:00:00'));
        Notification::fake();

        $this->establishment = Establishment::create(['name' => 'Banque BOA', 'lat' => 6.37, 'lng' => 2.39, 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => 'admin', 'establishment_id' => $this->establishment->id, 'email' => 'admin@boa.test']);
        $this->staff = User::factory()->create(['role' => 'super_admin', 'email' => 'equipe@smartq.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function subscription(string $status, string $end, string $plan = 'starter', array $meta = []): Subscription
    {
        return Subscription::create([
            'establishment_id' => $this->establishment->id,
            'plan' => $plan,
            'status' => $status,
            'current_period_start' => Carbon::parse($end)->subDays(30),
            'current_period_end' => Carbon::parse($end),
            'meta' => $meta,
        ]);
    }

    private function run_check(): void
    {
        $this->artisan('subscriptions:check')->assertSuccessful();
    }

    public function test_nothing_is_sent_more_than_seven_days_before_the_end(): void
    {
        $this->subscription('trial', '2027-01-23 10:00:00');
        $this->run_check();

        Notification::assertNothingSent();
    }

    public function test_seven_day_reminder_is_sent_once_to_the_admin(): void
    {
        $sub = $this->subscription('trial', '2027-01-17 10:00:00');
        $this->run_check();
        $this->run_check();

        Notification::assertSentToTimes($this->admin, SubscriptionReminder::class, 1);
        Notification::assertSentTo($this->admin, SubscriptionReminder::class, function ($n) {
            $mail = $n->toMail($this->admin);

            return $n->kind === 'ending' && $n->wasTrial && $n->daysLeft === 7
                && $mail->subject === 'Votre essai SmartQ se termine dans 7 jours'
                && str_contains(implode(' ', $mail->introLines), 'Montant : 40 000 FCFA par mois.')
                && $mail->actionUrl === 'https://smartq.example/dashboard/billing';
        });
        Notification::assertNotSentTo($this->staff, SubscriptionReminder::class);
        $this->assertSame('trial', $sub->fresh()->status);
    }

    public function test_one_day_reminder_follows_and_a_late_start_sends_only_the_closest(): void
    {
        $this->subscription('trial', '2027-01-11 18:00:00');
        $this->run_check();
        $this->run_check();

        // Commande lancée pour la première fois la veille : un seul e-mail, « demain »
        Notification::assertSentToTimes($this->admin, SubscriptionReminder::class, 1);
        Notification::assertSentTo($this->admin, SubscriptionReminder::class, function ($n) {
            return $n->daysLeft === 1 && $n->toMail($this->admin)->subject === 'Votre essai SmartQ se termine demain';
        });
    }

    public function test_end_of_period_marks_past_due_and_tells_admin_and_staff_once(): void
    {
        $sub = $this->subscription('trial', '2027-01-10 08:00:00');
        $this->run_check();
        $this->run_check();

        $this->assertSame('past_due', $sub->fresh()->status);
        Notification::assertSentToTimes($this->admin, SubscriptionReminder::class, 1);
        Notification::assertSentTo($this->admin, SubscriptionReminder::class, fn ($n) => $n->kind === 'expired'
            && $n->toMail($this->admin)->subject === 'Votre abonnement SmartQ est en attente de paiement');
        Notification::assertSentToTimes($this->staff, SubscriptionReminder::class, 1);
        Notification::assertSentTo($this->staff, SubscriptionReminder::class, fn ($n) => $n->kind === 'expired_staff'
            && $n->adminEmail === 'admin@boa.test'
            && $n->toMail($this->staff)->subject === 'Paiement attendu : Banque BOA');
    }

    public function test_paid_period_ending_uses_renewal_wording(): void
    {
        $this->subscription('active', '2027-01-16 10:00:00', 'professional', ['billing_cycle' => 'year']);
        $this->run_check();

        Notification::assertSentTo($this->admin, SubscriptionReminder::class, function ($n) {
            $mail = $n->toMail($this->admin);

            return !$n->wasTrial
                && $mail->subject === 'Votre abonnement SmartQ arrive à échéance dans 6 jours'
                && str_contains(implode(' ', $mail->introLines), 'Montant : 576 000 FCFA par an.');
        });
    }

    public function test_enterprise_amount_is_on_quote(): void
    {
        $this->subscription('trial', '2027-01-15 10:00:00', 'enterprise');
        $this->run_check();

        Notification::assertSentTo($this->admin, SubscriptionReminder::class, fn ($n) => str_contains(
            implode(' ', $n->toMail($this->admin)->introLines),
            'Montant : selon votre devis (à partir de 90 000 FCFA par mois).'
        ));
    }

    public function test_establishment_without_admin_still_reaches_the_staff(): void
    {
        $this->admin->forceFill(['status' => 'inactive'])->save();
        $sub = $this->subscription('trial', '2027-01-09 10:00:00');
        $this->run_check();

        $this->assertSame('past_due', $sub->fresh()->status);
        Notification::assertNotSentTo($this->admin, SubscriptionReminder::class);
        Notification::assertSentTo($this->staff, SubscriptionReminder::class, fn ($n) => $n->adminEmail === null);
    }

    public function test_past_due_and_canceled_subscriptions_are_left_alone(): void
    {
        $this->subscription('past_due', '2027-01-01 10:00:00');
        $other = Establishment::create(['name' => 'Banque X', 'lat' => 6.3, 'lng' => 2.3, 'is_active' => true]);
        Subscription::create(['establishment_id' => $other->id, 'plan' => 'starter', 'status' => 'canceled', 'current_period_end' => Carbon::parse('2027-01-11')]);
        $this->run_check();

        Notification::assertNothingSent();
    }

    public function test_activation_after_payment_starts_a_new_period_with_fresh_reminders(): void
    {
        $sub = $this->subscription('trial', '2027-01-09 10:00:00');
        $this->run_check();
        $this->assertSame('past_due', $sub->fresh()->status);

        // Le super admin active à réception du règlement : nouvelle période d'un mois
        $this->actingAs($this->staff, 'sanctum')
            ->putJson("/api/saas/establishments/{$this->establishment->id}/subscription", ['plan' => 'starter', 'status' => 'active'])
            ->assertOk()
            ->assertJsonPath('status', 'active');
        $this->assertTrue($sub->fresh()->current_period_end->equalTo(Carbon::now()->addMonth()));

        Carbon::setTestNow(Carbon::now()->addMonth()->subDays(7));
        Notification::fake();
        $this->run_check();
        Notification::assertSentTo($this->admin, SubscriptionReminder::class, fn ($n) => $n->kind === 'ending' && !$n->wasTrial);
    }
}
