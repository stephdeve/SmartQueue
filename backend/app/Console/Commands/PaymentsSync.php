<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\BillingService;
use App\Services\FedaPayClient;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Rattrapage des règlements FedaPay restés « en attente » : client qui ferme la
 * page avant le retour, webhook non configuré ou perdu pendant que l'instance
 * dormait. FedaPay fait expirer une transaction en attente après 24 h : au-delà
 * de 48 h, elle n'est plus relue.
 */
class PaymentsSync extends Command
{
    protected $signature = 'payments:sync';

    protected $description = 'Relit auprès de FedaPay le statut des règlements en attente';

    public function handle(BillingService $billing): int
    {
        if (!FedaPayClient::isConfigured()) {
            return self::SUCCESS;
        }

        $pending = Payment::query()
            ->where('provider', 'fedapay')
            ->where('status', 'pending')
            ->whereNotNull('provider_transaction_id')
            ->whereNull('applied_at')
            ->where('created_at', '>=', now()->subHours(48))
            ->where('created_at', '<=', now()->subMinutes(2))
            ->orderBy('created_at')
            ->limit(50)
            ->get();

        $approved = 0;
        foreach ($pending as $payment) {
            try {
                $payment = $billing->sync($payment);
                $approved += $payment->applied_at ? 1 : 0;
            } catch (RuntimeException $e) {
                $this->warn("Règlement {$payment->id} : {$e->getMessage()}");
            }
        }

        $this->info("{$pending->count()} règlement(s) relu(s), {$approved} approuvé(s).");

        return self::SUCCESS;
    }
}
