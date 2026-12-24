<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\Establishment;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Services\QrCodeService;
use App\Services\ServiceAvailabilityService;
use App\Notifications\ResetPasswordQueued;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SignsIdTokens;
use Tests\TestCase;

/**
 * Parcours critiques de la mise en production : inscription, Google, scan,
 * appel, rappel, absence, notification et envoi de fichier.
 */
class CriticalPathsTest extends TestCase
{
    use RefreshDatabase;
    use SignsIdTokens;

    private const GOOGLE_AUDIENCE = 'web-client.apps.googleusercontent.com';

    private Establishment $establishment;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Carbon::setTestNow(Carbon::parse('2026-10-20 10:00:00'));

        $this->establishment = Establishment::create(['name' => 'Mairie', 'lat' => 6.37, 'lng' => 2.39, 'is_active' => true]);
        $this->service = Service::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'État civil',
            'status' => 'open',
            'avg_service_time_minutes' => 5,
            'opening_time' => '08:00:00',
            'closing_time' => '18:00:00',
        ]);
        app(ServiceAvailabilityService::class)->ensureWorkingDaysExist($this->service);

        config(['services.google.client_ids' => self::GOOGLE_AUDIENCE]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role = 'user', ?Establishment $establishment = null): User
    {
        return User::factory()->create(['role' => $role, 'establishment_id' => $establishment?->id]);
    }

    private function agentFor(Service $service): User
    {
        $agent = $this->user('agent', $service->establishment);
        $agent->services()->attach($service->id);

        return $agent;
    }

    /** Ticket appelé par un agent pour l'usager donné. */
    private function calledTicketFor(User $user): Ticket
    {
        Sanctum::actingAs($user);
        $this->postJson('/api/tickets', ['service_id' => $this->service->id])->assertSuccessful();
        $id = Ticket::where('user_id', $user->id)->latest('id')->value('id');

        Sanctum::actingAs($this->agentFor($this->service));
        $this->postJson("/api/services/{$this->service->id}/call-next")->assertOk();

        return Ticket::findOrFail($id);
    }

    /** ID token Google réellement signé, clés publiques publiées via Http::fake. */
    private function googleIdToken(array $claims): string
    {
        $this->publishJwks('https://www.googleapis.com/oauth2/v3/certs');

        return $this->signIdToken(array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => self::GOOGLE_AUDIENCE,
            'sub' => '1234567890',
            'email' => 'awa@example.com',
            'email_verified' => true,
            'name' => 'Awa',
            'iat' => now()->timestamp,
            'exp' => now()->addHour()->timestamp,
        ], $claims));
    }

    // ── Inscription et connexion ────────────────────────────────────────────

    public function test_user_can_register_then_log_in_with_email_and_password(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Koffi', 'email' => 'koffi@example.com', 'password' => 'secret-123',
        ])->assertCreated()->assertJsonPath('user.role', 'user')->assertJsonStructure(['token']);

        $this->postJson('/api/auth/login', ['email' => 'koffi@example.com', 'password' => 'secret-123'])
            ->assertOk()->assertJsonStructure(['token', 'user' => ['id', 'role']]);

        $this->postJson('/api/auth/login', ['email' => 'koffi@example.com', 'password' => 'mauvais'])
            ->assertUnauthorized();
    }

    public function test_registration_never_accepts_a_role_sent_by_the_client(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Pirate', 'email' => 'pirate@example.com', 'password' => 'secret-123', 'role' => 'super_admin',
        ])->assertCreated()->assertJsonPath('user.role', 'user');

        $this->assertSame('user', User::where('email', 'pirate@example.com')->value('role'));
    }

    public function test_forgot_password_sends_a_reset_link(): void
    {
        Notification::fake();
        $user = $this->user();

        $this->postJson('/api/auth/forgot', ['email' => $user->email])->assertOk();

        // Envoyé par le worker de la file (sous-classe de ResetPassword, même contenu)
        Notification::assertSentTo($user, ResetPasswordQueued::class, function (ResetPassword $notification) use ($user) {
            // Laravel 13 a changé la clé de traduction de l'objet : il doit rester en français
            return str_starts_with((string) $notification->toMail($user)->subject, 'Réinitialisation');
        });
    }

    // ── Connexion Google ────────────────────────────────────────────────────

    public function test_google_login_creates_a_plain_user_and_ignores_any_role_sent(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => $this->googleIdToken([]), 'role' => 'admin'])
            ->assertOk()->assertJsonPath('user.role', 'user')->assertJsonStructure(['token']);

        $user = User::where('email', 'awa@example.com')->firstOrFail();
        $this->assertSame('user', $user->role);
        $this->assertSame('1234567890', $user->google_id);
    }

    public function test_google_login_rejects_a_token_issued_for_another_application(): void
    {
        $token = $this->googleIdToken(['aud' => 'other-app.apps.googleusercontent.com']);

        $this->postJson('/api/auth/google', ['id_token' => $token])->assertUnauthorized();
        $this->assertDatabaseMissing('users', ['email' => 'awa@example.com']);
    }

    public function test_google_login_rejects_an_unverified_email(): void
    {
        $token = $this->googleIdToken(['email_verified' => false]);

        $this->postJson('/api/auth/google', ['id_token' => $token])->assertUnauthorized();
    }

    // ── Scan du QR code ─────────────────────────────────────────────────────

    public function test_scan_creates_a_ticket_for_today_and_never_a_duplicate(): void
    {
        $qr = app(QrCodeService::class)->generateForService($this->service);
        Sanctum::actingAs($user = $this->user());

        $first = $this->postJson('/api/qr-scan', ['qr_content' => $qr['content']])
            ->assertCreated()->assertJsonPath('action', 'created');
        $this->assertSame('2026-10-20', $first->json('ticket.valid_date'));
        $this->assertSame('qr_scan', Ticket::findOrFail($first->json('ticket.id'))->source);

        $this->postJson('/api/qr-scan', ['qr_content' => $qr['content']])
            ->assertOk()->assertJsonPath('action', 'show_existing')
            ->assertJsonPath('ticket.id', $first->json('ticket.id'));

        $this->assertSame(1, Ticket::where('user_id', $user->id)->count());
    }

    public function test_scan_of_a_closed_service_explains_why(): void
    {
        $qr = app(QrCodeService::class)->generateForService($this->service);
        $this->service->update(['status' => 'closed']);
        Sanctum::actingAs($this->user());

        $this->postJson('/api/qr-scan', ['qr_content' => $qr['content']])
            ->assertStatus(400)->assertJsonPath('service_status', 'closed');
    }

    public function test_scan_requires_authentication_and_rejects_unknown_codes(): void
    {
        $this->postJson('/api/qr-scan', ['qr_content' => 'vqs://service/00000000-0000-0000-0000-000000000000'])
            ->assertUnauthorized();

        Sanctum::actingAs($this->user());
        $this->postJson('/api/qr-scan', ['qr_content' => 'https://exemple.com/autre'])->assertStatus(400);
        $this->postJson('/api/qr-scan', ['qr_content' => 'vqs://service/00000000-0000-0000-0000-000000000000'])
            ->assertNotFound();
    }

    // ── Appel, notification, rappel, absence ────────────────────────────────

    public function test_calling_a_ticket_notifies_its_owner(): void
    {
        $user = $this->user();
        $ticket = $this->calledTicketFor($user);

        $this->assertSame('called', $ticket->status);
        Bus::assertDispatched(SendPushNotification::class, fn (SendPushNotification $job) =>
            $job->userId === $user->id && ($job->data['type'] ?? null) === 'ticket_called');
    }

    public function test_called_user_confirms_en_route_then_arrival(): void
    {
        $user = $this->user();
        $ticket = $this->calledTicketFor($user);

        Sanctum::actingAs($user);
        $this->postJson("/api/tickets/{$ticket->id}/en-route", ['estimated_travel_minutes' => 7])
            ->assertOk()->assertJsonPath('estimated_travel_minutes', 7);

        $ticket->refresh();
        $this->assertSame('en_route', $ticket->status);
        $this->assertNotNull($ticket->en_route_at);
        $this->assertTrue($ticket->en_route_expires_at->isFuture());

        $this->postJson("/api/tickets/{$ticket->id}/present")->assertOk();
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    public function test_only_the_owner_can_answer_a_call(): void
    {
        $ticket = $this->calledTicketFor($this->user());

        Sanctum::actingAs($this->user());
        $this->postJson("/api/tickets/{$ticket->id}/en-route")->assertForbidden();
        $this->assertSame('called', $ticket->fresh()->status);
    }

    public function test_agent_marks_a_called_ticket_absent_with_a_recall_possible(): void
    {
        $ticket = $this->calledTicketFor($this->user());

        $this->postJson("/api/tickets/{$ticket->id}/mark-absent")
            ->assertOk()->assertJsonPath('absent_level', 1)->assertJsonPath('recall_possible', true);
        $this->assertSame('absent', $ticket->fresh()->status);
    }

    public function test_agent_serves_a_customer_without_smartphone_from_ticket_to_close(): void
    {
        $agent = $this->agentFor($this->service);
        Sanctum::actingAs($agent);

        $this->postJson('/api/agent/tickets', [
            'service_id' => $this->service->id,
            'customer_name' => 'Awa',
            'customer_phone' => '+22990000000',
        ])->assertSuccessful();

        $ticket = Ticket::where('service_id', $this->service->id)->latest('id')->firstOrFail();
        $this->assertNull($ticket->user_id);
        $this->assertSame('agent', $ticket->source);
        $this->assertSame('waiting', $ticket->status);
        $this->assertSame('2026-10-20', $ticket->valid_date->toDateString());

        $this->postJson("/api/services/{$this->service->id}/call-next")->assertOk();
        $this->assertSame('called', $ticket->fresh()->status);

        $this->postJson("/api/tickets/{$ticket->id}/recall")->assertOk();
        $this->postJson("/api/tickets/{$ticket->id}/close")->assertOk();
        $this->assertSame('closed', $ticket->fresh()->status);

        // Pas de compte, donc ni push ni SMS : l'agent annonce le numéro au guichet
        Bus::assertNotDispatched(SendPushNotification::class);
        Bus::assertNotDispatched(\App\Jobs\SendSmsNotification::class);
    }

    public function test_agent_cannot_create_a_ticket_for_a_service_it_does_not_serve(): void
    {
        $other = Service::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Urbanisme',
            'status' => 'open',
            'avg_service_time_minutes' => 5,
        ]);
        Sanctum::actingAs($this->agentFor($this->service));

        $this->postJson('/api/agent/tickets', ['service_id' => $other->id])->assertForbidden();
        $this->assertSame(0, Ticket::where('service_id', $other->id)->count());
    }

    // ── Envoi de fichier ────────────────────────────────────────────────────

    public function test_admin_uploads_a_service_sound_with_type_and_size_limits(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->user('admin', $this->establishment));
        $url = "/api/admin/services/{$this->service->id}/sound/upload";

        $this->postJson($url, ['sound' => UploadedFile::fake()->create('alerte.exe', 10, 'application/x-msdownload')])
            ->assertUnprocessable();
        $this->postJson($url, ['sound' => UploadedFile::fake()->create('long.mp3', 3000, 'audio/mpeg')])
            ->assertUnprocessable();

        $this->postJson($url, ['sound' => UploadedFile::fake()->create('alerte.mp3', 100, 'audio/mpeg')])
            ->assertOk();

        $this->assertNotEmpty($this->service->fresh()->sound_settings['sound_uri'] ?? null);
        $this->assertCount(1, Storage::disk('public')->allFiles('services/sounds'));

        // Remplacer puis supprimer le son ne laisse aucun fichier orphelin
        $this->postJson($url, ['sound' => UploadedFile::fake()->create('autre.mp3', 100, 'audio/mpeg')])->assertOk();
        $this->assertCount(1, Storage::disk('public')->allFiles('services/sounds'));

        $this->deleteJson("/api/admin/services/{$this->service->id}/sound")->assertOk();
        $this->assertCount(0, Storage::disk('public')->allFiles('services/sounds'));
        $this->assertNull($this->service->fresh()->sound_settings['sound_uri']);
    }

    public function test_sounds_go_to_object_storage_when_s3_is_configured(): void
    {
        config(['filesystems.media_disk' => 's3']);
        Storage::fake('s3');
        Storage::fake('public');
        Sanctum::actingAs($this->user('admin', $this->establishment));

        $this->postJson("/api/admin/services/{$this->service->id}/sound/upload", [
            'sound' => UploadedFile::fake()->create('alerte.mp3', 100, 'audio/mpeg'),
        ])->assertOk();

        $this->assertCount(1, Storage::disk('s3')->allFiles('services/sounds'));
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    public function test_admin_cannot_upload_a_sound_for_another_establishment(): void
    {
        Storage::fake('public');
        $other = Establishment::create(['name' => 'Banque', 'lat' => 6.3, 'lng' => 2.4, 'is_active' => true]);
        Sanctum::actingAs($this->user('admin', $other));

        $this->postJson("/api/admin/services/{$this->service->id}/sound/upload", [
            'sound' => UploadedFile::fake()->create('alerte.mp3', 100, 'audio/mpeg'),
        ])->assertForbidden();
    }
}
