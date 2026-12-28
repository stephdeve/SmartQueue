<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Models\User;
use App\Notifications\SubscriptionReminder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Échéances des abonnements (essai gratuit ou période payée), sans paiement en ligne :
 * - 7 jours puis 1 jour avant la fin : e-mail de rappel à l'admin de l'établissement ;
 * - à la fin : statut « Paiement en retard » (past_due), e-mail à l'admin et à
 *   l'équipe SmartQ (super admins).
 *
 * Rien n'est bloqué : le super admin décide de la suite (activer à réception du
 * règlement, ou désactiver l'établissement). Chaque e-mail part une seule fois par
 * période (meta.reminders), même si la commande tourne plusieurs fois par jour.
 */
class SubscriptionsCheck extends Command
{
    protected $signature = 'subscriptions:check';
    protected $description = 'Send subscription end reminders and mark ended periods as past due';

    /** Rappels avant la fin, du plus tôt au plus tard (jours restants). */
    private const REMINDERS = ['j7' => 7, 'j1' => 1];

    public function handle(): int
    {
        $now = Carbon::now();
        $stats = ['reminders' => 0, 'expired' => 0];

        Subscription::query()
            ->with('establishment')
            ->whereIn('status', ['trial', 'active'])
            ->whereNotNull('current_period_end')
            ->orderBy('id')
            ->each(function (Subscription $sub) use ($now, &$stats) {
                $end = $sub->current_period_end;
                $period = $end->toDateString();
                $meta = is_array($sub->meta) ? $sub->meta : [];
                $sent = (array) ($meta['reminders'][$period] ?? []);
                $wasTrial = $sub->status === 'trial';
                $admins = $this->admins($sub);

                if ($end->lte($now)) {
                    $meta['reminders'][$period] = array_values(array_unique([...$sent, 'expired']));
                    $sub->forceFill(['status' => 'past_due', 'meta' => $meta])->save();

                    foreach ($admins as $admin) {
                        $admin->notify(new SubscriptionReminder($sub, 'expired', $wasTrial));
                    }
                    foreach (User::query()->where('role', 'super_admin')->whereNotNull('email')->get() as $staff) {
                        $staff->notify(new SubscriptionReminder($sub, 'expired_staff', $wasTrial, 0, $admins->first()?->email));
                    }
                    $stats['expired']++;

                    return;
                }

                // Jours calendaires restants, à l'heure du Bénin
                $tz = config('app.timezone');
                $daysLeft = (int) $now->copy()->timezone($tz)->startOfDay()
                    ->diffInDays($end->copy()->timezone($tz)->startOfDay(), true);

                // Le rappel le plus proche de l'échéance qui est dû ; les plus lointains
                // sont considérés comme passés (pas de rappel J-7 envoyé à J-1).
                $due = null;
                foreach (self::REMINDERS as $key => $days) {
                    if ($daysLeft <= $days) {
                        $due = $key;
                    }
                }
                if ($due === null || in_array($due, $sent, true)) {
                    return;
                }

                $covered = array_keys(array_filter(self::REMINDERS, fn ($d) => $d >= self::REMINDERS[$due]));
                $meta['reminders'][$period] = array_values(array_unique([...$sent, ...$covered]));
                $sub->forceFill(['meta' => $meta])->save();

                foreach ($admins as $admin) {
                    $admin->notify(new SubscriptionReminder($sub, 'ending', $wasTrial, max($daysLeft, 1)));
                }
                $stats['reminders']++;
            });

        $this->info("Rappels : {$stats['reminders']} · Périodes terminées : {$stats['expired']}");

        return self::SUCCESS;
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    private function admins(Subscription $sub)
    {
        return User::query()
            ->where('role', 'admin')
            ->where('establishment_id', $sub->establishment_id)
            ->whereNotNull('email')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'inactive'))
            ->get();
    }
}
