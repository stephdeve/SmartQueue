<?php

namespace App\Notifications;

use App\Models\Subscription;
use App\Services\FedaPayClient;
use App\Services\SubscriptionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mails d'échéance d'abonnement (commande subscriptions:check) :
 * - « ending » : à l'admin de l'établissement, quelques jours avant la fin de l'essai
 *   ou de la période payée ;
 * - « expired » : à l'admin, quand la période est terminée (statut « Paiement en retard ») ;
 * - « expired_staff » : à l'équipe SmartQ (super admins), pour aller chercher le règlement.
 *
 * Envoyé par le worker de la file, comme le mot de passe oublié.
 */
class SubscriptionReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(
        public Subscription $subscription,
        public string $kind,
        public bool $wasTrial,
        public int $daysLeft = 0,
        public ?string $adminEmail = null,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $sub = $this->subscription;
        $establishment = $sub->establishment?->name ?? 'votre établissement';
        $plan = SubscriptionService::plan($sub->plan);
        $planName = $plan['name'] ?? $sub->plan;
        $wasTrial = $this->wasTrial;
        $end = $sub->current_period_end?->copy()->timezone(config('app.timezone'))->locale('fr')->isoFormat('dddd D MMMM YYYY');
        $frontend = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');

        if ($this->kind === 'expired_staff') {
            return (new MailMessage())
                ->subject("Paiement attendu : {$establishment}")
                ->greeting('Bonjour,')
                ->line(($wasTrial ? "L'essai gratuit" : 'La période payée')." de {$establishment} (offre {$planName}) s'est terminé le {$end}.")
                ->line('Son abonnement est passé en « Paiement en retard ». Rien n\'est bloqué : vous décidez de la suite depuis le back-office.')
                ->line($this->adminEmail ? "Admin de l'établissement : {$this->adminEmail}" : "Cet établissement n'a pas de compte admin : contactez-le directement.")
                ->action('Voir les abonnements', "{$frontend}/dashboard/saas/subscriptions")
                ->salutation('SmartQ');
        }

        $amount = $this->amountLine($sub, $plan);
        $billing = "{$frontend}/dashboard/billing";
        // Paiement en ligne ouvert (clé FedaPay configurée) : Mobile Money ou carte
        $online = FedaPayClient::isConfigured() && empty($plan['price_from']);
        $action = $online ? 'Régler en ligne' : 'Voir comment régler';
        $how = $online ? ' Le règlement se fait en ligne, par Mobile Money ou carte bancaire.' : '';

        if ($this->kind === 'expired') {
            return (new MailMessage())
                ->subject('Votre abonnement SmartQ est en attente de paiement')
                ->greeting('Bonjour,')
                ->line(($wasTrial ? "L'essai gratuit" : 'La période payée')." de {$establishment} (offre {$planName}) s'est terminé le {$end}.")
                ->line("Pour continuer à utiliser SmartQ, réglez votre abonnement. {$amount}{$how}")
                ->action($action, $billing)
                ->line('Si vous avez déjà réglé, ignorez ce message : votre abonnement sera activé dès réception.')
                ->salutation("L'équipe SmartQ");
        }

        $when = $this->daysLeft <= 1 ? 'demain' : "dans {$this->daysLeft} jours";
        $subject = $wasTrial
            ? "Votre essai SmartQ se termine {$when}"
            : "Votre abonnement SmartQ arrive à échéance {$when}";

        return (new MailMessage())
            ->subject($subject)
            ->greeting('Bonjour,')
            ->line(($wasTrial ? "L'essai gratuit" : "L'abonnement")." de {$establishment} (offre {$planName}) se termine le {$end}.")
            ->line("Pour continuer à utiliser SmartQ sans interruption, réglez votre abonnement avant cette date. {$amount}{$how}")
            ->action($action, $billing)
            ->salutation("L'équipe SmartQ");
    }

    private function amountLine(Subscription $sub, ?array $plan): string
    {
        if (!$plan) {
            return '';
        }
        $fmt = fn (int $v) => number_format($v, 0, ',', ' ').' FCFA';
        if (!empty($plan['price_from'])) {
            return 'Montant : selon votre devis (à partir de '.$fmt((int) $plan['monthly_price']).' par mois).';
        }
        $cycle = (string) ($sub->meta['billing_cycle'] ?? 'month');
        $monthly = SubscriptionService::monthlyAmount($sub->plan, $cycle);

        return $cycle === 'year'
            ? 'Montant : '.$fmt($monthly * 12).' par an.'
            : 'Montant : '.$fmt($monthly).' par mois.';
    }
}
