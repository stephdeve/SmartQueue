<?php

namespace App\Services;

use App\Support\IdTokenException;
use App\Support\IdTokenVerifier;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Firebase Authentication côté serveur, sans SDK Admin :
 * - vérification des ID tokens Firebase envoyés par l'app : signature avec les
 *   clés publiques de securetoken@system.gserviceaccount.com, expiration,
 *   émetteur https://securetoken.google.com/<projet> et audience = projet ;
 * - suppression du compte Firebase quand l'usager supprime son compte SmartQ
 *   (API Identity Toolkit), avec le compte de service déjà utilisé pour FCM.
 */
class FirebaseAuthService
{
    /** Clés publiques des ID tokens Firebase, au format JWK (jwks_uri de l'émetteur). */
    public const JWKS_URL = 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/identitytoolkit';

    /** Tolérance d'horloge pour auth_time, comme IdTokenVerifier pour exp et iat. */
    private const LEEWAY_SECONDS = 60;

    public function __construct(private readonly IdTokenVerifier $verifier) {}

    /** Projet Firebase : FIREBASE_PROJECT_ID, sinon celui du compte de service. */
    public function projectId(): ?string
    {
        $projectId = trim((string) config('services.firebase.project_id'));
        if ($projectId === '') {
            $projectId = trim((string) ($this->serviceAccount()['project_id'] ?? ''));
        }

        return $projectId !== '' ? $projectId : null;
    }

    /**
     * @return array<string, mixed>  Claims du token (sub = uid Firebase)
     *
     * @throws IdTokenException
     */
    public function verifyIdToken(string $idToken): array
    {
        $projectId = $this->projectId();
        if ($projectId === null) {
            throw IdTokenException::notConfigured();
        }

        $claims = $this->verifier->verify(
            $idToken,
            self::JWKS_URL,
            ['https://securetoken.google.com/'.$projectId],
            [$projectId],
        );

        if (!is_string($claims['sub']) || $claims['sub'] === '') {
            throw IdTokenException::invalid('sub vide');
        }
        if (!isset($claims['auth_time']) || (int) $claims['auth_time'] > now()->timestamp + self::LEEWAY_SECONDS) {
            throw IdTokenException::invalid('auth_time absent ou dans le futur');
        }

        return $claims;
    }

    /** Le compte de service permet-il d'appeler l'API Identity Toolkit ? */
    public function canDeleteUsers(): bool
    {
        $account = $this->serviceAccount();

        return $this->projectId() !== null && !empty($account['client_email']) && !empty($account['private_key']);
    }

    /** Supprime le compte Firebase $uid. true s'il est supprimé ou n'existe déjà plus. */
    public function deleteUser(string $uid): bool
    {
        if (!$this->canDeleteUsers()) {
            Log::warning('[Firebase] compte de service absent : suppression du compte Firebase impossible');

            return false;
        }

        $accessToken = $this->accessToken();
        if ($accessToken === null) {
            return false;
        }

        $response = Http::withToken($accessToken)->acceptJson()->timeout(10)->post(
            'https://identitytoolkit.googleapis.com/v1/projects/'.rawurlencode((string) $this->projectId()).'/accounts:delete',
            ['localId' => $uid],
        );

        if ($response->ok() || str_contains((string) $response->json('error.message'), 'USER_NOT_FOUND')) {
            return true;
        }

        Log::warning('[Firebase] suppression du compte refusée', [
            'status' => $response->status(),
            'error' => $response->json('error.message'),
        ]);

        return false;
    }

    /** Jeton d'accès du compte de service (assertion JWT signée, RFC 7523). */
    private function accessToken(): ?string
    {
        $account = $this->serviceAccount();
        $now = now()->timestamp;

        try {
            $assertion = JWT::encode([
                'iss' => $account['client_email'],
                'scope' => self::SCOPE,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ], (string) $account['private_key'], 'RS256', $account['private_key_id'] ?? null);
        } catch (\Throwable $e) {
            Log::warning('[Firebase] clé du compte de service illisible : '.$e->getMessage());

            return null;
        }

        $response = Http::asForm()->acceptJson()->timeout(10)->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        $token = $response->ok() ? $response->json('access_token') : null;
        if (!is_string($token) || $token === '') {
            Log::warning('[Firebase] jeton d\'accès refusé', ['status' => $response->status(), 'error' => $response->json('error')]);

            return null;
        }

        return $token;
    }

    /** @return array<string, mixed> */
    private function serviceAccount(): array
    {
        $decoded = json_decode((string) config('services.firebase.service_account_json'), true);

        return is_array($decoded) ? $decoded : [];
    }
}
