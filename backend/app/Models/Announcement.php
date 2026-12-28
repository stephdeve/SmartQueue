<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Annonce d'un établissement à ses clients : bandeau dans l'app tant qu'elle est
 * active, notification push facultative à la publication.
 */
class Announcement extends Model
{
    public const TYPES = ['info', 'disruption', 'closure', 'request'];

    /** Seules ces annonces peuvent suspendre la prise de ticket. */
    public const BLOCKING_TYPES = ['disruption', 'closure'];

    public const PUSH_AUDIENCES = ['none', 'today', 'all'];

    protected $fillable = [
        'establishment_id',
        'service_id',
        'type',
        'title',
        'message',
        'starts_at',
        'ends_at',
        'blocks_tickets',
        'push_audience',
        'push_sent_at',
        'push_recipients',
        'created_by',
        'ended_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'ended_at' => 'datetime',
        'push_sent_at' => 'datetime',
        'blocks_tickets' => 'boolean',
        'push_recipients' => 'integer',
    ];

    public function establishment()
    {
        return $this->belongsTo(Establishment::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Annonces visibles à cet instant : commencées, ni expirées ni terminées. */
    public function scopeActive(Builder $query, ?Carbon $at = null): Builder
    {
        $at = $at ?? Carbon::now();

        return $query->whereNull('ended_at')
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>', $at);
    }

    /** Annonces qui concernent ce service : les siennes et celles de tout l'établissement. */
    public function scopeForService(Builder $query, Service $service): Builder
    {
        return $query->where('establishment_id', $service->establishment_id)
            ->where(fn (Builder $q) => $q->whereNull('service_id')->orWhere('service_id', $service->id));
    }

    public function isActive(?Carbon $at = null): bool
    {
        $at = $at ?? Carbon::now();

        return $this->ended_at === null && $this->starts_at->lte($at) && $this->ends_at->gt($at);
    }

    /** Statut lisible pour le tableau de bord. */
    public function state(?Carbon $at = null): string
    {
        $at = $at ?? Carbon::now();
        if ($this->ended_at !== null || $this->ends_at->lte($at)) {
            return 'ended';
        }

        return $this->starts_at->gt($at) ? 'scheduled' : 'active';
    }

    /** Annonce active qui suspend la prise de ticket pour ce service, s'il y en a une. */
    public static function blockingFor(Service $service, ?Carbon $at = null): ?self
    {
        return static::query()
            ->active($at)
            ->forService($service)
            ->where('blocks_tickets', true)
            ->latest('starts_at')
            ->first();
    }

    /** Annonces actives d'un service, prêtes pour l'API publique. */
    public static function publicListForService(Service $service): array
    {
        return static::query()
            ->active()
            ->forService($service)
            ->with('service:id,name')
            ->orderBy('starts_at')
            ->get()
            ->map->toPublicArray()
            ->values()
            ->all();
    }

    /** Ce que voit le client dans l'app. */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'establishment_id' => $this->establishment_id,
            'service_id' => $this->service_id,
            'service_name' => $this->service?->name,
            'type' => $this->type,
            'title' => $this->title,
            'message' => $this->message,
            'blocks_tickets' => (bool) $this->blocks_tickets,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
        ];
    }
}
