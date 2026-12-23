<?php

namespace Tests\Feature;

use App\Models\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SignsIdTokens;
use Tests\TestCase;

/**
 * Connexion avec Apple : identity token vérifié sur le serveur, liaison par
 * apple_id, e-mail relais accepté, nom pris seulement à la première connexion,
 * jeton Apple conservé chiffré puis révoqué à la suppression du compte.
 */
class AppleSignInTest extends TestCase
{
    use RefreshDatabase;
    use SignsIdTokens;

    private const BUNDLE_ID = 'com.example.smartq';
    private const KEYS = 'https://appleid.apple.com/auth/keys';

    private string $p8Public;

    protected function setUp(): void
    {
        parent::setUp();

        // Clé « Sign in with Apple » de test (format .p8 : EC P-256)
        $ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($ec, $p8);
        $this->p8Public = openssl_pkey_get_details($ec)['key'];

        config([
            'services.apple.client_ids' => self::BUNDLE_ID,
            'services.apple.team_id' => 'TEAM123456',
            'services.apple.key_id' => 'KEY1234567',
            // Comme collé dans une variable d'environnement sur une seule ligne
            'services.apple.private_key' => str_replace("\n", '\n', $p8),
        ]);
    }

    private function identityToken(array $overrides = []): string
    {
        return $this->signIdToken(array_merge([
            'iss' => 'https://appleid.apple.com',
            'aud' => self::BUNDLE_ID,
            'sub' => '001234.abcdef.1234',
            'email' => 'x7k2p9@privaterelay.appleid.com',
            'email_verified' => 'true',
            'is_private_email' => 'true',
            'iat' => now()->timestamp,
            'exp' => now()->addMinutes(10)->timestamp,
        ], $overrides));
    }

    private function fakeApple(array $tokenResponse = ['refresh_token' => 'r.apple-refresh', 'access_token' => 'a', 'id_token' => 'i']): void
    {
        Http::fake([
            self::KEYS => Http::response(['keys' => [self::idpKey('test-key')['public']]]),
            'https://appleid.apple.com/auth/token' => Http::response($tokenResponse),
            'https://appleid.apple.com/auth/revoke' => Http::response('', 200),
        ]);
    }

    public function test_premiere_connexion_cree_un_usager_avec_l_email_relais_et_le_nom(): void
    {
        $this->fakeApple();

        $this->postJson('/api/auth/apple', [
            'identity_token' => $this->identityToken(),
            'given_name' => 'Aïcha',
            'family_name' => 'Dossou',
            'role' => 'admin',
        ])->assertCreated()->assertJsonPath('user.role', 'user')->assertJsonStructure(['token']);

        $user = User::firstOrFail();
        $this->assertSame('Aïcha Dossou', $user->name);
        $this->assertSame('x7k2p9@privaterelay.appleid.com', $user->email);
        $this->assertSame('001234.abcdef.1234', $user->apple_id);
        $this->assertSame('user', $user->role);
    }

    public function test_les_connexions_suivantes_retrouvent_le_compte_sans_email_ni_changer_le_nom(): void
    {
        $user = User::factory()->create(['name' => 'Aïcha Dossou', 'apple_id' => '001234.abcdef.1234']);
        $this->fakeApple();
        $token = $this->signIdToken([
            'iss' => 'https://appleid.apple.com', 'aud' => self::BUNDLE_ID, 'sub' => '001234.abcdef.1234',
            'iat' => now()->timestamp, 'exp' => now()->addMinutes(10)->timestamp,
        ]);

        $this->postJson('/api/auth/apple', ['identity_token' => $token, 'given_name' => 'Autre'])
            ->assertOk()->assertJsonPath('user.id', $user->id);
        $this->assertSame('Aïcha Dossou', $user->fresh()->name);
        $this->assertSame(1, User::count());
    }

    public function test_un_compte_existant_au_meme_email_est_lie(): void
    {
        $user = User::factory()->create(['email' => 'awa@example.com', 'role' => 'user']);
        $this->fakeApple();

        $this->postJson('/api/auth/apple', ['identity_token' => $this->identityToken(['email' => 'Awa@example.com'])])
            ->assertOk()->assertJsonPath('user.id', $user->id);
        $this->assertSame('001234.abcdef.1234', $user->fresh()->apple_id);
    }

    public function test_les_tokens_invalides_sont_refuses(): void
    {
        $this->fakeApple();

        $this->postJson('/api/auth/apple', ['identity_token' => $this->identityToken(['aud' => 'com.autre.app'])])->assertUnauthorized();
        $this->postJson('/api/auth/apple', ['identity_token' => $this->identityToken(['exp' => now()->subMinutes(5)->timestamp])])->assertUnauthorized();
        $this->postJson('/api/auth/apple', ['identity_token' => $this->signIdToken(['sub' => 'x'], 'cle-inconnue')])->assertUnauthorized();
        $this->assertSame(0, User::count());

        config(['services.apple.client_ids' => '']);
        $this->postJson('/api/auth/apple', ['identity_token' => $this->identityToken()])->assertStatus(503);
    }

    public function test_le_code_est_echange_et_le_jeton_conserve_chiffre(): void
    {
        $this->fakeApple();

        $this->postJson('/api/auth/apple', [
            'identity_token' => $this->identityToken(),
            'authorization_code' => 'c.code-a-usage-unique',
        ])->assertCreated();

        Http::assertSent(function (Request $request) {
            if ($request->url() !== 'https://appleid.apple.com/auth/token') {
                return false;
            }
            $secret = JWT::decode($request['client_secret'], new Key($this->p8Public, 'ES256'));

            return $request['code'] === 'c.code-a-usage-unique'
                && $request['client_id'] === self::BUNDLE_ID
                && $request['grant_type'] === 'authorization_code'
                && $secret->iss === 'TEAM123456' && $secret->sub === self::BUNDLE_ID
                && $secret->aud === 'https://appleid.apple.com';
        });

        $user = User::firstOrFail();
        $this->assertSame(['client_id' => self::BUNDLE_ID, 'refresh_token' => 'r.apple-refresh'], $user->apple_token);
        $raw = (string) DB::table('users')->where('id', $user->id)->value('apple_token');
        $this->assertStringNotContainsString('r.apple-refresh', $raw);
    }

    public function test_la_suppression_du_compte_revoque_le_jeton_apple(): void
    {
        $this->fakeApple();
        $user = User::factory()->create(['role' => 'user', 'apple_id' => '001234.abcdef.1234']);
        $user->forceFill(['apple_token' => ['client_id' => self::BUNDLE_ID, 'refresh_token' => 'r.apple-refresh']])->save();
        Sanctum::actingAs($user);

        // Compte Apple : pas de mot de passe connu de l'usager
        $this->deleteJson('/api/me')->assertOk();

        $this->assertNull(User::find($user->id));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://appleid.apple.com/auth/revoke'
            && $request['token'] === 'r.apple-refresh'
            && $request['token_type_hint'] === 'refresh_token'
            && $request['client_id'] === self::BUNDLE_ID);
    }
}
