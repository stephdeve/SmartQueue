<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendAnnouncementNotifications;
use App\Models\Announcement;
use App\Models\Service;
use App\Models\User;
use App\Services\AnnouncementAudience;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Annonces d'un établissement, côté personnel (routes role:agent,admin).
 *
 * Droits : l'admin gère toutes les annonces de son établissement ; un agent ne
 * publie, modifie et termine que celles de ses services. Il voit aussi celles de
 * tout l'établissement, sans pouvoir les modifier.
 */
class AnnouncementController extends Controller
{
    /** Annonces avec notification autorisées par établissement et par jour. */
    public const MAX_PUSH_PER_DAY = 5;

    /** Durée maximale d'une annonce, pour qu'un bandeau oublié ne reste pas des mois. */
    public const MAX_DAYS = 30;

    public function __construct(private readonly AnnouncementAudience $audience)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        [$establishmentId, $serviceIds] = $this->scope($user);
        $now = Carbon::now();

        $query = Announcement::query()
            ->where('establishment_id', $establishmentId)
            ->when($serviceIds !== null, fn ($q) => $q->where(
                fn ($w) => $w->whereNull('service_id')->orWhereIn('service_id', $serviceIds)
            ))
            ->with(['service:id,name', 'author:id,name']);

        match ($request->query('state')) {
            'active' => $query->active($now),
            'scheduled' => $query->whereNull('ended_at')->where('starts_at', '>', $now),
            'current' => $query->whereNull('ended_at')->where('ends_at', '>', $now),
            'ended' => $query->where(fn ($q) => $q->whereNotNull('ended_at')->orWhere('ends_at', '<=', $now)),
            default => null,
        };

        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);
        $page = $query->latest('created_at')->latest('id')->paginate($perPage);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($a) => $this->present($a, $user, $serviceIds))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** Nombre de clients qui recevraient la notification (aperçu avant publication). */
    public function audience(Request $request): JsonResponse
    {
        $data = $request->validate([
            'service_id' => ['nullable', 'integer'],
            'push_audience' => ['required', Rule::in(Announcement::PUSH_AUDIENCES)],
        ]);

        $user = $request->user();
        [$establishmentId, $serviceIds] = $this->scope($user);
        $serviceId = $this->checkTarget($establishmentId, $serviceIds, $data['service_id'] ?? null);

        return response()->json([
            'count' => $this->audience->count($establishmentId, $serviceId, $data['push_audience']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(Announcement::TYPES)],
            'title' => ['required', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:500'],
            'service_id' => ['nullable', 'integer'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'blocks_tickets' => ['sometimes', 'boolean'],
            'push_audience' => ['sometimes', Rule::in(Announcement::PUSH_AUDIENCES)],
        ]);

        $user = $request->user();
        [$establishmentId, $serviceIds] = $this->scope($user);
        $serviceId = $this->checkTarget($establishmentId, $serviceIds, $data['service_id'] ?? null);

        $blocks = (bool) ($data['blocks_tickets'] ?? false);
        $this->checkBlocking($data['type'], $blocks);

        $now = Carbon::now();
        $startsAt = isset($data['starts_at']) ? $this->localTime($data['starts_at']) : $now->copy();
        if ($startsAt->lt($now)) {
            $startsAt = $now->copy();
        }
        // Par défaut, jusqu'à la fin de la journée, comme les tickets
        $endsAt = isset($data['ends_at']) ? $this->localTime($data['ends_at']) : $startsAt->copy()->endOfDay();
        $this->checkPeriod($startsAt, $endsAt);

        $pushAudience = $data['push_audience'] ?? 'none';
        if ($pushAudience !== 'none') {
            $sentToday = Announcement::query()
                ->where('establishment_id', $establishmentId)
                ->where('push_audience', '!=', 'none')
                ->where('created_at', '>=', Carbon::today())
                ->count();
            if ($sentToday >= self::MAX_PUSH_PER_DAY) {
                throw ValidationException::withMessages([
                    'push_audience' => 'Limite atteinte : '.self::MAX_PUSH_PER_DAY.' annonces avec notification par jour '
                        .'pour votre établissement. Publiez sans notification ou réessayez demain.',
                ]);
            }
        }

        $announcement = Announcement::create([
            'establishment_id' => $establishmentId,
            'service_id' => $serviceId,
            'type' => $data['type'],
            'title' => $data['title'],
            'message' => $data['message'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'blocks_tickets' => $blocks,
            'push_audience' => $pushAudience,
            'created_by' => $user->id,
        ]);

        // Annonce immédiate : notifier tout de suite. Une annonce programmée est
        // notifiée à son début par announcements:send-due.
        if ($pushAudience !== 'none' && $startsAt->lte($now)) {
            SendAnnouncementNotifications::dispatch($announcement->id);
        }

        $announcement->refresh()->load(['service:id,name', 'author:id,name']);

        return response()->json(['data' => $this->present($announcement, $user, $serviceIds)], 201);
    }

    public function update(Request $request, Announcement $announcement): JsonResponse
    {
        $user = $request->user();
        [$establishmentId, $serviceIds] = $this->scope($user);
        $this->authorizeManage($announcement, $establishmentId, $serviceIds);

        if ($announcement->state() === 'ended') {
            throw ValidationException::withMessages(['announcement' => 'Cette annonce est terminée.']);
        }

        $data = $request->validate([
            'type' => ['sometimes', Rule::in(Announcement::TYPES)],
            'title' => ['sometimes', 'string', 'max:120'],
            'message' => ['sometimes', 'string', 'max:500'],
            'ends_at' => ['sometimes', 'date'],
            'blocks_tickets' => ['sometimes', 'boolean'],
        ]);

        $type = $data['type'] ?? $announcement->type;
        $blocks = array_key_exists('blocks_tickets', $data) ? (bool) $data['blocks_tickets'] : $announcement->blocks_tickets;
        $this->checkBlocking($type, $blocks);

        if (isset($data['ends_at'])) {
            $endsAt = $this->localTime($data['ends_at']);
            if ($endsAt->lte(Carbon::now())) {
                throw ValidationException::withMessages([
                    'ends_at' => 'La fin doit être dans le futur. Pour arrêter l\'annonce maintenant, utilisez « Terminer ».',
                ]);
            }
            $this->checkPeriod($announcement->starts_at, $endsAt);
            $data['ends_at'] = $endsAt;
        }

        $data['type'] = $type;
        $data['blocks_tickets'] = $blocks;
        $announcement->update($data);
        $announcement->load(['service:id,name', 'author:id,name']);

        return response()->json(['data' => $this->present($announcement, $user, $serviceIds)]);
    }

    /** Bouton « Terminer » : l'annonce disparaît de l'app et ne bloque plus rien. */
    public function end(Request $request, Announcement $announcement): JsonResponse
    {
        $user = $request->user();
        [$establishmentId, $serviceIds] = $this->scope($user);
        $this->authorizeManage($announcement, $establishmentId, $serviceIds);

        if ($announcement->ended_at === null) {
            $announcement->update(['ended_at' => Carbon::now()]);
        }
        $announcement->load(['service:id,name', 'author:id,name']);

        return response()->json(['data' => $this->present($announcement, $user, $serviceIds)]);
    }

    /**
     * Établissement de l'appelant et services qu'il peut gérer (null : tous, admin).
     *
     * @return array{0:int, 1:list<int>|null}
     */
    private function scope(User $user): array
    {
        if ($user->role === 'admin') {
            if (empty($user->establishment_id)) {
                abort(403, 'Aucun établissement n\'est rattaché à votre compte.');
            }

            return [(int) $user->establishment_id, null];
        }

        $serviceIds = $user->services()->pluck('services.id')->map(fn ($id) => (int) $id)->all();
        $establishmentId = (int) ($user->establishment_id
            ?: Service::query()->whereIn('id', $serviceIds)->value('establishment_id'));
        if ($establishmentId === 0) {
            abort(403, 'Aucun service ne vous est affecté.');
        }

        // Seuls les services de son établissement
        $serviceIds = Service::query()
            ->where('establishment_id', $establishmentId)
            ->whereIn('id', $serviceIds)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return [$establishmentId, $serviceIds];
    }

    /** Service visé par une annonce, vérifié pour l'appelant ; null = tout l'établissement. */
    private function checkTarget(int $establishmentId, ?array $serviceIds, mixed $serviceId): ?int
    {
        if ($serviceId === null || $serviceId === '') {
            if ($serviceIds !== null) {
                throw ValidationException::withMessages([
                    'service_id' => 'Choisissez le service concerné : un agent publie pour ses services.',
                ]);
            }

            return null;
        }

        $serviceId = (int) $serviceId;
        $belongs = Service::query()->whereKey($serviceId)->where('establishment_id', $establishmentId)->exists();
        if (!$belongs) {
            throw ValidationException::withMessages([
                'service_id' => 'Ce service n\'appartient pas à votre établissement.',
            ]);
        }
        if ($serviceIds !== null && !in_array($serviceId, $serviceIds, true)) {
            abort(403, 'Vous ne pouvez publier que pour les services qui vous sont affectés.');
        }

        return $serviceId;
    }

    private function authorizeManage(Announcement $announcement, int $establishmentId, ?array $serviceIds): void
    {
        if ((int) $announcement->establishment_id !== $establishmentId) {
            abort(404);
        }
        if (!$this->canManage($announcement, $serviceIds)) {
            abort(403, 'Seul l\'administrateur peut modifier une annonce qui concerne tout l\'établissement ou un autre service.');
        }
    }

    private function canManage(Announcement $announcement, ?array $serviceIds): bool
    {
        return $serviceIds === null
            || ($announcement->service_id !== null && in_array((int) $announcement->service_id, $serviceIds, true));
    }

    private function checkBlocking(string $type, bool $blocks): void
    {
        if ($blocks && !in_array($type, Announcement::BLOCKING_TYPES, true)) {
            throw ValidationException::withMessages([
                'blocks_tickets' => 'Seule une annonce de perturbation ou de fermeture peut suspendre la prise de tickets.',
            ]);
        }
    }

    private function checkPeriod(Carbon $startsAt, Carbon $endsAt): void
    {
        if ($endsAt->lte($startsAt)) {
            throw ValidationException::withMessages(['ends_at' => 'La fin doit être après le début.']);
        }
        if ($endsAt->gt($startsAt->copy()->addDays(self::MAX_DAYS))) {
            throw ValidationException::withMessages([
                'ends_at' => 'Une annonce dure au plus '.self::MAX_DAYS.' jours.',
            ]);
        }
    }

    /** Date envoyée par le client (avec ou sans fuseau), ramenée à l'heure du serveur. */
    private function localTime(string $value): Carbon
    {
        return Carbon::parse($value, config('app.timezone'))->setTimezone(config('app.timezone'));
    }

    private function present(Announcement $announcement, User $user, ?array $serviceIds): array
    {
        return array_merge($announcement->toPublicArray(), [
            'state' => $announcement->state(),
            'ended_at' => $announcement->ended_at?->toIso8601String(),
            'push_audience' => $announcement->push_audience,
            'push_sent_at' => $announcement->push_sent_at?->toIso8601String(),
            'push_recipients' => (int) $announcement->push_recipients,
            'created_at' => $announcement->created_at?->toIso8601String(),
            'author' => $announcement->author ? [
                'id' => $announcement->author->id,
                'name' => $announcement->author->name,
            ] : null,
            'can_manage' => $this->canManage($announcement, $serviceIds),
        ]);
    }
}
