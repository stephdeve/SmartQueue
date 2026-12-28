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
//
// onOneServer() : pendant un déploiement Render, l'ancienne et la nouvelle instance
// tournent ensemble au moins une minute, chacune avec son planificateur. Le verrou,
// pris dans le cache partagé (table cache de la base), réserve chaque passage à une
// seule des deux.
$sweep = function (string $command, string $frequency): void {
    Schedule::call(fn () => Artisan::call($command))
        ->name($command)
        ->{$frequency}()
        ->withoutOverlapping(10)
        ->onOneServer();
};

$sweep('tickets:notify-approaching', 'everyMinute');
$sweep('tickets:expire-en-route', 'everyMinute');
$sweep('tickets:expire-called', 'everyMinute');
$sweep('tickets:expire-stale', 'everyFiveMinutes');

// Cycle de vie de la file intelligente : chaque commande parcourt les services et
// distribue des jobs en file. Un ticket ne vaut que le jour où il est pris : aucun
// passage ne le reporte à un autre jour (l'ancien queue:check-overload, qui
// déplaçait les tickets en surnombre au lendemain, a été retiré). Les tickets non
// servis expirent à la fermeture (close-day), et ceux d'un jour passé, à minuit
// ou au premier passage suivant (tickets:expire-stale).
$sweep('queue:activate-deferred', 'everyMinute');
$sweep('queue:close-day', 'everyMinute');

// Notification des annonces programmées, dès que leur heure de début est passée
$sweep('announcements:send-due', 'everyMinute');

// Échéances des abonnements : rappels J-7 et J-1, puis « Paiement en retard ».
// Toutes les heures en journée (heure du Bénin) plutôt qu'une fois : si l'instance
// gratuite dormait à l'heure prévue, le passage suivant rattrape. Chaque e-mail ne
// part qu'une fois par période.
Schedule::call(fn () => Artisan::call('subscriptions:check'))
    ->name('subscriptions:check')
    ->hourly()
    ->between('8:00', '20:00')
    ->withoutOverlapping(10)
    ->onOneServer();

// Règlements FedaPay restés en attente (retour ou webhook manqué) : relus auprès
// de FedaPay. Aucun appel quand il n'y en a pas, ni sans clé FedaPay.
$sweep('payments:sync', 'everyTenMinutes');

// Signaux de vie pour le diagnostic de production (super admin → Paramètres)
Schedule::call(fn () => \Illuminate\Support\Facades\Cache::forever('heartbeat:scheduler', now()->toIso8601String()))
    ->everyMinute()
    ->name('heartbeat:scheduler')
    ->onOneServer();
Schedule::job(new \App\Jobs\QueueHeartbeat())->everyFiveMinutes()->onOneServer();

// Jobs en échec gardés 30 jours (table failed_jobs), pour ne pas remplir la base
// gratuite de Supabase
Schedule::command('queue:prune-failed', ['--hours' => 720])
    ->dailyAt('03:30')
    ->onOneServer();
