<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Migrations lancées au démarrage du conteneur (docker/start.sh), une instance à la fois.
 *
 * Pendant un déploiement Render, l'ancienne et la nouvelle instance tournent en même
 * temps, et une relance peut démarrer une instance pendant qu'une autre migre. Sous
 * PostgreSQL, un verrou consultatif garantit qu'un seul `migrate` s'exécute : les
 * autres attendent qu'il finisse, puis ne trouvent plus rien à faire. Le verrou est
 * lié à la session PostgreSQL (le pooler Supabase en mode session la conserve) : il
 * est libéré même si le processus meurt.
 *
 * Seulement `migrate --force` : jamais fresh, refresh, reset, rollback ni wipe
 * (interdits en production, voir AppServiceProvider).
 */
class MigrateWithLock extends Command
{
    protected $signature = 'smartq:migrate
                            {--wait=300 : Attente maximale du verrou, en secondes}';

    protected $description = 'Migrations de production (migrate --force) sous verrou PostgreSQL';

    /** Clé du verrou consultatif, propre aux migrations de SmartQ. */
    public const LOCK_KEY = 7231947120;

    public function handle(): int
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return $this->call('migrate', ['--force' => true]);
        }

        $deadline = time() + max(1, (int) $this->option('wait'));
        while (! $connection->selectOne('SELECT pg_try_advisory_lock(?) AS locked', [self::LOCK_KEY])->locked) {
            if (time() >= $deadline) {
                $this->error('Verrou des migrations non obtenu : une autre instance migre encore.');

                return self::FAILURE;
            }
            $this->line('Migrations en cours sur une autre instance : attente…');
            sleep(3);
        }

        try {
            return $this->call('migrate', ['--force' => true]);
        } finally {
            $connection->selectOne('SELECT pg_advisory_unlock(?)', [self::LOCK_KEY]);
        }
    }
}
