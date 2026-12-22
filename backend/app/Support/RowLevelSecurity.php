<?php

namespace App\Support;

use Illuminate\Database\ConnectionInterface;

/**
 * Row Level Security pour Supabase.
 *
 * Supabase expose automatiquement le schéma public via son API REST (PostgREST)
 * aux rôles anon et authenticated. Activer RLS sans aucune règle (policy) ferme
 * cet accès : seul le propriétaire des tables, c'est-à-dire l'utilisateur de
 * connexion de Laravel, continue de lire et d'écrire (RLS n'est pas forcée
 * pour le propriétaire). Aucune règle publique n'est donc créée ici.
 */
class RowLevelSecurity
{
    /**
     * Active RLS sur chaque table du schéma public qui ne l'a pas encore.
     *
     * @return list<string> tables nouvellement protégées
     */
    public static function enableOnAllTables(ConnectionInterface $connection): array
    {
        if ($connection->getDriverName() !== 'pgsql' || !$connection->getConfig('enable_rls')) {
            return [];
        }

        $tables = $connection->select(
            "SELECT c.relname AS name
               FROM pg_class c
               JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = 'public'
                AND c.relkind IN ('r', 'p')
                AND NOT c.relrowsecurity
                AND pg_get_userbyid(c.relowner) = current_user"
        );

        $enabled = [];
        foreach ($tables as $table) {
            $name = str_replace('"', '""', $table->name);
            $connection->statement("ALTER TABLE public.\"{$name}\" ENABLE ROW LEVEL SECURITY");
            $enabled[] = $table->name;
        }

        return $enabled;
    }
}
