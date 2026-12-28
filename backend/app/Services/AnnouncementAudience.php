<?php

namespace App\Services;

use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Clients qui reçoivent la notification d'une annonce.
 *
 *  - today : clients avec un ticket encore en cours aujourd'hui dans le service
 *            visé (ou dans un service de l'établissement si l'annonce le vise entier) ;
 *  - all   : les mêmes, plus ceux qui ont l'établissement en favori et ceux qui y
 *            ont pris un ticket ces 30 derniers jours ;
 *  - none  : personne.
 *
 * Seuls les comptes clients (rôle user) sont visés : le personnel voit les
 * annonces dans le tableau de bord.
 */
class AnnouncementAudience
{
    private const ACTIVE_STATUSES = ['waiting', 'called', 'en_route', 'present', 'absent'];

    public function query(int $establishmentId, ?int $serviceId, string $audience): Builder
    {
        $users = User::query()->where('role', 'user');

        if ($audience !== 'today' && $audience !== 'all') {
            return $users->whereRaw('1 = 0');
        }

        $serviceIds = $serviceId !== null
            ? [$serviceId]
            : Service::query()->where('establishment_id', $establishmentId)->pluck('id')->all();

        $ticketHolders = fn () => Ticket::query()
            ->select('user_id')
            ->whereIn('service_id', $serviceIds)
            ->whereNotNull('user_id');

        $today = $ticketHolders()
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->whereDate('valid_date', Carbon::today());

        if ($audience === 'today') {
            return $users->whereIn('id', $today);
        }

        $recent = $ticketHolders()->where('created_at', '>=', Carbon::now()->subDays(30));

        return $users->where(function (Builder $q) use ($today, $recent, $establishmentId) {
            $q->whereIn('id', $today)
              ->orWhereIn('id', $recent)
              ->orWhereHas('favoriteEstablishments', fn ($f) => $f->where('establishments.id', $establishmentId));
        });
    }

    public function count(int $establishmentId, ?int $serviceId, string $audience): int
    {
        return $this->query($establishmentId, $serviceId, $audience)->count();
    }
}
