<?php

namespace App\Services;

use App\Models\Establishment;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\TicketQuotaAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Plafond de tickets par jour selon l'offre (config/plans.php, limits.tickets_per_day).
 *
 * - Seuls les tickets pris par les usagers (app et QR code) sont comptés et
 *   refusés une fois le plafond du jour atteint, jusqu'au lendemain.
 * - Ticket créé au guichet par un agent ou l'admin : ni compté, ni refusé.
 * - Admin prévenu une fois par jour à 80 % puis à 100 % ; l'équipe SmartQ à 100 %.
 *
 * Établissement sans abonnement ou offre illimitée : aucun plafond.
 */
class TicketQuota
{
    public const WARNING_PERCENT = 80;

    /** Origines des tickets pris par les usagers eux-mêmes */
    public const CLIENT_SOURCES = ['app', 'qr_scan'];

    public static function limitFor(?int $establishmentId): ?int
    {
        return SubscriptionService::limitFor($establishmentId, 'tickets_per_day');
    }

    /** Tickets pris par les usagers ce jour-là (tous statuts, annulés compris). */
    public static function usedOn(int $establishmentId, string $date): int
    {
        return Ticket::query()
            ->whereIn('service_id', Service::query()->select('id')->where('establishment_id', $establishmentId))
            ->whereIn('source', self::CLIENT_SOURCES)
            ->whereDate('valid_date', $date)
            ->count();
    }

    /**
     * Refuse (422) la prise de ticket par un client quand le plafond du jour est
     * atteint. Renvoie [plafond, tickets déjà pris] pour l'alerte, ou null sans plafond.
     *
     * @return array{0: int, 1: int}|null
     */
    public function assertClientCanTake(Service $service, string $date): ?array
    {
        $establishmentId = (int) $service->establishment_id;
        $limit = self::limitFor($establishmentId);
        if ($limit === null) {
            return null;
        }

        $used = self::usedOn($establishmentId, $date);
        if ($used >= $limit) {
            abort(422, 'Cet établissement a atteint son nombre maximal de tickets en ligne pour aujourd\'hui. '
                .'Présentez-vous directement à l\'accueil : un agent peut vous donner un ticket.');
        }

        return [$limit, $used];
    }

    /** Après la création d'un ticket : alerte à 80 % et à 100 %, une fois par jour chacune. */
    public function afterTicketTaken(int $establishmentId, string $date, int $limit, int $usedNow): void
    {
        $threshold = $usedNow >= $limit ? 100
            : ($usedNow >= (int) ceil($limit * self::WARNING_PERCENT / 100) ? self::WARNING_PERCENT : null);
        if ($threshold === null) {
            return;
        }
        if (!Cache::add("ticket-quota:{$establishmentId}:{$date}:{$threshold}", true, now()->addDays(2))) {
            return;
        }

        try {
            $establishment = Establishment::query()->find($establishmentId);
            $sub = Subscription::query()->where('establishment_id', $establishmentId)->first();
            $admins = User::query()
                ->where('role', 'admin')
                ->where('establishment_id', $establishmentId)
                ->whereNotNull('email')
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'inactive'))
                ->get();
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new TicketQuotaAlert($establishment?->name, $sub?->plan, $limit, $usedNow, $threshold, false));
            }
            if ($threshold === 100) {
                $staff = User::query()->where('role', 'super_admin')->whereNotNull('email')->get();
                if ($staff->isNotEmpty()) {
                    Notification::send($staff, new TicketQuotaAlert($establishment?->name, $sub?->plan, $limit, $usedNow, $threshold, true));
                }
            }
        } catch (\Throwable $e) {
            // Le ticket est pris : un e-mail manqué ne doit pas le défaire.
            Log::warning('Alerte de plafond de tickets non envoyée', ['establishment_id' => $establishmentId, 'error' => $e->getMessage()]);
        }
    }

    /** Offre suivante pour l'invitation à monter de niveau. */
    public static function nextPlan(?string $plan): ?array
    {
        $ids = array_keys((array) config('plans.plans', []));
        $index = array_search(SubscriptionService::normalizePlan($plan), $ids, true);
        if ($index === false || !isset($ids[$index + 1])) {
            return null;
        }

        return SubscriptionService::plan($ids[$index + 1]);
    }
}
