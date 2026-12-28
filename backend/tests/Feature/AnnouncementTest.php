<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\Announcement;
use App\Models\Establishment;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Services\QrCodeService;
use App\Services\ServiceAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Annonces des établissements : droits, affichage public, suspension des tickets
 * et notification des clients concernés.
 */
class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private Establishment $establishment;
    private Service $guichet;
    private Service $caisse;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Même fuseau qu'en production : la fin par défaut est minuit, heure du Bénin
        config(['app.timezone' => 'Africa/Porto-Novo']);
        date_default_timezone_set('Africa/Porto-Novo');

        // Le job d'annonce tourne (file sync) ; les push individuels sont interceptés
        Bus::fake([SendPushNotification::class]);
        Carbon::setTestNow(Carbon::parse('2026-10-20 10:00:00')); // mardi, ouvert 8 h – 18 h

        $this->establishment = Establishment::create([
            'name' => 'Banque BOA', 'lat' => 6.32, 'lng' => 2.35, 'is_active' => true,
        ]);
        $this->guichet = $this->makeService($this->establishment, 'Guichet');
        $this->caisse = $this->makeService($this->establishment, 'Caisse');
        $this->admin = $this->user('admin', $this->establishment);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeService(Establishment $establishment, string $name): Service
    {
        $service = Service::create([
            'establishment_id' => $establishment->id,
            'name' => $name,
            'status' => 'open',
            'avg_service_time_minutes' => 5,
            'opening_time' => '08:00:00',
            'closing_time' => '18:00:00',
        ]);
        app(ServiceAvailabilityService::class)->ensureWorkingDaysExist($service);

        return $service;
    }

    private function user(string $role = 'user', ?Establishment $establishment = null): User
    {
        return User::factory()->create([
            'role' => $role,
            'establishment_id' => $establishment?->id,
        ]);
    }

    private function agentOf(Service $service): User
    {
        $agent = $this->user('agent', $service->establishment);
        $service->agents()->attach($agent->id);

        return $agent;
    }

    private function ticket(User $user, Service $service, string $status = 'waiting', string $validDate = '2026-10-20'): Ticket
    {
        static $n = 0;
        $n++;

        return Ticket::create([
            'user_id' => $user->id,
            'service_id' => $service->id,
            'number' => sprintf('T-%03d-%s', $n, str_replace('-', '', $validDate)),
            'status' => $status,
            'priority' => 'normal',
            'position' => $status === 'waiting' ? 1 : null,
            'valid_date' => $validDate,
        ]);
    }

    private function publish(User $author, array $overrides = [])
    {
        Sanctum::actingAs($author);

        return $this->postJson('/api/announcements', array_merge([
            'type' => 'disruption',
            'title' => 'Réseau en panne',
            'message' => 'Nos systèmes sont indisponibles.',
        ], $overrides));
    }

    private function pushedTo(): array
    {
        $ids = [];
        Bus::assertDispatched(SendPushNotification::class, function (SendPushNotification $job) use (&$ids) {
            $ids[] = $job->userId;

            return true;
        });
        sort($ids);

        return $ids;
    }

    // ── Publication et droits ───────────────────────────────────────────────

    public function test_admin_announcement_is_shown_on_establishment_service_and_ticket(): void
    {
        $id = $this->publish($this->admin)
            ->assertCreated()
            ->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.service_id', null)
            ->assertJsonPath('data.ends_at', Carbon::parse('2026-10-20 23:59:59')->toIso8601String())
            ->json('data.id');

        $client = $this->user();
        $this->ticket($client, $this->caisse);
        Sanctum::actingAs($client);

        $this->getJson("/api/establishments/{$this->establishment->id}")
            ->assertOk()->assertJsonPath('announcements.0.id', $id)
            ->assertJsonPath('announcements.0.title', 'Réseau en panne');
        $this->getJson('/api/establishments')
            ->assertOk()->assertJsonPath('data.0.announcements.0.type', 'disruption');
        $this->getJson("/api/services/{$this->caisse->id}")
            ->assertOk()->assertJsonPath('data.announcements.0.id', $id);
        $this->getJson('/api/tickets/active')
            ->assertOk()->assertJsonPath('data.0.announcements.0.message', 'Nos systèmes sont indisponibles.');
    }

    public function test_service_announcement_is_not_shown_on_other_services(): void
    {
        $this->publish($this->admin, ['service_id' => $this->caisse->id])->assertCreated();

        $this->getJson("/api/services/{$this->guichet->id}")
            ->assertOk()->assertJsonCount(0, 'data.announcements');
        $this->getJson("/api/establishments/{$this->establishment->id}")
            ->assertOk()->assertJsonPath('announcements.0.service_name', 'Caisse');
    }

    public function test_agent_publishes_only_for_assigned_services(): void
    {
        $agent = $this->agentOf($this->guichet);

        $this->publish($agent)->assertStatus(422)->assertJsonValidationErrors('service_id', 'error.details');
        $this->publish($agent, ['service_id' => $this->caisse->id])->assertForbidden();
        $this->publish($agent, ['service_id' => $this->guichet->id])
            ->assertCreated()->assertJsonPath('data.can_manage', true);

        $other = Establishment::create(['name' => 'Mairie', 'is_active' => true]);
        $foreign = $this->makeService($other, 'État civil');
        $this->publish($agent, ['service_id' => $foreign->id])
            ->assertStatus(422)->assertJsonValidationErrors('service_id', 'error.details');
    }

    public function test_only_admin_can_end_an_establishment_wide_announcement(): void
    {
        $id = $this->publish($this->admin)->json('data.id');
        $agent = $this->agentOf($this->guichet);

        Sanctum::actingAs($agent);
        $this->getJson('/api/announcements')
            ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.can_manage', false);
        $this->postJson("/api/announcements/{$id}/end")->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/announcements/{$id}/end")->assertOk()->assertJsonPath('data.state', 'ended');

        $this->getJson("/api/establishments/{$this->establishment->id}")->assertJsonCount(0, 'announcements');
    }

    public function test_other_establishments_and_clients_cannot_manage_announcements(): void
    {
        $id = $this->publish($this->admin)->json('data.id');

        $otherAdmin = $this->user('admin', Establishment::create(['name' => 'Mairie', 'is_active' => true]));
        Sanctum::actingAs($otherAdmin);
        $this->postJson("/api/announcements/{$id}/end")->assertNotFound();
        $this->getJson('/api/announcements')->assertOk()->assertJsonCount(0, 'data');

        $this->publish($this->user())->assertForbidden();
    }

    public function test_old_broadcast_endpoint_is_gone(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/push/broadcast', ['title' => 'x', 'body' => 'y'])->assertNotFound();
    }

    // ── Dates ───────────────────────────────────────────────────────────────

    public function test_scheduled_announcement_appears_at_start_and_disappears_at_end(): void
    {
        $this->publish($this->admin, [
            'starts_at' => '2026-10-20T14:00:00+01:00',
            'ends_at' => '2026-10-20T16:00:00+01:00',
        ])->assertCreated()->assertJsonPath('data.state', 'scheduled');

        $url = "/api/establishments/{$this->establishment->id}";
        $this->getJson($url)->assertJsonCount(0, 'announcements');

        Carbon::setTestNow(Carbon::parse('2026-10-20 14:30:00'));
        $this->getJson($url)->assertJsonCount(1, 'announcements');

        Carbon::setTestNow(Carbon::parse('2026-10-20 16:00:00'));
        $this->getJson($url)->assertJsonCount(0, 'announcements');
    }

    public function test_period_is_validated(): void
    {
        $this->publish($this->admin, ['ends_at' => '2026-10-20T09:00:00+01:00'])
            ->assertStatus(422)->assertJsonValidationErrors('ends_at', 'error.details');
        $this->publish($this->admin, ['ends_at' => '2026-12-01T09:00:00+01:00'])
            ->assertStatus(422)->assertJsonValidationErrors('ends_at', 'error.details');
    }

    // ── Suspension de la prise de ticket ────────────────────────────────────

    public function test_suspending_announcement_blocks_app_and_qr_tickets_until_ended(): void
    {
        $id = $this->publish($this->admin, [
            'service_id' => $this->guichet->id,
            'blocks_tickets' => true,
        ])->assertCreated()->json('data.id');

        $client = $this->user();
        Sanctum::actingAs($client);

        $this->postJson('/api/tickets', ['service_id' => $this->guichet->id])
            ->assertStatus(422)
            ->assertJsonPath('error.message', 'Prise de ticket suspendue — Réseau en panne. Nos systèmes sont indisponibles.');

        $qr = app(QrCodeService::class)->generateForService($this->guichet);
        $this->postJson('/api/qr-scan', ['qr_content' => $qr['content']])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Prise de ticket suspendue — Réseau en panne. Nos systèmes sont indisponibles.');

        // L'autre service n'est pas concerné
        $this->postJson('/api/tickets', ['service_id' => $this->caisse->id])->assertSuccessful();

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/announcements/{$id}/end")->assertOk();

        Sanctum::actingAs($client);
        $this->postJson('/api/tickets', ['service_id' => $this->guichet->id])->assertSuccessful();
    }

    public function test_only_disruption_or_closure_can_suspend_tickets(): void
    {
        $this->publish($this->admin, ['type' => 'info', 'blocks_tickets' => true])
            ->assertStatus(422)->assertJsonValidationErrors('blocks_tickets', 'error.details');
        $this->publish($this->admin, ['type' => 'closure', 'blocks_tickets' => true])->assertCreated();
    }

    // ── Notifications ───────────────────────────────────────────────────────

    public function test_push_today_reaches_only_clients_with_a_ticket_today(): void
    {
        $withTicket = $this->user();
        $this->ticket($withTicket, $this->caisse);
        $servedToday = $this->user();
        $this->ticket($servedToday, $this->caisse, 'closed');
        $favorite = $this->user();
        $favorite->favoriteEstablishments()->attach($this->establishment->id);
        $staffWithTicket = $this->user('agent', $this->establishment);
        $this->ticket($staffWithTicket, $this->caisse);

        $id = $this->publish($this->admin, ['push_audience' => 'today'])->assertCreated()->json('data.id');

        $this->assertSame([$withTicket->id], $this->pushedTo());
        $announcement = Announcement::findOrFail($id);
        $this->assertSame(1, $announcement->push_recipients);
        $this->assertNotNull($announcement->push_sent_at);
    }

    public function test_push_all_adds_favorites_and_recent_clients_of_the_targeted_service(): void
    {
        $withTicket = $this->user();
        $this->ticket($withTicket, $this->guichet);
        $favorite = $this->user();
        $favorite->favoriteEstablishments()->attach($this->establishment->id);
        $lastWeek = $this->user();
        $this->ticket($lastWeek, $this->guichet, 'closed', '2026-10-13');
        Ticket::where('user_id', $lastWeek->id)->update(['created_at' => '2026-10-13 09:00:00']);
        $otherService = $this->user();
        $this->ticket($otherService, $this->caisse);
        $longAgo = $this->user();
        $this->ticket($longAgo, $this->guichet, 'closed', '2026-08-01');
        Ticket::where('user_id', $longAgo->id)->update(['created_at' => '2026-08-01 09:00:00']);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/announcements/audience?push_audience=all&service_id={$this->guichet->id}")
            ->assertOk()->assertJsonPath('count', 3);

        $this->publish($this->admin, ['service_id' => $this->guichet->id, 'push_audience' => 'all'])->assertCreated();

        $expected = [$withTicket->id, $favorite->id, $lastWeek->id];
        sort($expected);
        $this->assertSame($expected, $this->pushedTo());
    }

    public function test_scheduled_push_is_sent_once_when_announcement_starts(): void
    {
        $client = $this->user();
        $this->ticket($client, $this->guichet);

        $this->publish($this->admin, [
            'starts_at' => '2026-10-20T11:00:00+01:00',
            'push_audience' => 'today',
        ])->assertCreated();
        Bus::assertNotDispatched(SendPushNotification::class);

        $this->artisan('announcements:send-due')->assertSuccessful();
        Bus::assertNotDispatched(SendPushNotification::class);

        Carbon::setTestNow(Carbon::parse('2026-10-20 11:01:00'));
        $this->artisan('announcements:send-due')->assertSuccessful();
        $this->artisan('announcements:send-due')->assertSuccessful();

        Bus::assertDispatchedTimes(SendPushNotification::class, 1);
    }

    public function test_push_announcements_are_limited_per_day(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->publish($this->admin, ['push_audience' => 'today'])->assertCreated();
        }

        $this->publish($this->admin, ['push_audience' => 'today'])
            ->assertStatus(422)->assertJsonValidationErrors('push_audience', 'error.details');
        $this->publish($this->admin)->assertCreated(); // sans notification : toujours possible
    }
}
