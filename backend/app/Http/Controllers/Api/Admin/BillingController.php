<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Subscription;
use App\Services\BillingService;
use App\Services\FedaPayClient;
use App\Services\SubscriptionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Facturation de l'établissement de l'admin connecté : montants à régler,
 * paiement par FedaPay et historique des règlements.
 */
class BillingController extends Controller
{
    public function __construct(private BillingService $billing)
    {
    }

    public function show(Request $request)
    {
        $establishmentId = $this->establishmentId($request);
        $subscription = Subscription::query()->where('establishment_id', $establishmentId)->first();

        $payments = Payment::query()
            ->where('establishment_id', $establishmentId)
            ->where('status', '!=', 'failed')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn (Payment $p) => BillingService::present($p))
            ->values();

        return response()->json([
            'online_payment' => FedaPayClient::isConfigured(),
            'sandbox' => FedaPayClient::isConfigured() && FedaPayClient::environment() === 'sandbox',
            'subscription' => SubscriptionService::present($subscription),
            'options' => BillingService::options(),
            'payments' => $payments,
        ]);
    }

    public function checkout(Request $request)
    {
        $data = $request->validate([
            'plan' => ['required', 'string', 'max:32'],
            'billing_cycle' => ['required', 'in:month,year'],
        ]);

        $result = $this->billing->checkout(
            $request->user(),
            $this->establishmentId($request),
            $data['plan'],
            $data['billing_cycle'],
        );

        return response()->json([
            'payment' => BillingService::present($result['payment']),
            'url' => $result['url'],
        ], 201);
    }

    /**
     * Retour de la page de paiement (?id=<transaction FedaPay>) : le statut est relu
     * auprès de FedaPay, jamais pris dans l'adresse.
     */
    public function verify(Request $request)
    {
        $data = $request->validate([
            'transaction_id' => ['required', 'string', 'max:64'],
        ]);

        $payment = Payment::query()
            ->where('establishment_id', $this->establishmentId($request))
            ->where('provider_transaction_id', $data['transaction_id'])
            ->first();
        if (!$payment) {
            abort(404, 'Règlement introuvable.');
        }

        try {
            $payment = $this->billing->sync($payment);
        } catch (RuntimeException) {
            throw ValidationException::withMessages([
                'payment' => 'Impossible de vérifier le paiement pour le moment. Il sera confirmé automatiquement dans quelques minutes.',
            ]);
        }

        $subscription = Subscription::query()->where('establishment_id', $payment->establishment_id)->first();

        return response()->json([
            'payment' => BillingService::present($payment),
            'subscription' => SubscriptionService::present($subscription),
        ]);
    }

    private function establishmentId(Request $request): int
    {
        $id = (int) ($request->attributes->get('scoped_establishment_id') ?: $request->user()->establishment_id);
        if (!$id) {
            abort(403, 'Aucun établissement rattaché à ce compte.');
        }

        return $id;
    }
}
