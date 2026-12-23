<?php

namespace App\Support;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Vérifie un ID token OpenID Connect (Google, Apple) sur le serveur :
 * signature RS256 avec les clés publiques du fournisseur (JWKS), expiration,
 * émetteur et audience. Aucune confiance n'est accordée au client.
 *
 * Les clés sont mises en cache 6 h et relues une fois si le token est signé
 * par une clé inconnue (rotation des clés chez le fournisseur).
 */
class IdTokenVerifier
{
    /** Tolérance d'horloge entre ce serveur et le fournisseur, en secondes. */
    private const LEEWAY_SECONDS = 60;

    /**
     * @param  string[]  $issuers   Émetteurs acceptés (claim iss)
     * @param  string[]  $audiences Identifiants clients de l'application (claim aud)
     * @return array<string, mixed>  Claims du token
     *
     * @throws IdTokenException
     */
    public function verify(string $idToken, string $jwksUrl, array $issuers, array $audiences): array
    {
        $audiences = array_values(array_filter(array_map('trim', $audiences)));
        if ($audiences === []) {
            throw IdTokenException::notConfigured();
        }

        $kid = $this->keyId($idToken);
        $jwks = $this->keys($jwksUrl);
        if (!$this->hasKey($jwks, $kid)) {
            $jwks = $this->keys($jwksUrl, refresh: true);
        }

        JWT::$leeway = max(JWT::$leeway, self::LEEWAY_SECONDS);
        // Horloge de l'application (now()) pour exp/nbf/iat, et non time() :
        // même référence que le reste du code, et contrôlable dans les tests.
        $previousTimestamp = JWT::$timestamp;
        JWT::$timestamp = now()->timestamp;

        try {
            $claims = json_decode(json_encode(JWT::decode($idToken, JWK::parseKeySet($jwks, 'RS256'))), true);
        } catch (\UnexpectedValueException|\DomainException|\InvalidArgumentException $e) {
            // Signature invalide, token expiré ou pas encore valide, clé inconnue, format incorrect
            throw IdTokenException::invalid($e->getMessage());
        } finally {
            JWT::$timestamp = $previousTimestamp;
        }

        if (!is_array($claims) || !isset($claims['exp'], $claims['sub'])) {
            throw IdTokenException::invalid('exp ou sub absent');
        }
        if (!in_array($claims['iss'] ?? null, $issuers, true)) {
            throw IdTokenException::invalid('émetteur inattendu');
        }
        $tokenAudiences = (array) ($claims['aud'] ?? []);
        if (array_intersect($tokenAudiences, $audiences) === []) {
            throw IdTokenException::wrongAudience();
        }

        return $claims;
    }

    private function keyId(string $idToken): ?string
    {
        $header = json_decode((string) JWT::urlsafeB64Decode(explode('.', $idToken)[0] ?? ''), true);

        return is_array($header) && isset($header['kid']) ? (string) $header['kid'] : null;
    }

    private function hasKey(array $jwks, ?string $kid): bool
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (($key['kid'] ?? null) === $kid) {
                return true;
            }
        }

        return false;
    }

    /** @return array{keys: array<int, array<string, mixed>>} */
    private function keys(string $jwksUrl, bool $refresh = false): array
    {
        $cacheKey = 'jwks:'.sha1($jwksUrl);
        if ($refresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addHours(6), function () use ($jwksUrl) {
            $response = Http::timeout(10)->acceptJson()->get($jwksUrl);
            if (!$response->ok() || !is_array($response->json('keys'))) {
                // Non mis en cache : nouvel essai à la prochaine connexion
                throw IdTokenException::keysUnavailable();
            }

            return ['keys' => $response->json('keys')];
        });
    }
}
