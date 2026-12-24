<?php

namespace Tests\Feature;

use App\Console\Commands\MigrateWithLock;
use App\Models\User;
use App\Notifications\ResetPasswordQueued;
use App\Providers\AppServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Garde-fous du déploiement sur Render (un conteneur, instances qui se chevauchent
 * pendant un déploiement, base Supabase).
 */
class DeploymentSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_container_migrations_run_with_force(): void
    {
        $this->artisan('smartq:migrate')->assertSuccessful();
    }

    public function test_migrations_wait_for_another_instance_then_give_up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Verrou consultatif : PostgreSQL uniquement.');
        }

        // Une autre instance (autre session PostgreSQL) migre en ce moment
        config(['database.connections.other_instance' => config('database.connections.pgsql')]);
        $other = DB::connection('other_instance');
        $this->assertTrue((bool) $other->selectOne('SELECT pg_try_advisory_lock(?) AS locked', [MigrateWithLock::LOCK_KEY])->locked);

        try {
            $this->artisan('smartq:migrate', ['--wait' => 1])
                ->expectsOutputToContain('Verrou des migrations non obtenu')
                ->assertFailed();
        } finally {
            $other->selectOne('SELECT pg_advisory_unlock(?)', [MigrateWithLock::LOCK_KEY]);
            DB::purge('other_instance');
        }

        // Verrou libéré : les migrations passent, et le verrou est rendu ensuite
        $this->artisan('smartq:migrate', ['--wait' => 1])->assertSuccessful();
        $this->assertSame(0, (int) DB::selectOne(
            "SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND granted"
        )->n);
    }

    public function test_destructive_database_commands_are_refused_in_production(): void
    {
        $this->app['env'] = 'production';
        (new AppServiceProvider($this->app))->boot();

        try {
            foreach (['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe'] as $command) {
                $this->artisan($command, ['--force' => true])->assertFailed();
            }
        } finally {
            DB::prohibitDestructiveCommands(false);
            $this->app['env'] = 'testing';
        }

        $this->assertNotNull(User::factory()->create()->fresh(), 'La base doit être intacte');
    }

    public function test_supabase_public_api_roles_lose_their_default_privileges(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Rôles Supabase : PostgreSQL uniquement.');
        }

        // Comme dans un projet Supabase : anon et authenticated, avec les droits que
        // Supabase leur donne par défaut sur les tables du schéma public
        foreach (['anon', 'authenticated'] as $role) {
            if (! DB::selectOne('SELECT 1 AS found FROM pg_roles WHERE rolname = ?', [$role])) {
                DB::statement("CREATE ROLE \"{$role}\" NOLOGIN");
            }
            DB::statement("GRANT ALL ON ALL TABLES IN SCHEMA public TO \"{$role}\"");
            DB::statement("GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO \"{$role}\"");
        }
        $this->assertTrue($this->hasPrivilege('anon', 'users', 'TRUNCATE'));

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        foreach (['anon', 'authenticated'] as $role) {
            foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
                $this->assertFalse($this->hasPrivilege($role, 'users', $privilege), "{$role} garde {$privilege} sur users");
            }
            $this->assertFalse((bool) DB::selectOne(
                "SELECT has_sequence_privilege(?, 'public.users_id_seq', 'USAGE') AS allowed",
                [$role]
            )->allowed);
        }

        // Laravel, propriétaire des tables, lit et écrit toujours
        $this->assertNotNull(User::factory()->create()->fresh());
    }

    public function test_every_scheduled_task_runs_on_a_single_instance(): void
    {
        $events = $this->app->make(Schedule::class)->events();
        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $this->assertTrue($event->onOneServer, ($event->description ?: $event->command).' : onOneServer() manquant');
        }
    }

    public function test_queue_worker_timeout_stays_below_retry_after(): void
    {
        $supervisor = file_get_contents(base_path('docker/supervisord.conf'));
        $this->assertMatchesRegularExpression('/queue:work database .*--timeout=(\d+)/', $supervisor);
        preg_match('/queue:work database .*--timeout=(\d+)/', $supervisor, $match);

        // Sinon un job encore en cours serait repris par un autre worker (double envoi)
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), (int) $match[1]);
    }

    public function test_php_programs_count_slow_crashes_as_failed_starts(): void
    {
        // À 0,1 CPU, artisan met plusieurs secondes à démarrer : avec un startsecs
        // trop court, un programme qui échoue à chaque démarrage serait relancé sans
        // fin au lieu de passer en FATAL (et d'arrêter le conteneur).
        $supervisor = parse_ini_file(base_path('docker/supervisord.conf'), true, INI_SCANNER_RAW);

        foreach (['queue', 'scheduler', 'reverb'] as $program) {
            $this->assertGreaterThanOrEqual(15, (int) $supervisor["program:$program"]['startsecs'], $program);
        }
    }

    public function test_every_program_stops_before_render_kills_the_container(): void
    {
        // Plan gratuit : Render envoie SIGKILL 30 s après SIGTERM, et son validateur
        // refuse maxShutdownDelaySeconds. supervisord doit avoir tout arrêté avant.
        $supervisor = parse_ini_file(base_path('docker/supervisord.conf'), true, INI_SCANNER_RAW);

        foreach (['web', 'queue', 'scheduler', 'reverb'] as $program) {
            $this->assertLessThan(30, (int) $supervisor["program:$program"]['stopwaitsecs'], $program);
        }

        $blueprint = (string) @file_get_contents(base_path('../render.yaml'));
        if ($blueprint !== '' && str_contains($blueprint, 'plan: free')) {
            $this->assertStringNotContainsString('maxShutdownDelaySeconds:', $blueprint);
        }
    }

    public function test_password_reset_email_goes_through_the_queue(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'awa@example.com']);

        $this->postJson('/api/auth/forgot', ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, ResetPasswordQueued::class);
        $this->assertInstanceOf(ShouldQueue::class, new ResetPasswordQueued('token'));
    }

    public function test_s3_disks_only_send_checksums_when_required(): void
    {
        config([
            'filesystems.disks.s3' => array_merge(config('filesystems.disks.s3'), [
                'key' => 'test', 'secret' => 'test', 'region' => 'eu-central-1',
                'bucket' => 'smartq-public', 'endpoint' => 'https://ref.storage.supabase.co/storage/v1/s3',
            ]),
        ]);

        $client = Storage::disk('s3')->getClient();
        $this->assertSame('when_required', $client->getConfig('request_checksum_calculation'));
        $this->assertSame('when_required', $client->getConfig('response_checksum_validation'));
    }

    private function hasPrivilege(string $role, string $table, string $privilege): bool
    {
        return (bool) DB::selectOne(
            'SELECT has_table_privilege(?, ?, ?) AS allowed',
            [$role, 'public.'.$table, $privilege]
        )->allowed;
    }
}
