<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Règlement FedaPay approuvé : confirmation à l'admin de l'établissement et avis à
 * l'équipe SmartQ (super admins). Le reçu officiel est celui que FedaPay envoie.
 */
class PaymentReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(
        public Payment $payment,
        public Subscription $subscription,
        public ?string $establishmentName,
        public bool $forStaff,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $p = $this->payment;
        $establishment = $this->establishmentName ?: 'votre établissement';
        $planName = SubscriptionService::plan($p->plan)['name'] ?? $p->plan;
        $amount = number_format((int) $p->amount, 0, ',', ' ').' FCFA';
        $duration = $p->months === 12 ? '1 an' : ($p->months === 1 ? '1 mois' : "{$p->months} mois");
        $end = $this->subscription->current_period_end?->copy()->timezone(config('app.timezone'))
            ->locale('fr')->isoFormat('dddd D MMMM YYYY');
        $frontend = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');

        if ($this->forStaff) {
            return (new MailMessage())
                ->subject("Paiement reçu : {$establishment}, {$amount}")
                ->greeting('Bonjour,')
                ->line("{$establishment} a réglé {$amount} par FedaPay : offre {$planName}, {$duration}.")
                ->line("Abonnement actif jusqu'au {$end}.")
                ->line("Référence : {$p->reference} (transaction FedaPay {$p->provider_transaction_id}).")
                ->action('Voir les abonnements', "{$frontend}/dashboard/saas/subscriptions")
                ->salutation('SmartQ');
        }

        return (new MailMessage())
            ->subject('Paiement reçu : votre abonnement SmartQ est actif')
            ->greeting('Bonjour,')
            ->line("Nous avons bien reçu votre règlement de {$amount} pour {$establishment} : offre {$planName}, {$duration}.")
            ->line("Votre abonnement est actif jusqu'au {$end}.")
            ->line("Référence du règlement : {$p->reference}. Le reçu de paiement vous est envoyé par FedaPay.")
            ->action('Voir ma facturation', "{$frontend}/dashboard/billing")
            ->salutation("L'équipe SmartQ");
    }
}
