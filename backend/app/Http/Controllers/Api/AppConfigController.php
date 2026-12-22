<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendSmsNotification;
use Illuminate\Http\JsonResponse;

/**
 * Fonctions disponibles sur ce serveur, lues par l'app et le site au démarrage
 * pour masquer ce qui n'est pas proposé (par exemple l'option SMS).
 * Route publique : ne renvoie aucun secret ni donnée personnelle.
 */
class AppConfigController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()
            ->json([
                'sms_available' => SendSmsNotification::available(),
            ])
            ->header('Cache-Control', 'public, max-age=300');
    }
}
