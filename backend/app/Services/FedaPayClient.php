<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Appels à l'API FedaPay (v1), sans le SDK : création d'une transaction, jeton de
 * la page de paiement, lecture du statut, vérification de la signature des webhooks.
 *
 * Références : SDK officiel fedapay/fedapay-php (Requestor, Transaction,
 * WebhookSignature) et docs.fedapay.com (création de transaction, collectes, webhooks).
 */
class FedaPayClient
{
    public const SANDBOX_BASE = 'https://sandbox-api.fedapay.com/v1';

    public const LIVE_BASE = 'https://api.fedapay.com/v1';

    /** Écart toléré entre l'horodatage signé d'un webhook et l'heure du serveur (SDK : 300 s). */
    public const WEBHOOK_TOLERANCE = 300;

    public static function isConfigured(): bool
    {
        return trim((string) config('services.fedapay.secret_key')) !== '';
    }

    public static function environment(): string
    {
        return in_array(config('services.fedapay.environment'), ['live', 'production'], true) ? 'live' : 'sandbox';
    }

    public static function baseUrl(): string
    {
        return self::environment() === 'live' ? self::LIVE_BASE : self::SANDBOX_BASE;
    }

    /**
     * Crée une transaction en attente.
     *
     * @param  array<string, mixed>  $payload  description, amount, currency, callback_url…
     * @return array<string, mixed> la transaction (id, reference, status…)
     */
    public function createTransaction(array $payload): array
    {
        return self::unwrap($this->send('post', '/transactions', $payload), 'transaction');
    }

    /** @return array{token: string, url: string} */
    public function generateToken(int|string $transactionId): array
    {
        $body = $this->send('post', '/transactions/'.rawurlencode((string) $transactionId).'/token');
        $token = (string) ($body['token'] ?? '');
        $url = (string) ($body['url'] ?? '');
        if ($url === '' || !str_starts_with($url, 'https://')) {
            throw new RuntimeException('FedaPay : adresse de paiement absente de la réponse.');
        }

        return ['token' => $token, 'url' => $url];
    }

    /** @return array<string, mixed> */
    public function retrieveTransaction(int|string $transactionId): array
    {
        return self::unwrap($this->send('get', '/transactions/'.rawurlencode((string) $transactionId)), 'transaction');
    }

    /**
     * Vérifie l'en-tête X-FEDAPAY-SIGNATURE (« t=<horodatage>,s=<signature> ») :
     * HMAC-SHA256 de « <horodatage>.<corps brut> » avec la clé du webhook, comme
     * WebhookSignature::verifyHeader du SDK.
     */
    public static function verifyWebhookSignature(string $payload, ?string $header, string $secret, ?int $now = null): bool
    {
        if ($header === null || $header === '' || $secret === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $item) {
            $parts = explode('=', trim($item), 2);
            if (count($parts) !== 2) {
                continue;
            }
            if ($parts[0] === 't' && ctype_digit($parts[1])) {
                $timestamp = (int) $parts[1];
            } elseif ($parts[0] === 's') {
                $signatures[] = $parts[1];
            }
        }
        if ($timestamp === null || $signatures === []) {
            return false;
        }
        if (abs(($now ?? now()->getTimestamp()) - $timestamp) > self::WEBHOOK_TOLERANCE) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Les exemples du SDK renvoient l'objet sous une clé « v1/transaction », la
     * référence de l'API le montre à plat : les deux formes sont acceptées.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function unwrap(array $body, string $resource): array
    {
        foreach (["v1/$resource", $resource] as $key) {
            if (isset($body[$key]) && is_array($body[$key])) {
                return $body[$key];
            }
        }

        return $body;
    }

    /** @return array<string, mixed> */
    private function send(string $method, string $path, array $payload = []): array
    {
        if (!self::isConfigured()) {
            throw new RuntimeException('FedaPay n\'est pas configuré (FEDAPAY_SECRET_KEY).');
        }

        try {
            /** @var Response $response */
            $response = $this->http()->{$method}($path, $method === 'get' ? null : $payload);
        } catch (ConnectionException $e) {
            Log::warning('FedaPay injoignable', ['path' => $path, 'error' => $e->getMessage()]);
            throw new RuntimeException('FedaPay injoignable.', 0, $e);
        }

        if (!$response->successful()) {
            Log::warning('FedaPay a refusé la requête', [
                'path' => $path,
                'status' => $response->status(),
                'message' => $response->json('message'),
                'errors' => $response->json('errors'),
            ]);
            throw new RuntimeException('FedaPay a refusé la requête ('.$response->status().').');
        }

        $body = $response->json();

        return is_array($body) ? $body : [];
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::baseUrl())
            ->withToken((string) config('services.fedapay.secret_key'))
            ->acceptJson()
            ->asJson()
            ->timeout(max(5, (int) config('services.fedapay.timeout', 20)))
            ->connectTimeout(10);
    }
}
