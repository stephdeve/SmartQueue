<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Admin: 1 manage per-service sound alert configuration.
 *
 * sound_settings shape stored in services.sound_settings (jsonb):
 * {
 *   "enabled": true,
 *   "sound_uri": null,          // null = bundled default, string = custom URL
 *   "repeat_interval_seconds": 30,
 *   "volume": 1.0,
 *   "push_channel_id": "smartqueue-calls"
 * }
 */
class ServiceSoundController extends Controller
{
    private const DEFAULTS = [
        'enabled'                  => true,
        'sound_uri'                => null,
        'repeat_interval_seconds'  => 30,
        'volume'                   => 1.0,
        'push_channel_id'          => 'smartqueue-calls',
    ];

    public function show(Request $request, Service $service): JsonResponse
    {
        $this->assertScoped($request, $service);

        return response()->json([
            'data' => $this->resolved($service),
        ]);
    }

    public function update(Request $request, Service $service): JsonResponse
    {
        $this->assertScoped($request, $service);

        $validated = $request->validate([
            'enabled'                 => 'sometimes|boolean',
            'sound_uri'               => 'sometimes|nullable|string|max:512',
            'repeat_interval_seconds' => 'sometimes|integer|min:10|max:300',
            'volume'                  => 'sometimes|numeric|min:0|max:1',
            'push_channel_id'         => 'sometimes|string|max:64',
        ]);

        $current = $service->sound_settings ?? [];
        $service->update(['sound_settings' => array_merge(self::DEFAULTS, $current, $validated)]);

        return response()->json([
            'data' => $this->resolved($service->fresh()),
        ]);
    }

    /**
     * Upload a custom sound file for the service (MP3/WAV/OGG, max 2 MB).
     * Stocké sur le disque des médias publics (bucket public Supabase en production)
     * et l'URL est enregistrée dans sound_settings.sound_uri. L'ancien fichier est
     * supprimé pour ne pas consommer l'espace de stockage gratuit.
     */
    public function uploadSound(Request $request, Service $service): JsonResponse
    {
        $this->assertScoped($request, $service);

        $request->validate([
            'sound' => 'required|file|mimes:mp3,wav,ogg|max:2048',
        ]);

        $disk = (string) config('filesystems.media_disk', 'public');
        $file = $request->file('sound');
        $path = $file->storeAs(
            'services/sounds',
            // Extension déduite du contenu (mimes validé) plutôt que du nom fourni par le client
            'service_' . $service->id . '_' . Str::random(8) . '.' . ($file->extension() ?: 'mp3'),
            $disk
        );

        if ($path === false) {
            return response()->json(['message' => "Le fichier n'a pas pu être enregistré. Réessayez."], 503);
        }

        $current = $service->sound_settings ?? [];
        $this->deleteStoredSound($current['sound_uri'] ?? null);

        $service->update([
            'sound_settings' => array_merge(self::DEFAULTS, $current, ['sound_uri' => Storage::disk($disk)->url($path)]),
        ]);

        return response()->json([
            'data' => $this->resolved($service->fresh()),
        ]);
    }

    /**
     * Remove the custom sound and revert to the bundled default.
     */
    public function deleteSound(Request $request, Service $service): JsonResponse
    {
        $this->assertScoped($request, $service);

        $current = $service->sound_settings ?? [];
        $this->deleteStoredSound($current['sound_uri'] ?? null);

        $service->update([
            'sound_settings' => array_merge(self::DEFAULTS, $current, ['sound_uri' => null]),
        ]);

        return response()->json([
            'data' => $this->resolved($service->fresh()),
        ]);
    }

    /**
     * Supprime un son précédemment envoyé, s'il est hébergé sur le disque des médias.
     * Une URL externe (saisie à la main) ou un son intégré n'est jamais touché.
     */
    private function deleteStoredSound(?string $url): void
    {
        if (!$url) {
            return;
        }

        $storage = Storage::disk((string) config('filesystems.media_disk', 'public'));
        $base = $storage->url('');
        if (!str_starts_with($url, $base)) {
            return;
        }

        $path = ltrim(substr($url, strlen($base)), '/');
        if (str_starts_with($path, 'services/sounds/')) {
            $storage->delete($path);
        }
    }

    /** Les routes {service} ne passent pas par le scope établissement du middleware. */
    private function assertScoped(Request $request, Service $service): void
    {
        $scopedId = $request->attributes->get('scoped_establishment_id');
        if ($scopedId && (int) $service->establishment_id !== (int) $scopedId) {
            abort(403, 'Forbidden establishment scope');
        }
    }

    private function resolved(Service $service): array
    {
        return array_merge(self::DEFAULTS, $service->sound_settings ?? []);
    }
}
