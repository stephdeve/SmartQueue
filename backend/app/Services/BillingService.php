<?php

namespace App\Services;

use App\Models\Establishment;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\PaymentReceived;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Règlement des abonnements par FedaPay.
 *
 * 1. checkout() : le serveur calcule le montant (jamais le client), enregistre le
 *    règlement « pending », crée la transaction FedaPay et renvoie l'adresse de la
 *    page de paiement.
 * 2. sync() : le statut est toujours relu auprès de l'API FedaPay (retour du
 *    client, webhook, passage planifié payments:sync). Le statut annoncé dans
 *    l'adresse de retour ou dans un webhook n'est jamais cru tel quel.
 * 3. Paiement approuvé et montant conforme : la période d'abonnement est prolongée,
 *    une seule fois par règlement (verrou sur la ligne du règlement).
 */
class BillingService
{
    public const CYCLES = ['month' => 1, 'year' => 12];

    /** Statuts FedaPay conservés ; « transferred » (reversé au marchand) vaut « approved ». */
    private const STATUSES = ['pending', 'approved', 'declined', 'canceled', 'expired', 'refunded'];

    public function __construct(private FedaPayClient $fedapay)
    {
    }

    /** Toutes les offres du catalogue se règlent en ligne, à leur prix affiché. */
    public static function isPayableOnline(?string $plan): bool
    {
        $details = SubscriptionService::plan($plan);

        return $details !== null && (int) ($details['monthly_price'] ?? 0) > 0;
    }

    public static function amountFor(string $plan, string $cycle): int
    {
        return SubscriptionService::monthlyAmount($plan, $cycle) * self::CYCLES[$cycle];
    }

    /** @return list<array{plan: string, name: string, billing_cycle: string, months: int, amount: int, tickets_per_day: int|null}> */
    public static function options(): array
    {
        $options = [];
        foreach (array_keys((array) config('plans.plans', [])) as $plan) {
            if (!self::isPayableOnline($plan)) {
                continue;
            }
            foreach (self::CYCLES as $cycle => $months) {
                $options[] = [
                    'plan' => $plan,
                    'name' => (string) (SubscriptionService::plan($plan)['name'] ?? $plan),
                    'billing_cycle' => $cycle,
                    'months' => $months,
                    'amount' => self::amountFor($plan, $cycle),
                    'tickets_per_day' => SubscriptionService::plan($plan)['limits']['tickets_per_day'] ?? null,
                ];
            }
        }

        return $options;
    }

    /**
     * Lance un règlement et renvoie l'adresse de la page de paiement FedaPay.
     *
     * @return array{payment: Payment, url: string}
     */
    public function checkout(User $user, int $establishmentId, string $plan, string $cycle): array
    {
        $plan = SubscriptionService::normalizePlan($plan) ?? '';
        if (!array_key_exists($cycle, self::CYCLES)) {
            throw ValidationException::withMessages(['billing_cycle' => 'Périodicité inconnue.']);
        }
        if (!self::isPayableOnline($plan)) {
            throw ValidationException::withMessages(['plan' => 'Offre inconnue.']);
        }
        if (!FedaPayClient::isConfigured()) {
            throw ValidationException::withMessages([
                'plan' => 'Le paiement en ligne n\'est pas encore ouvert. Contactez l\'équipe SmartQ pour régler votre abonnement.',
            ]);
        }

        $establishment = Establishment::query()->findOrFail($establishmentId);
        $months = self::CYCLES[$cycle];
        $amount = self::amountFor($plan, $cycle);
        $planName = (string) (SubscriptionService::plan($plan)['name'] ?? $plan);

        $payment = Payment::query()->create([
            'establishment_id' => $establishment->id,
            'user_id' => $user->id,
            'provider' => 'fedapay',
            'reference' => 'SQ-'.now()->format('ymd').'-'.Str::upper(Str::random(10)),
            'plan' => $plan,
            'billing_cycle' => $cycle,
            'months' => $months,
            'amount' => $amount,
            'currency' => 'XOF',
            'status' => 'pending',
            'meta' => ['environment' => FedaPayClient::environment()],
        ]);

        try {
            $transaction = $this->fedapay->createTransaction([
                'description' => Str::limit(
                    "SmartQ, offre {$planName}, ".($months === 12 ? '1 an' : '1 mois')." : {$establishment->name}",
                    250,
                    ''
                ),
                'amount' => $amount,
                'currency' => ['iso' => 'XOF'],
                'callback_url' => self::callbackUrl(),
                'merchant_reference' => $payment->reference,
                'custom_metadata' => [
                    'payment_id' => $payment->id,
                    'establishment_id' => $establishment->id,
                ],
            ]);
            $transactionId = $transaction['id'] ?? null;
            if (!$transactionId) {
                throw new RuntimeException('FedaPay : identifiant de transaction absent de la réponse.');
            }
            $payment->provider_transaction_id = (string) $transactionId;
            $payment->save();

            $token = $this->fedapay->generateToken($transactionId);
        } catch (RuntimeException $e) {
            $payment->forceFill([
                'status' => 'failed',
                'meta' => array_merge((array) $payment->meta, ['error' => $e->getMessage()]),
            ])->save();
            Log::warning('Règlement FedaPay non créé', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages([
                'payment' => 'Le service de paiement ne répond pas pour le moment. Réessayez dans quelques minutes.',
            ]);
        }

        $payment->forceFill([
            'meta' => array_merge((array) $payment->meta, ['payment_url' => $token['url']]),
        ])->save();

        return ['payment' => $payment, 'url' => $token['url']];
    }

    /**
     * Relit le statut auprès de FedaPay et, si le paiement est approuvé, prolonge
     * l'abonnement. Sans effet sur un règlement déjà appliqué.
     */
    public function sync(Payment $payment): Payment
    {
        if ($payment->applied_at || !$payment->provider_transaction_id) {
            return $payment;
        }

        $transaction = $this->fedapay->retrieveTransaction($payment->provider_transaction_id);

        return $this->applyTransaction($payment, $transaction);
    }

    /** @param  array<string, mixed>  $transaction  transaction relue auprès de l'API FedaPay */
    public function applyTransaction(Payment $payment, array $transaction): Payment
    {
        $status = strtolower((string) ($transaction['status'] ?? ''));
        $status = $status === 'transferred' ? 'approved' : $status;
        if (!in_array($status, self::STATUSES, true)) {
            return $payment;
        }

        $applied = DB::transaction(function () use ($payment, $transaction, $status) {
            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($locked->applied_at) {
                return null;
            }

            $meta = (array) $locked->meta;
            $meta['provider_status'] = $transaction['status'] ?? null;

            if ($status === 'approved' && !$this->matches($locked, $transaction)) {
                // Montant, devise ou référence différents de ce qui a été demandé :
                // rien n'est activé, l'équipe vérifie à la main.
                $meta['mismatch'] = [
                    'amount' => $transaction['amount'] ?? null,
                    'reference' => $transaction['merchant_reference'] ?? null,
                ];
                $locked->forceFill(['status' => 'failed', 'meta' => $meta])->save();
                Log::error('Règlement FedaPay non conforme', ['payment_id' => $locked->id, 'transaction' => $transaction['id'] ?? null]);

                return null;
            }

            $locked->status = $status;
            if ($status !== 'approved') {
                $locked->meta = $meta;
                $locked->save();

                return null;
            }

            $subscription = $this->extendSubscription($locked);
            $locked->forceFill([
                'paid_at' => self::parseDate($transaction['approved_at'] ?? null) ?? now(),
                'applied_at' => now(),
                'period_end' => $subscription->current_period_end,
                'meta' => $meta,
            ])->save();

            return [$locked, $subscription];
        });

        if ($applied === null) {
            return $payment->fresh() ?? $payment;
        }

        [$paid, $subscription] = $applied;
        $this->notifyPaid($paid, $subscription);

        return $paid;
    }

    /**
     * Prolonge l'abonnement du nombre de mois réglés. Une période encore en cours
     * (essai ou période payée) n'est pas écourtée : la nouvelle part de sa fin.
     * Sinon (essai terminé, paiement en retard, annulé), elle part d'aujourd'hui.
     */
    private function extendSubscription(Payment $payment): Subscription
    {
        $sub = Subscription::query()->lockForUpdate()->firstOrNew(['establishment_id' => $payment->establishment_id]);
        $now = now();
        $running = $sub->exists
            && in_array($sub->status, ['trial', 'active'], true)
            && $sub->current_period_end
            && $sub->current_period_end->greaterThan($now);

        $base = $running ? $sub->current_period_end->copy() : $now->copy();
        $start = ($running && $sub->status === 'active' && $sub->current_period_start)
            ? $sub->current_period_start
            : $base->copy();

        $meta = is_array($sub->meta) ? $sub->meta : [];
        $meta['billing_cycle'] = $payment->billing_cycle;
        // Régler une offre solde la demande de changement en attente
        unset($meta['plan_change_request']);

        $sub->fill([
            'plan' => $payment->plan,
            'status' => 'active',
            'current_period_start' => $start,
            'current_period_end' => $base->copy()->addMonthsNoOverflow($payment->months),
            'canceled_at' => null,
            'meta' => $meta,
        ]);
        $sub->establishment_id = $payment->establishment_id;
        $sub->save();

        return $sub;
    }

    /** @param  array<string, mixed>  $transaction */
    private function matches(Payment $payment, array $transaction): bool
    {
        if ((int) ($transaction['amount'] ?? -1) !== (int) $payment->amount) {
            return false;
        }
        $reference = $transaction['merchant_reference'] ?? null;
        if ($reference !== null && $reference !== '' && $reference !== $payment->reference) {
            return false;
        }
        $iso = is_array($transaction['currency'] ?? null) ? ($transaction['currency']['iso'] ?? null) : null;

        return $iso === null || strtoupper((string) $iso) === strtoupper((string) $payment->currency);
    }

    private function notifyPaid(Payment $payment, Subscription $subscription): void
    {
        $establishment = Establishment::query()->find($payment->establishment_id);
        $admins = User::query()
            ->where('role', 'admin')
            ->where('establishment_id', $payment->establishment_id)
            ->whereNotNull('email')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'inactive'))
            ->get();
        $staff = User::query()->where('role', 'super_admin')->whereNotNull('email')->get();

        try {
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new PaymentReceived($payment, $subscription, $establishment?->name, false));
            }
            if ($staff->isNotEmpty()) {
                Notification::send($staff, new PaymentReceived($payment, $subscription, $establishment?->name, true));
            }
        } catch (\Throwable $e) {
            // Le règlement est enregistré : un e-mail manqué ne doit pas le défaire.
            Log::warning('E-mail de règlement non envoyé', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);
        }
    }

    /** Page Facturation du site : FedaPay y ajoute ?id=<transaction>&status=<statut>. */
    public static function callbackUrl(): string
    {
        $base = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');

        return $base.'/dashboard/billing';
    }

    /** @return array<string, mixed> */
    public static function present(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'reference' => $payment->reference,
            'plan' => $payment->plan,
            'plan_name' => SubscriptionService::plan($payment->plan)['name'] ?? $payment->plan,
            'billing_cycle' => $payment->billing_cycle,
            'months' => $payment->months,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'period_end' => $payment->period_end?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }

    private static function parseDate(mixed $value): ?CarbonInterface
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
