<?php

namespace App\Services;

use App\Support\IdTokenException;
use App\Support\IdTokenVerifier;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Connexion avec Apple, côté serveur :
 * - vérification de l'identity token (signature avec les clés d'Apple,
 *   expiration, émetteur, audience = bundle iOS / Services ID configurés) ;
 * - échange du code d'autorisation contre un jeton de rafraîchissement ;
 * - révocation de ce jeton quand l'usager supprime son compte (App Store).
 *
 * La clé privée .p8 reste sur le serveur (APPLE_PRIVATE_KEY), jamais dans l'app.
 */
class AppleSignInService
{
    public const ISSUER = 'https://appleid.apple.com';
    private const KEYS_URL = 'https://appleid.apple.com/auth/keys';
    private const TOKEN_URL = 'https://appleid.apple.com/auth/token';
    private const REVOKE_URL = 'https://appleid.apple.com/auth/revoke';

    public function __construct(private readonly IdTokenVerifier $verifier) {}

    /**
     * @return array<string, mixed> Claims de l'identity token
     *
     * @throws IdTokenException
     */
    public function verifyIdentityToken(string $identityToken): array
    {
        return $this->verifier->verify(
            $identityToken,
            self::KEYS_URL,
            [self::ISSUER],
            explode(',', (string) config('services.apple.client_ids', '')),
        );
    }

    /** Clé « Sign in with Apple » configurée : échange de code et révocation possibles. */
    public function canCallApple(): bool
    {
        return filled(config('services.apple.team_id'))
            && filled(config('services.apple.key_id'))
            && filled($this->privateKey());
    }

    /**
     * Échange le code d'autorisation (valable 5 min, usage unique) contre un
     * jeton de rafraîchissement. null si la clé n'est pas configurée ou si Apple refuse.
     */
    public function exchangeAuthorizationCode(string $code, string $clientId): ?string
    {
        if (!$this->canCallApple()) {
            Log::warning('[Apple] APPLE_TEAM_ID / APPLE_KEY_ID / APPLE_PRIVATE_KEY absents : jeton non conservé, révocation impossible');

            return null;
        }

        $response = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
            'client_id' => $clientId,
            'client_secret' => $this->clientSecret($clientId),
            'code' => $code,
            'grant_type' => 'authorization_code',
        ]);

        if (!$response->ok() || !is_string($response->json('refresh_token'))) {
            Log::warning('[Apple] échange du code refusé', ['status' => $response->status(), 'error' => $response->json('error')]);

            return null;
        }

        return $response->json('refresh_token');
    }

    /** Révoque le jeton de rafraîchissement ; true si Apple l'a accepté. */
    public function revoke(string $refreshToken, string $clientId): bool
    {
        if (!$this->canCallApple()) {
            Log::warning('[Apple] clé absente : révocation impossible');

            return false;
        }

        $response = Http::asForm()->timeout(10)->post(self::REVOKE_URL, [
            'client_id' => $clientId,
            'client_secret' => $this->clientSecret($clientId),
            'token' => $refreshToken,
            'token_type_hint' => 'refresh_token',
        ]);

        if (!$response->ok()) {
            Log::warning('[Apple] révocation refusée', ['status' => $response->status(), 'error' => $response->json('error')]);
        }

        return $response->ok();
    }

    /**
     * client_secret exigé par Apple : JWT ES256 signé avec la clé .p8,
     * émis par l'équipe (team_id) pour l'identifiant client donné. Durée 5 min.
     */
    public function clientSecret(string $clientId): string
    {
        $now = now()->timestamp;

        return JWT::encode([
            'iss' => (string) config('services.apple.team_id'),
            'iat' => $now,
            'exp' => $now + 300,
            'aud' => self::ISSUER,
            'sub' => $clientId,
        ], (string) $this->privateKey(), 'ES256', (string) config('services.apple.key_id'));
    }

    /** Contenu PEM de la clé ; accepte les « \n » écrits littéralement dans la variable. */
    private function privateKey(): ?string
    {
        $key = config('services.apple.private_key');

        return filled($key) ? str_replace('\n', "\n", trim((string) $key)) : null;
    }
}
