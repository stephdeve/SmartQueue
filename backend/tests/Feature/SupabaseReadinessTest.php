<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ServiceAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Comportements propres à PostgreSQL / Supabase.
 */
class SupabaseReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_public_table_has_row_level_security_on_postgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row Level Security : PostgreSQL uniquement.');
        }

        $unprotected = collect(DB::select(
            "SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = 'public' AND c.relkind IN ('r','p') AND NOT c.relrowsecurity"
        ))->pluck('relname')->all();

        $this->assertSame([], $unprotected, 'Tables encore lisibles par l\'API REST de Supabase');
    }

    public function test_a_restored_table_gets_row_level_security_on_the_next_migrate(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row Level Security : PostgreSQL uniquement.');
        }

        // Table restaurée depuis une sauvegarde, sans RLS, et aucune migration en attente
        DB::statement('CREATE TABLE restored_from_backup (id bigint)');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertTrue((bool) DB::selectOne(
            "SELECT relrowsecurity FROM pg_class WHERE relname = 'restored_from_backup'"
        )->relrowsecurity);
    }

    public function test_agent_queue_search_ignores_case(): void
    {
        Bus::fake();
        Carbon::setTestNow(Carbon::parse('2026-10-20 10:00:00'));

        $establishment = Establishment::create(['name' => 'Mairie', 'lat' => 6.37, 'lng' => 2.39, 'is_active' => true]);
        $service = Service::create([
            'establishment_id' => $establishment->id, 'name' => 'État civil', 'status' => 'open',
            'avg_service_time_minutes' => 5, 'opening_time' => '08:00:00', 'closing_time' => '18:00:00',
        ]);
        app(ServiceAvailabilityService::class)->ensureWorkingDaysExist($service);

        foreach (['Aïcha Dossou', 'Koffi Agbo'] as $i => $name) {
            Ticket::create([
                'service_id' => $service->id, 'number' => 'A00'.($i + 1), 'status' => 'waiting',
                'priority' => 'normal', 'position' => $i + 1, 'source' => 'agent',
                'valid_date' => '2026-10-20', 'customer_name' => $name,
            ]);
        }

        $agent = User::factory()->create(['role' => 'agent', 'establishment_id' => $establishment->id]);
        $agent->services()->attach($service->id);
        Sanctum::actingAs($agent);

        $names = collect($this->getJson("/api/services/{$service->id}/queue?search=DOSSOU")->assertOk()->json('tickets'))
            ->pluck('customer_name')->all();

        $this->assertSame(['Aïcha Dossou'], $names);
    }
}
