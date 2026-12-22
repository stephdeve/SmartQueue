<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Service;
use App\Models\User;
use App\Services\QrCodeService;
use App\Services\ServiceAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Renommage en SmartQ : les QR codes sont générés en smartq://service/{token},
 * ceux déjà imprimés en vqs:// restent valides et aucun token ne change.
 */
class QrCodeSchemeTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_les_nouveaux_qr_codes_utilisent_le_schema_smartq(): void
    {
        $qr = app(QrCodeService::class)->generateForService($this->service);

        $this->assertSame('smartq://service/'.$qr['token'], $qr['content']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $qr['url']);
        $this->assertSame($qr['content'], app(QrCodeService::class)->getServiceQrInfo($this->service->fresh())['content']);
    }

    public function test_les_codes_smartq_vqs_et_web_donnent_le_meme_token(): void
    {
        $qr = app(QrCodeService::class);
        $token = (string) Str::uuid();

        $this->assertSame($token, $qr->parseQrContent("smartq://service/{$token}"));
        $this->assertSame($token, $qr->parseQrContent("vqs://service/{$token}"));
        $this->assertSame($token, $qr->parseQrContent("  SMARTQ://service/{$token}\n"));
        $this->assertSame($token, $qr->parseQrContent("https://smartq.example/s/{$token}"));
        $this->assertNull($qr->parseQrContent("smartqueue://service/{$token}"));
        $this->assertNull($qr->parseQrContent('smartq://service/pas-un-uuid'));
    }

    public function test_un_code_imprime_en_vqs_et_le_nouveau_code_visent_le_meme_ticket(): void
    {
        $qr = app(QrCodeService::class)->generateForService($this->service);
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));

        $first = $this->postJson('/api/qr-scan', ['qr_content' => "vqs://service/{$qr['token']}"])
            ->assertSuccessful()
            ->assertJsonPath('action', 'created');

        $this->postJson('/api/qr-scan', ['qr_content' => $qr['content']])
            ->assertOk()
            ->assertJsonPath('action', 'show_existing')
            ->assertJsonPath('ticket.id', $first->json('ticket.id'));
    }

    public function test_la_migration_redessine_les_images_sans_changer_les_tokens(): void
    {
        $token = (string) Str::uuid();
        $this->service->update(['qr_code_token' => $token, 'qr_code_url' => 'data:image/svg+xml;base64,ancien', 'qr_generated_at' => now()->subMonth()]);
        $generatedAt = $this->service->fresh()->qr_generated_at;

        $migration = require database_path('migrations/2026_12_22_000001_render_service_qr_codes_with_smartq_scheme.php');
        $migration->up();
        $migration->up(); // idempotente

        $service = $this->service->fresh();
        $this->assertSame($token, $service->qr_code_token);
        $this->assertEquals($generatedAt, $service->qr_generated_at);
        $this->assertSame(
            app(QrCodeService::class)->renderDataUrl("smartq://service/{$token}"),
            $service->qr_code_url,
        );
        $this->assertSame(1, DB::table('services')->whereNotNull('qr_code_token')->count());
    }
}
