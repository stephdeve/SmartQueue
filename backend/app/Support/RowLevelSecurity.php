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

    /**
     * Retire aux rôles de l'API publique de Supabase (anon et authenticated : clé
     * « anon » publique et sessions Supabase Auth) les droits que Supabase leur
     * accorde par défaut sur les tables et séquences du schéma public.
     *
     * RLS sans règle les empêche déjà de lire ou d'écrire une ligne, mais pas tout :
     * TRUNCATE, par exemple, n'est pas soumis à RLS. Sans droits, ces rôles ne peuvent
     * plus rien tenter. Laravel se connecte en propriétaire des tables : il n'est pas
     * concerné. Aucune donnée n'est modifiée. Sans ces rôles (PostgreSQL hors
     * Supabase, tests), rien n'est fait.
     *
     * @return list<string> rôles dont les droits ont été retirés
     */
    public static function revokePublicApiPrivileges(ConnectionInterface $connection): array
    {
        if ($connection->getDriverName() !== 'pgsql' || !$connection->getConfig('enable_rls')) {
            return [];
        }

        $roles = array_map(
            fn ($row) => $row->rolname,
            $connection->select("SELECT rolname FROM pg_roles WHERE rolname IN ('anon', 'authenticated') ORDER BY rolname")
        );
        if ($roles === []) {
            return [];
        }

        $grantees = implode(', ', array_map(fn (string $role) => '"'.$role.'"', $roles));
        $connection->statement("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$grantees}");
        $connection->statement("REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$grantees}");

        return $roles;
    }
}
