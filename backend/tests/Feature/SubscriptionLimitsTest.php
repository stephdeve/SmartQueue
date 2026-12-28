<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Limites d'agents et de services des offres (config/plans.php), appliquées à la
 * création seulement : Starter 3 agents et 5 services, Professional 10 agents et
 * services illimités.
 */
class SubscriptionLimitsTest extends TestCase
{
    use RefreshDatabase;

    private Establishment $establishment;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();

        $this->establishment = Establishment::create(['name' => 'Banque', 'lat' => 6.37, 'lng' => 2.39, 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => 'admin', 'establishment_id' => $this->establishment->id]);
        Sanctum::actingAs($this->admin);
    }

    private function subscribe(string $plan): void
    {
        Subscription::create(['establishment_id' => $this->establishment->id, 'plan' => $plan, 'status' => 'trial']);
    }

    private function createAgent(int $i, string $status = 'active')
    {
        return $this->postJson('/api/admin/agents', [
            'name' => "Agent $i",
            'email' => "agent$i@example.com",
            'status' => $status,
        ]);
    }

    private function createService(int $i)
    {
        return $this->postJson('/api/admin/services', [
            'establishment_id' => $this->establishment->id,
            'name' => "Service $i",
        ]);
    }

    public function test_starter_allows_three_active_agents_then_refuses(): void
    {
        $this->subscribe('starter');
        foreach ([1, 2, 3] as $i) {
            $this->createAgent($i)->assertOk();
        }

        $this->createAgent(4)
            ->assertStatus(422)
            ->assertJsonValidationErrors('agents', 'error.details')
            ->assertJsonPath('error.message', "Limite de votre offre Starter atteinte : 3 agents actifs au maximum. Passez à l'offre supérieure (Paramètres, rubrique Abonnement) ou désactivez un agent.");
        $this->assertSame(3, User::query()->where('role', 'agent')->count());
    }

    public function test_a_deactivated_agent_frees_a_seat_and_reactivating_takes_it_back(): void
    {
        $this->subscribe('starter');
        $ids = [];
        foreach ([1, 2, 3] as $i) {
            $ids[] = $this->createAgent($i)->assertOk()->json('id');
        }

        // Un agent créé désactivé ne compte pas
        $inactive = $this->createAgent(4, 'inactive')->assertOk()->json('id');

        // Désactiver un agent libère une place…
        $this->putJson("/api/admin/agents/{$ids[0]}", ['status' => 'inactive'])->assertOk();
        $this->createAgent(5)->assertOk();

        // …et réactiver quand l'offre est pleine est refusé
        $this->putJson("/api/admin/agents/{$inactive}", ['status' => 'active'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('agents', 'error.details');
        $this->assertSame('inactive', User::find($inactive)->status);

        // Modifier un agent actif sans changer son statut reste possible
        $this->putJson("/api/admin/agents/{$ids[1]}", ['name' => 'Agent renommé'])->assertOk();
    }

    public function test_starter_allows_five_services_then_refuses(): void
    {
        $this->subscribe('starter');
        foreach ([1, 2, 3, 4, 5] as $i) {
            $this->createService($i)->assertSuccessful();
        }

        $this->createService(6)
            ->assertStatus(422)
            ->assertJsonValidationErrors('services', 'error.details');
        $this->assertSame(5, Service::query()->count());
    }

    public function test_professional_has_unlimited_services_and_ten_agents(): void
    {
        $this->subscribe('professional');
        foreach (range(1, 7) as $i) {
            $this->createService($i)->assertSuccessful();
        }
        foreach (range(1, 10) as $i) {
            $this->createAgent($i)->assertOk();
        }
        $this->createAgent(11)->assertStatus(422);
    }

    public function test_establishment_already_over_the_limit_keeps_everything(): void
    {
        // Ancien établissement : 6 services, plus que les 5 de Starter
        foreach ([1, 2, 3, 4, 5, 6] as $i) {
            Service::create(['establishment_id' => $this->establishment->id, 'name' => "Ancien $i", 'status' => 'open']);
        }
        $this->subscribe('starter');

        $this->createService(7)->assertStatus(422);
        $this->assertSame(6, Service::query()->count(), 'rien n\'est retiré');
        $first = Service::query()->first();
        $this->putJson("/api/admin/services/{$first->id}", ['name' => 'Renommé'])->assertOk();
    }

    public function test_no_subscription_means_no_limit(): void
    {
        foreach (range(1, 6) as $i) {
            $this->createService($i)->assertSuccessful();
        }
        foreach (range(1, 4) as $i) {
            $this->createAgent($i)->assertOk();
        }
    }

    public function test_catalog_limits_include_daily_tickets_with_enterprise_unlimited(): void
    {
        $this->getJson('/api/plans')
            ->assertOk()
            ->assertJsonPath('plans.0.limits', ['agents' => 3, 'services' => 5, 'tickets_per_day' => 200])
            ->assertJsonPath('plans.1.limits', ['agents' => 10, 'services' => null, 'tickets_per_day' => 400])
            ->assertJsonPath('plans.2.limits', ['agents' => null, 'services' => null, 'tickets_per_day' => null]);
    }
}
