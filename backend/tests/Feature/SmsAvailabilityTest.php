<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Jobs\SendSmsNotification;
use App\Models\Device;
use App\Models\Establishment;
use App\Models\NotificationLog;
use App\Models\NotificationPreference;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserAlertPreference;
use App\Services\AlertService;
use App\Services\ServiceAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SMS coupés pour la bêta (SMS_ENABLED=false, aucun service payant) : aucun SMS
 * ne part, une préférence SMS bascule sur push + in-app, et /api/config
 * l'annonce aux clients pour qu'ils masquent l'option.
 */
class SmsAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Carbon::setTestNow(Carbon::parse('2026-10-20 10:00:00'));

        $establishment = Establishment::create(['name' => 'Mairie', 'lat' => 6.37, 'lng' => 2.39, 'is_active' => true]);
        $this->service = Service::create([
            'establishment_id' => $establishment->id,
            'name' => 'État civil',
            'status' => 'open',
            'avg_service_time_minutes' => 5,
            'opening_time' => '08:00:00',
            'closing_time' => '18:00:00',
        ]);
        app(ServiceAvailabilityService::class)->ensureWorkingDaysExist($this->service);

        // Twilio configuré : seul l'interrupteur SMS_ENABLED décide.
        config([
            'services.sms.enabled' => false,
            'services.twilio' => ['sid' => 'AC123', 'token' => 'secret', 'from' => '+22900000000'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function userWithPhoneAndDevice(): User
    {
        $user = User::factory()->create(['role' => 'user', 'phone' => '+22997000000']);
        Device::create(['user_id' => $user->id, 'fcm_token' => 'ExponentPushToken[test]', 'platform' => 'android', 'push_enabled' => true]);

        return $user;
    }

    private function waitingTicketFor(User $user): Ticket
    {
        Sanctum::actingAs($user);
        $this->postJson('/api/tickets', ['service_id' => $this->service->id])->assertSuccessful();

        return Ticket::where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    public function test_config_annonce_les_sms_indisponibles_par_defaut(): void
    {
        $this->getJson('/api/config')
            ->assertOk()
            ->assertJsonPath('sms_available', false);
    }

    public function test_config_annonce_les_sms_quand_ils_sont_actives_et_configures(): void
    {
        config(['services.sms.enabled' => true]);
        $this->getJson('/api/config')->assertJsonPath('sms_available', true);

        config(['services.twilio.token' => null]);
        $this->getJson('/api/config')->assertJsonPath('sms_available', false);
    }

    public function test_un_appel_ne_declenche_aucun_sms_quand_ils_sont_coupes(): void
    {
        $user = $this->userWithPhoneAndDevice();
        $this->waitingTicketFor($user);

        $agent = User::factory()->create(['role' => 'agent', 'establishment_id' => $this->service->establishment_id]);
        $agent->services()->attach($this->service->id);
        Sanctum::actingAs($agent);
        $this->postJson("/api/services/{$this->service->id}/call-next")->assertOk();

        Bus::assertDispatched(SendPushNotification::class, fn ($job) => $job->userId === $user->id);
        Bus::assertNotDispatched(SendSmsNotification::class);
    }

    public function test_un_appel_envoie_aussi_un_sms_quand_ils_sont_actives(): void
    {
        config(['services.sms.enabled' => true]);
        $user = $this->userWithPhoneAndDevice();
        $this->waitingTicketFor($user);

        $agent = User::factory()->create(['role' => 'agent', 'establishment_id' => $this->service->establishment_id]);
        $agent->services()->attach($this->service->id);
        Sanctum::actingAs($agent);
        $this->postJson("/api/services/{$this->service->id}/call-next")->assertOk();

        Bus::assertDispatched(SendSmsNotification::class, fn ($job) => $job->phone === '+22997000000');
    }

    public function test_une_alerte_reglee_sur_sms_seul_part_en_push(): void
    {
        $user = $this->userWithPhoneAndDevice();
        $ticket = $this->waitingTicketFor($user);
        UserAlertPreference::getForUser($user->id)->update(['channels' => ['sms'], 'phone_number' => '+22997000000']);

        app(AlertService::class)->sendAlert($ticket->fresh(), 6.40, 2.40);

        Bus::assertDispatched(SendPushNotification::class, fn ($job) => $job->userId === $user->id && ($job->data['type'] ?? null) === 'eta_alert');
        Bus::assertNotDispatched(SendSmsNotification::class);
    }

    public function test_le_rappel_ne_part_qu_en_push_quand_les_sms_sont_coupes(): void
    {
        $user = $this->userWithPhoneAndDevice();
        $ticket = $this->waitingTicketFor($user);

        app(AlertService::class)->sendRecallNotification($ticket);

        Bus::assertDispatched(SendPushNotification::class, fn ($job) => ($job->data['type'] ?? null) === 'recall');
        Bus::assertNotDispatched(SendSmsNotification::class);
    }

    public function test_l_approche_reglee_sur_sms_seul_part_en_push(): void
    {
        $user = $this->userWithPhoneAndDevice();
        $this->waitingTicketFor($user);
        NotificationPreference::create([
            'user_id' => $user->id,
            'push_enabled' => false,
            'sms_enabled' => true,
            'notify_before_positions' => 3,
            'notify_before_minutes' => 10,
        ]);

        $this->artisan('tickets:notify-approaching')->assertSuccessful();

        Bus::assertDispatched(SendPushNotification::class, fn ($job) => $job->userId === $user->id && ($job->data['type'] ?? null) === 'approaching');
        Bus::assertNotDispatched(SendSmsNotification::class);
    }

    public function test_un_sms_deja_en_file_n_est_ni_envoye_ni_journalise_avec_le_numero(): void
    {
        (new SendSmsNotification('+22997000000', 'Vous êtes appelé', ['ticket_id' => null]))->handle();

        $this->assertSame(0, NotificationLog::where('channel', 'sms')->count());
    }
}
