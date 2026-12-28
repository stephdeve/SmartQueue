<?php

namespace App\Notifications;

use App\Services\SubscriptionService;
use App\Services\TicketQuota;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Plafond de tickets du jour : à 80 % (bientôt atteint) puis à 100 % (atteint) pour
 * l'admin, avec l'invitation à passer à l'offre supérieure ; à 100 % pour l'équipe SmartQ.
 */
class TicketQuotaAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(
        public ?string $establishmentName,
        public ?string $plan,
        public int $limit,
        public int $used,
        public int $threshold,
        public bool $forStaff,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $establishment = $this->establishmentName ?: 'votre établissement';
        $planName = SubscriptionService::plan($this->plan)['name'] ?? (string) $this->plan;
        $next = TicketQuota::nextPlan($this->plan);
        $nextLimit = $next['limits']['tickets_per_day'] ?? null;
        $nextText = $next
            ? "L'offre {$next['name']} permet ".($nextLimit === null ? 'des tickets illimités' : "{$nextLimit} tickets par jour").'.'
            : '';
        $frontend = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');

        if ($this->forStaff) {
            return (new MailMessage())
                ->subject("Plafond de tickets atteint : {$establishment}")
                ->greeting('Bonjour,')
                ->line("{$establishment} a atteint aujourd'hui le plafond de son offre {$planName} : {$this->limit} tickets pris par ses clients dans la journée.")
                ->line('Ses clients ne peuvent plus prendre de ticket en ligne jusqu\'à demain. '.$nextText)
                ->action('Voir les abonnements', "{$frontend}/dashboard/saas/subscriptions")
                ->salutation('SmartQ');
        }

        $mail = (new MailMessage())->greeting('Bonjour,');
        if ($this->threshold >= 100) {
            $mail->subject('Limite de tickets atteinte : vos clients ne peuvent plus prendre de ticket aujourd\'hui')
                ->line("Vos clients ont pris aujourd'hui {$this->limit} tickets pour {$establishment} : c'est le maximum par jour de l'offre {$planName}.")
                ->line('Jusqu\'à demain, vos clients ne peuvent plus prendre de ticket dans l\'app ni par QR code. Vos agents peuvent toujours en créer au guichet.');
        } else {
            $mail->subject("Bientôt la limite de tickets du jour : {$this->used} sur {$this->limit}")
                ->line("Vos clients ont déjà pris {$this->used} tickets aujourd'hui pour {$establishment}, sur les {$this->limit} par jour de l'offre {$planName}.")
                ->line('Une fois la limite atteinte, vos clients ne pourront plus prendre de ticket dans l\'app ni par QR code jusqu\'à demain.');
        }

        return $mail
            ->line($nextText !== '' ? "Pour ne plus refuser de clients : {$nextText}" : '')
            ->action('Passer à l\'offre supérieure', "{$frontend}/dashboard/billing")
            ->salutation("L'équipe SmartQ");
    }
}
