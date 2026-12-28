<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\BillingService;
use App\Services\FedaPayClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Webhook FedaPay (POST /api/webhooks/fedapay).
 *
 * La signature X-FEDAPAY-SIGNATURE est vérifiée quand FEDAPAY_WEBHOOK_SECRET est
 * renseigné. Dans tous les cas, le contenu de l'événement ne sert qu'à retrouver
 * le règlement : son statut est relu auprès de l'API FedaPay avant toute activation.
 * FedaPay attend une réponse 2xx et réessaie sinon ; un événement inconnu ou déjà
 * traité est donc acquitté.
 */
class FedaPayWebhookController extends Controller
{
    public function __invoke(Request $request, BillingService $billing)
    {
        $payload = (string) $request->getContent();
        $secret = (string) config('services.fedapay.webhook_secret');

        if ($secret !== '' && !FedaPayClient::verifyWebhookSignature($payload, $request->header('X-FEDAPAY-SIGNATURE'), $secret)) {
            Log::warning('Webhook FedaPay refusé : signature invalide', ['ip' => $request->ip()]);

            return response()->json(['received' => false], 400);
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            return response()->json(['received' => false], 400);
        }

        $name = (string) ($event['name'] ?? '');
        if ($name !== '' && !str_starts_with($name, 'transaction.')) {
            return response()->json(['received' => true]);
        }

        $entity = is_array($event['entity'] ?? null) ? $event['entity'] : [];
        $transactionId = $entity['id'] ?? $event['object_id'] ?? null;
        $reference = $entity['merchant_reference'] ?? null;

        $payment = null;
        if ($transactionId !== null && $transactionId !== '') {
            $payment = Payment::query()->where('provider_transaction_id', (string) $transactionId)->first();
        }
        if (!$payment && is_string($reference) && $reference !== '') {
            $payment = Payment::query()->where('reference', $reference)->first();
        }
        if (!$payment || $payment->applied_at) {
            return response()->json(['received' => true]);
        }

        try {
            $billing->sync($payment);
        } catch (RuntimeException $e) {
            // FedaPay réessaiera ; payments:sync rattrape aussi les règlements en attente.
            Log::warning('Webhook FedaPay : statut non relu', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            return response()->json(['received' => false], 503);
        }

        return response()->json(['received' => true]);
    }
}
