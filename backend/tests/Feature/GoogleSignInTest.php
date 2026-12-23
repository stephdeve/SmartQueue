<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SignsIdTokens;
use Tests\TestCase;

/**
 * Connexion Google : l'ID token est vérifié sur le serveur (signature avec les
 * clés de Google, expiration, émetteur, audience), le compte est retrouvé par
 * google_id puis par e-mail vérifié, et le rôle n'est jamais celui du client.
 */
class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;
    use SignsIdTokens;

    private const JWKS = 'https://www.googleapis.com/oauth2/v3/certs';
    private const AUDIENCE = 'web-client.apps.googleusercontent.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_ids' => 'ios-client.apps.googleusercontent.com, '.self::AUDIENCE]);
    }

    private function claims(array $overrides = []): array
    {
        return array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => self::AUDIENCE,
            'sub' => 'google-sub-42',
            'email' => 'koffi@example.com',
            'email_verified' => true,
            'name' => 'Koffi',
            'iat' => now()->timestamp,
            'exp' => now()->addHour()->timestamp,
        ], $overrides);
    }

    public function test_un_token_signe_par_une_cle_inconnue_est_refuse(): void
    {
        $this->publishJwks(self::JWKS, ['google-key']);
        $forged = $this->signIdToken($this->claims(), 'cle-de-l-attaquant');

        $this->postJson('/api/auth/google', ['id_token' => $forged])->assertUnauthorized();
        $this->assertDatabaseMissing('users', ['email' => 'koffi@example.com']);
    }

    public function test_un_token_expire_est_refuse(): void
    {
        $this->publishJwks(self::JWKS);
        $token = $this->signIdToken($this->claims(['iat' => now()->subHours(2)->timestamp, 'exp' => now()->subHour()->timestamp]));

        $this->postJson('/api/auth/google', ['id_token' => $token])->assertUnauthorized();
    }

    public function test_un_token_d_un_autre_emetteur_est_refuse(): void
    {
        $this->publishJwks(self::JWKS);
        $token = $this->signIdToken($this->claims(['iss' => 'https://faux-google.example']));

        $this->postJson('/api/auth/google', ['id_token' => $token])->assertUnauthorized();
    }

    public function test_sans_client_configure_la_connexion_google_est_indisponible(): void
    {
        config(['services.google.client_ids' => '']);
        $this->publishJwks(self::JWKS);

        $this->postJson('/api/auth/google', ['id_token' => $this->signIdToken($this->claims())])->assertStatus(503);
        $this->assertDatabaseMissing('users', ['email' => 'koffi@example.com']);
    }

    public function test_le_compte_est_retrouve_par_google_id_meme_si_l_email_a_change(): void
    {
        $user = User::factory()->create(['email' => 'ancien@example.com', 'google_id' => 'google-sub-42', 'role' => 'user']);
        $this->publishJwks(self::JWKS);

        $this->postJson('/api/auth/google', ['id_token' => $this->signIdToken($this->claims())])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
        $this->assertSame(1, User::count());
    }

    public function test_un_compte_mot_de_passe_au_meme_email_est_lie_sans_doublon(): void
    {
        $user = User::factory()->create(['email' => 'Koffi@Example.com', 'role' => 'agent']);
        $this->publishJwks(self::JWKS);

        $this->postJson('/api/auth/google', ['id_token' => $this->signIdToken($this->claims()), 'role' => 'super_admin'])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.role', 'agent');
        $this->assertSame('google-sub-42', $user->fresh()->google_id);
        $this->assertSame(1, User::count());
    }

    public function test_l_inscription_google_d_un_compte_existant_ouvre_ce_compte(): void
    {
        $user = User::factory()->create(['google_id' => 'google-sub-42', 'email' => 'autre@example.com']);
        $this->publishJwks(self::JWKS);

        $this->postJson('/api/auth/google/register', ['id_token' => $this->signIdToken($this->claims())])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
        $this->assertSame(1, User::count());
    }

    public function test_les_cles_sont_mises_en_cache_et_relues_apres_rotation(): void
    {
        Http::fake([
            self::JWKS => Http::sequence()
                ->push(['keys' => [self::idpKey('ancienne')['public']]])
                ->push(['keys' => [self::idpKey('ancienne')['public'], self::idpKey('nouvelle')['public']]]),
        ]);

        $this->postJson('/api/auth/google', ['id_token' => $this->signIdToken($this->claims(), 'ancienne')])->assertOk();
        $this->postJson('/api/auth/google', ['id_token' => $this->signIdToken($this->claims(), 'ancienne')])->assertOk();
        Http::assertSentCount(1); // clés en cache

        $this->postJson('/api/auth/google', ['id_token' => $this->signIdToken($this->claims(), 'nouvelle')])->assertOk();
        Http::assertSentCount(2); // clé inconnue : relecture unique
    }
}
