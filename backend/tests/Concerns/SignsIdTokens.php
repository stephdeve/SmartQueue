<?php

namespace Tests\Concerns;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

/**
 * Faux fournisseur d'identité (Google, Apple) : une vraie paire de clés RSA,
 * des ID tokens signés RS256 et la publication des clés publiques (JWKS) via
 * Http::fake. La signature est donc réellement vérifiée par le serveur.
 */
trait SignsIdTokens
{
    /** @var array<string, array{private: string, public: array<string, string>}> */
    private static array $idpKeys = [];

    /** ID token signé avec la clé $kid (créée au premier usage). */
    protected function signIdToken(array $claims, string $kid = 'test-key'): string
    {
        return JWT::encode($claims, self::idpKey($kid)['private'], 'RS256', $kid);
    }

    /** Publie à l'URL $jwksUrl les clés publiques $kids. */
    protected function publishJwks(string $jwksUrl, array $kids = ['test-key']): void
    {
        Http::fake([
            $jwksUrl => Http::response(['keys' => array_map(fn ($kid) => self::idpKey($kid)['public'], $kids)]),
        ]);
    }

    private static function idpKey(string $kid): array
    {
        if (!isset(self::$idpKeys[$kid])) {
            $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($resource, $privatePem);
            $rsa = openssl_pkey_get_details($resource)['rsa'];

            self::$idpKeys[$kid] = [
                'private' => $privatePem,
                'public' => [
                    'kty' => 'RSA',
                    'use' => 'sig',
                    'alg' => 'RS256',
                    'kid' => $kid,
                    'n' => JWT::urlsafeB64Encode($rsa['n']),
                    'e' => JWT::urlsafeB64Encode($rsa['e']),
                ],
            ];
        }

        return self::$idpKeys[$kid];
    }
}
