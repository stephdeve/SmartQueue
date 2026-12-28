<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\TicketQuotaAlert;
use App\Services\QrCodeService;
use App\Services\ServiceAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Plafond de tickets par jour selon l'offre : Starter 200, Professional 400,
 * Enterprise illimité. Seuls les tickets pris par les usagers (app et QR) comptent ;
 * au-delà, l'app et le QR code refusent. Le guichet ne compte pas et reste ouvert.
 */
class TicketQuotaTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSED = 'Cet établissement a atteint son nombre maximal de tickets en ligne pour aujourd\'hui. '
        .'Présentez-vous directement à l\'accueil : un agent peut vous donner un ticket.';

    private Establishment $establishment;
    private Service $guichet;
    private Service $caisse;
    private User $admin;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Africa/Porto-Novo', 'app.frontend_url' => 'https://smartq.example']);
        date_default_timezone_set('Africa/Porto-Novo');
        Carbon::setTestNow(Carbon::parse('2026-10-20 10:00:00')); // mardi, ouvert 8 h – 18 h
        Notification::fake();

        $this->establishment = Establishment::create(['name' => 'Banque X', 'lat' => 6.32, 'lng' => 2.35, 'is_active' => true]);
        $this->guichet = $this->makeService('Guichet');
        $this->caisse = $this->makeService('Caisse');
        $this->admin = User::factory()->create(['role' => 'admin', 'establishment_id' => $this->establishment->id, 'email' => 'admin@x.test']);
        $this->staff = User::factory()->create(['role' => 'super_admin', 'email' => 'equipe@smartq.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeService(string $name): Service
    {
        $service = Service::create([
            'establishment_id' => $this->establishment->id,
            'name' => $name,
            'status' => 'open',
            'avg_service_time_minutes' => 5,
            'opening_time' => '08:00:00',
            'closing_time' => '18:00:00',
        ]);
        app(ServiceAvailabilityService::class)->ensureWorkingDaysExist($service);

        return $service;
    }

    private function subscribe(string $plan): void
    {
        Subscription::create([
            'establishment_id' => $this->establishment->id,
            'plan' => $plan,
            'status' => 'trial',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ]);
    }

    /** Tickets déjà pris aujourd'hui par des usagers, répartis sur les deux services. */
    private function alreadyTaken(int $count, string $date = '2026-10-20', string $source = 'app'): void
    {
        $user = User::factory()->create();
        $rows = [];
        foreach (range(1, $count) as $i) {
            $rows[] = [
                'user_id' => $user->id,
                'service_id' => $i % 2 ? $this->guichet->id : $this->caisse->id,
                // Colonne de 16 caractères : « Q-0001-1020 »
                'number' => sprintf('%s-%04d-%s', $source === 'agent' ? 'G' : 'Q', $i, substr(str_replace('-', '', $date), 4)),
                'status' => 'closed',
                'priority' => 'normal',
                'source' => $i % 3 ? $source : ($source === 'app' ? 'qr_scan' : $source),
                'valid_date' => $date,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            Ticket::query()->insert($chunk);
        }
    }

    private function clientTakes(?Service $service = null)
    {
        Sanctum::actingAs(User::factory()->create());

        return $this->postJson('/api/tickets', ['service_id' => ($service ?? $this->guichet)->id]);
    }

    public function test_starter_refuses_app_and_qr_tickets_after_200_a_day(): void
    {
        $this->subscribe('starter');
        $this->alreadyTaken(199);

        $this->clientTakes()->assertSuccessful();

        // Le plafond vaut pour tout l'établissement, quel que soit le service
        $this->clientTakes($this->caisse)->assertStatus(422)->assertJsonPath('error.message', self::REFUSED);

        Sanctum::actingAs(User::factory()->create());
        $qr = app(QrCodeService::class)->generateForService($this->guichet);
        $this->postJson('/api/qr-scan', ['qr_content' => $qr['content']])
            ->assertStatus(422)
            ->assertJsonPath('message', self::REFUSED);

        $this->assertSame(200, Ticket::count());
    }

    public function test_counter_tickets_are_still_allowed_at_the_limit(): void
    {
        $this->subscribe('starter');
        $this->alreadyTaken(200);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/tickets', ['service_id' => $this->guichet->id])->assertSuccessful();
        $this->assertSame(201, Ticket::count());
    }

    public function test_counter_tickets_do_not_count(): void
    {
        $this->subscribe('starter');
        $this->alreadyTaken(150);
        $this->alreadyTaken(300, '2026-10-20', 'agent');

        // 300 tickets au guichet n'entament pas les 200 des usagers
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/tickets', ['service_id' => $this->guichet->id])->assertSuccessful();
        $this->getJson('/api/admin/subscription')->assertOk()->assertJsonPath('usage.tickets_today', 150);

        $this->clientTakes()->assertSuccessful();
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/subscription')->assertJsonPath('usage.tickets_today', 151);
    }

    public function test_limit_resets_the_next_day(): void
    {
        $this->subscribe('starter');
        $this->alreadyTaken(200);
        $this->clientTakes()->assertStatus(422);

        Carbon::setTestNow(Carbon::parse('2026-10-21 09:00:00'));
        $this->clientTakes()->assertSuccessful();
    }

    public function test_professional_allows_400_and_enterprise_is_unlimited(): void
    {
        $this->subscribe('professional');
        $this->alreadyTaken(399);
        $this->clientTakes()->assertSuccessful();
        $this->clientTakes($this->caisse)->assertStatus(422);

        Subscription::query()->update(['plan' => 'enterprise']);
        $this->clientTakes($this->caisse)->assertSuccessful();
    }

    public function test_no_subscription_means_no_limit(): void
    {
        $this->alreadyTaken(450);
        $this->clientTakes()->assertSuccessful();
    }

    public function test_admin_is_warned_at_80_percent_then_at_the_limit_once_each(): void
    {
        $this->subscribe('starter');
        $this->alreadyTaken(159);

        $this->clientTakes()->assertSuccessful(); // 160 sur 200 : 80 %
        $this->clientTakes($this->caisse)->assertSuccessful(); // 161 : pas de second avis

        Notification::assertSentToTimes($this->admin, TicketQuotaAlert::class, 1);
        Notification::assertSentTo($this->admin, TicketQuotaAlert::class, function (TicketQuotaAlert $n) {
            $mail = $n->toMail($this->admin);

            return $n->threshold === 80
                && $mail->subject === 'Bientôt la limite de tickets du jour : 160 sur 200'
                && str_contains(implode(' ', $mail->introLines), "L'offre Professional permet 400 tickets par jour.")
                && $mail->actionUrl === 'https://smartq.example/dashboard/billing';
        });
        Notification::assertNotSentTo($this->staff, TicketQuotaAlert::class);
    }

    public function test_reaching_the_limit_alerts_admin_and_staff(): void
    {
        $this->subscribe('starter');
        $this->alreadyTaken(199);

        $this->clientTakes()->assertSuccessful();
        $this->clientTakes()->assertStatus(422);

        Notification::assertSentTo($this->admin, TicketQuotaAlert::class, fn (TicketQuotaAlert $n) => $n->threshold === 100
            && $n->toMail($this->admin)->subject === 'Limite de tickets atteinte : vos clients ne peuvent plus prendre de ticket aujourd\'hui');
        Notification::assertSentToTimes($this->admin, TicketQuotaAlert::class, 1);
        Notification::assertSentTo($this->staff, TicketQuotaAlert::class, fn (TicketQuotaAlert $n) => $n->forStaff
            && $n->toMail($this->staff)->subject === 'Plafond de tickets atteint : Banque X');
    }

    public function test_admin_sees_todays_usage(): void
    {
        $this->subscribe('starter');
        $this->alreadyTaken(42);
        $this->alreadyTaken(10, '2026-10-19');

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/subscription')->assertOk()
            ->assertJsonPath('usage.tickets_today', 42)
            ->assertJsonPath('usage.tickets_per_day', 200);
    }
}
