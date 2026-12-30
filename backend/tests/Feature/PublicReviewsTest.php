<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Review;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Les avis publics d'un service ne montrent que la note : ni commentaire ni auteur.
 */
class PublicReviewsTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_reviews_show_rating_only(): void
    {
        $establishment = Establishment::create(['name' => 'Banque X', 'lat' => 6.32, 'lng' => 2.35, 'is_active' => true]);
        $service = Service::create([
            'establishment_id' => $establishment->id,
            'name' => 'Accueil',
            'status' => 'open',
            'avg_service_time_minutes' => 5,
            'opening_time' => '08:00:00',
            'closing_time' => '18:00:00',
        ]);
        $author = User::factory()->create(['name' => 'Aïcha Dossou', 'role' => 'user']);
        $ticket = Ticket::create([
            'user_id' => $author->id,
            'service_id' => $service->id,
            'number' => 'A-001-1230',
            'status' => 'closed',
            'priority' => 'normal',
            'valid_date' => now()->toDateString(),
        ]);
        Review::create([
            'ticket_id' => $ticket->id,
            'service_id' => $service->id,
            'user_id' => $author->id,
            'rating' => 4,
            'comment' => 'Accueil très lent ce matin',
        ]);

        $response = $this->getJson("/api/services/{$service->id}/reviews")
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('avg_rating', 4)
            ->assertJsonPath('reviews.0.rating', 4);

        $this->assertArrayNotHasKey('comment', $response->json('reviews.0'));
        $this->assertArrayNotHasKey('user', $response->json('reviews.0'));
        $this->assertArrayNotHasKey('user_id', $response->json('reviews.0'));
        $this->assertStringNotContainsString('Accueil très lent', $response->getContent());
        $this->assertStringNotContainsString('Aïcha', $response->getContent());

        // L'avis et son commentaire restent enregistrés.
        $this->assertDatabaseHas('reviews', ['ticket_id' => $ticket->id, 'comment' => 'Accueil très lent ce matin']);
    }
}
