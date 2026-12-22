<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Les commandes planifiées s'exécutent dans le processus schedule:run, l'une après
// l'autre, au lieu d'un processus PHP chacune : sur l'instance gratuite de Render
// (0,1 CPU), sept démarrages de Laravel par minute consommaient près de la moitié
// du CPU disponible. Fréquences et commandes inchangées. Toutes les actions sont
// idempotentes : un passage manqué est rattrapé à la minute suivante (aucun ticket
// reporté ne peut être perdu). Le verrou anti-chevauchement expire après 10 min
// si un passage est interrompu (au lieu de 24 h par défaut).
$sweep = function (string $command, string $frequency): void {
    Schedule::call(fn () => Artisan::call($command))
        ->name($command)
        ->{$frequency}()
        ->withoutOverlapping(10);
};

$sweep('tickets:notify-approaching', 'everyMinute');
$sweep('tickets:expire-en-route', 'everyMinute');
$sweep('tickets:expire-called', 'everyMinute');
$sweep('tickets:expire-stale', 'everyFiveMinutes');

// Cycle de vie de la file intelligente : chaque commande parcourt les services et
// distribue des jobs en file.
$sweep('queue:activate-deferred', 'everyMinute');
$sweep('queue:check-overload', 'everyMinute');
$sweep('queue:close-day', 'everyMinute');

// Signaux de vie pour le diagnostic de production (super admin → Paramètres)
Schedule::call(fn () => \Illuminate\Support\Facades\Cache::forever('heartbeat:scheduler', now()->toIso8601String()))
    ->everyMinute()
    ->name('heartbeat:scheduler');
Schedule::job(new \App\Jobs\QueueHeartbeat())->everyFiveMinutes();
