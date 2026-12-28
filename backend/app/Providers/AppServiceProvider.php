<?php

namespace App\Providers;

use App\Events\TicketLifecycle\TicketActivated;
use App\Events\TicketLifecycle\TicketCreated;
use App\Events\TicketLifecycle\TicketDeferred;
use App\Events\TicketLifecycle\TicketExpiredAuto;
use App\Listeners\NotifyTicketLifecycle;
use App\Support\RowLevelSecurity;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use App\Mail\Transport\GmailApiTransport;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Production : migrate:fresh, refresh, reset, rollback et db:wipe sont refusés
        // (aucune commande ne peut effacer les données de la base Supabase).
        DB::prohibitDestructiveCommands($this->app->isProduction());

        // Limite générale de toutes les routes /api (bootstrap/app.php : throttleApi).
        // Large pour un usager connecté : le tableau de bord agent rafraîchit toutes les
        // 10 s et un ticket appelé interroge toutes les 5 s. Les visiteurs sont comptés
        // par IP, que des opérateurs mobiles partagent entre de nombreux clients (CGNAT).
        RateLimiter::for('api', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(300)->by('api-user:'.$request->user()->id)
                : Limit::perMinute(120)->by('api-ip:'.$request->ip());
        });

        // Prise de ticket (formulaire et scan QR) : un usager n'en prend qu'un par
        // service et par jour ; au-delà de quelques essais par minute, c'est un abus.
        RateLimiter::for('tickets', function (Request $request) {
            return Limit::perMinute(10)->by('tickets:'.($request->user()?->id ?: $request->ip()));
        });

        // Envois de fichiers (sons de service)
        RateLimiter::for('uploads', function (Request $request) {
            return Limit::perMinute(10)->by('uploads:'.($request->user()?->id ?: $request->ip()));
        });

        // Paiement d'abonnement : chaque lancement crée une transaction FedaPay
        RateLimiter::for('payments', function (Request $request) {
            return Limit::perMinute(10)->by('payments:'.($request->user()?->id ?: $request->ip()));
        });

        // Webhooks des prestataires (FedaPay) : appels de leurs serveurs, réessais compris
        RateLimiter::for('webhooks', function (Request $request) {
            return Limit::perMinute(120)->by('webhooks:'.$request->ip());
        });

        // Endpoints d'authentification publics : limite par e-mail + IP (anti force brute /
        // spam d'e-mails de réinitialisation), sans bloquer plusieurs agents derrière la même IP.
        RateLimiter::for('auth', function (Request $request) {
            $email = strtolower((string) $request->input('email', $request->input('admin_email', '')));
            return [
                Limit::perMinute(10)->by('auth:'.$email.'|'.$request->ip()),
                Limit::perMinute(60)->by('auth-ip:'.$request->ip()),
            ];
        });

        $this->app->make('Illuminate\Contracts\Debug\ExceptionHandler')->renderable(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => 'Unauthenticated'], 401);
            }
            return null;
        });

        // URL de réinitialisation du mot de passe → pointe vers le frontend React
        \Illuminate\Auth\Notifications\ResetPassword::createUrlUsing(function ($user, string $token) {
            $frontendUrl = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');
            return "{$frontendUrl}/reset-password?token={$token}&email=" . urlencode($user->email);
        });

        // Ticket lifecycle event → notification listener mapping
        Event::listen(TicketCreated::class,     [NotifyTicketLifecycle::class, 'handleCreated']);
        Event::listen(TicketDeferred::class,    [NotifyTicketLifecycle::class, 'handleDeferred']);
        Event::listen(TicketActivated::class,   [NotifyTicketLifecycle::class, 'handleActivated']);
        Event::listen(TicketExpiredAuto::class, [NotifyTicketLifecycle::class, 'handleExpired']);

        // E-mails par l'API HTTPS de Brevo : le plan gratuit de Render bloque les ports
        // SMTP (25, 465, 587). Laravel 13 lie cette fermeture au MailManager : passer
        // par app() et non $this->app.
        Mail::extend('brevo', function (array $config) {
            $client = app()->bound(HttpClientInterface::class) ? app(HttpClientInterface::class) : null;

            return (new BrevoTransportFactory(null, $client))
                ->create(new Dsn('brevo+api', 'default', (string) ($config['key'] ?? '')));
        });

        // API HTTPS de Gmail : envoi depuis le compte Gmail de l'éditeur (pas de domaine
        // à acheter). Brevo, lui, remplace un expéditeur @gmail.com par une adresse à lui.
        Mail::extend('gmail', function (array $config) {
            return new GmailApiTransport(
                app()->bound(HttpClientInterface::class) ? app(HttpClientInterface::class) : HttpClient::create(),
                (string) ($config['client_id'] ?? ''),
                (string) ($config['client_secret'] ?? ''),
                (string) ($config['refresh_token'] ?? ''),
            );
        });

        // Supabase : chaque table reste invisible de l'API REST publique. Vérifié à
        // chaque `migrate` (donc à chaque démarrage du conteneur), même sans migration
        // en attente : couvre une base restaurée depuis une sauvegarde.
        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], function () {
            RowLevelSecurity::enableOnAllTables(DB::connection());
            RowLevelSecurity::revokePublicApiPrivileges(DB::connection());
        });
    }
}
