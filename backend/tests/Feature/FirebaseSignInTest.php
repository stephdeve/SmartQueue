<?php

namespace Tests\Feature;

use App\Jobs\DeleteFirebaseUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SignsIdTokens;
use Tests\TestCase;

/**
 * Connexion Google par Firebase Authentication : l'app envoie l'ID token
 * Firebase, vérifié sur le serveur (signature avec les clés de securetoken,
 * expiration, émetteur et audience = projet Firebase). Seuls les comptes Google
 * à l'e-mail vérifié sont admis, et le rôle n'est jamais celui du client.
 */
class FirebaseSignInTest extends TestCase
{
    use RefreshDatabase;
    use SignsIdTokens;

    private const JWKS = 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com';

    private const PROJECT = 'smartqueue-test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.firebase.project_id' => self::PROJECT]);
    }

    private function claims(array $overrides = []): array
    {
        return array_replace_recursive([
            'iss' => 'https://securetoken.google.com/'.self::PROJECT,
            'aud' => self::PROJECT,
            'sub' => 'firebase-uid-7',
            'user_id' => 'firebase-uid-7',
            'auth_time' => now()->subMinute()->timestamp,
            'iat' => now()->timestamp,
            'exp' => now()->addHour()->timestamp,
            'email' => 'Awa@Example.com',
            'email_verified' => true,
            'name' => 'Awa',
            'picture' => 'https://lh3.googleusercontent.com/a/photo',
            'firebase' => [
                'sign_in_provider' => 'google.com',
                'identities' => ['google.com' => ['google-sub-42'], 'email' => ['awa@example.com']],
            ],
        ], $overrides);
    }

    private function login(array $claims, array $extra = [])
    {
        return $this->postJson('/api/auth/firebase', ['id_token' => $this->signIdToken($claims)] + $extra);
    }

    public function test_une_premiere_connexion_cree_un_usager_lie_a_firebase_et_a_google(): void
    {
        $this->publishJwks(self::JWKS);

        $this->login($this->claims(), ['phone' => '+22990000000', 'role' => 'super_admin'])
            ->assertCreated()
            ->assertJsonPath('user.role', 'user')
            ->assertJsonPath('user.email', 'awa@example.com')
            ->assertJsonStructure(['token']);

        $user = User::firstOrFail();
        $this->assertSame('firebase-uid-7', $user->firebase_uid);
        $this->assertSame('google-sub-42', $user->google_id);
        $this->assertSame('+22990000000', $user->phone);
        $this->assertArrayNotHasKey('firebase_uid', $user->toArray());
    }

    public function test_les_connexions_suivantes_retrouvent_le_meme_compte(): void
    {
        $this->publishJwks(self::JWKS);
        $this->login($this->claims())->assertCreated();

        // E-mail changé côté Google : le compte reste retrouvé par l'uid Firebase
        $this->login($this->claims(['email' => 'nouvelle@example.com']))->assertOk();
        $this->assertSame(1, User::count());
    }

    public function test_un_compte_existant_est_lie_par_google_id_puis_par_email(): void
    {
        // Compte créé par l'ancienne connexion Google directe
        $legacy = User::factory()->create(['email' => 'ancien@example.com', 'google_id' => 'google-sub-42', 'role' => 'user']);
        // Compte e-mail + mot de passe au même e-mail qu'un autre compte Google
        $byEmail = User::factory()->create(['email' => 'kofi@example.com', 'role' => 'agent']);
        $this->publishJwks(self::JWKS);

        $this->login($this->claims())->assertOk()->assertJsonPath('user.id', $legacy->id);
        $this->assertSame('firebase-uid-7', $legacy->fresh()->firebase_uid);

        $this->login($this->claims([
            'sub' => 'firebase-uid-8',
            'email' => 'kofi@example.com',
            'firebase' => ['identities' => ['google.com' => ['google-sub-43']]],
        ]))->assertOk()->assertJsonPath('user.id', $byEmail->id)->assertJsonPath('user.role', 'agent');
        $this->assertSame('google-sub-43', $byEmail->fresh()->google_id);
        $this->assertSame(2, User::count());
    }

    public function test_les_tokens_invalides_sont_refuses(): void
    {
        $this->publishJwks(self::JWKS, ['test-key']);

        $cases = [
            'clé inconnue' => $this->signIdToken($this->claims(), 'cle-de-l-attaquant'),
            'autre projet (aud)' => $this->signIdToken($this->claims(['aud' => 'autre-projet'])),
            'autre émetteur' => $this->signIdToken($this->claims(['iss' => 'https://securetoken.google.com/autre-projet'])),
            'expiré' => $this->signIdToken($this->claims(['iat' => now()->subHours(2)->timestamp, 'exp' => now()->subHour()->timestamp])),
            'auth_time futur' => $this->signIdToken($this->claims(['auth_time' => now()->addHour()->timestamp])),
            'sans auth_time' => $this->signIdToken(array_diff_key($this->claims(), ['auth_time' => true])),
        ];

        foreach ($cases as $case => $token) {
            $this->postJson('/api/auth/firebase', ['id_token' => $token])->assertUnauthorized();
            $this->assertSame(0, User::count(), $case);
        }
    }

    public function test_seuls_les_comptes_google_a_l_email_verifie_sont_admis(): void
    {
        $this->publishJwks(self::JWKS);

        // E-mail + mot de passe créé directement dans Firebase, avec l'e-mail d'un autre
        $this->login($this->claims(['firebase' => ['sign_in_provider' => 'password']]))->assertUnauthorized();
        $this->login($this->claims(['firebase' => ['sign_in_provider' => 'anonymous']]))->assertUnauthorized();
        $this->login($this->claims(['email_verified' => false]))->assertUnauthorized();
        $this->assertSame(0, User::count());
    }

    public function test_sans_projet_firebase_la_connexion_est_indisponible(): void
    {
        config(['services.firebase.project_id' => null, 'services.firebase.service_account_json' => null]);
        $this->publishJwks(self::JWKS);

        $this->login($this->claims())->assertStatus(503);
        $this->assertSame(0, User::count());
    }

    public function test_le_projet_est_celui_du_compte_de_service_par_defaut(): void
    {
        config([
            'services.firebase.project_id' => null,
            'services.firebase.service_account_json' => json_encode(['project_id' => self::PROJECT]),
        ]);
        $this->publishJwks(self::JWKS);

        $this->login($this->claims())->assertCreated();
    }

    public function test_la_suppression_du_compte_supprime_le_compte_firebase(): void
    {
        $user = User::factory()->create(['role' => 'user', 'firebase_uid' => 'firebase-uid-7', 'google_id' => 'google-sub-42']);
        Sanctum::actingAs($user);
        Queue::fake();

        // Compte Google : pas de mot de passe connu de l'usager
        $this->deleteJson('/api/me')->assertOk();

        $this->assertNull(User::find($user->id));
        Queue::assertPushed(DeleteFirebaseUser::class, fn (DeleteFirebaseUser $job) => $job->firebaseUid === 'firebase-uid-7');
    }

    public function test_le_job_supprime_le_compte_firebase_avec_le_compte_de_service(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privatePem);
        config(['services.firebase.service_account_json' => json_encode([
            'project_id' => self::PROJECT,
            'client_email' => 'firebase-adminsdk@'.self::PROJECT.'.iam.gserviceaccount.com',
            'private_key' => $privatePem,
            'private_key_id' => 'cle-1',
        ])]);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.admin', 'expires_in' => 3599]),
            'https://identitytoolkit.googleapis.com/*' => Http::response(['kind' => 'identitytoolkit#DeleteAccountResponse']),
        ]);

        DeleteFirebaseUser::dispatchSync('firebase-uid-7');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            && substr_count((string) $request['assertion'], '.') === 2);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://identitytoolkit.googleapis.com/v1/projects/'.self::PROJECT.'/accounts:delete'
            && $request['localId'] === 'firebase-uid-7'
            && $request->hasHeader('Authorization', 'Bearer ya29.admin'));
    }

    public function test_un_compte_firebase_deja_absent_compte_comme_supprime(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privatePem);
        config(['services.firebase.service_account_json' => json_encode([
            'project_id' => self::PROJECT,
            'client_email' => 'firebase-adminsdk@'.self::PROJECT.'.iam.gserviceaccount.com',
            'private_key' => $privatePem,
        ])]);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.admin']),
            'https://identitytoolkit.googleapis.com/*' => Http::response(['error' => ['code' => 400, 'message' => 'USER_NOT_FOUND']], 400),
        ]);

        $this->assertTrue(app(\App\Services\FirebaseAuthService::class)->deleteUser('firebase-uid-7'));
    }
}
