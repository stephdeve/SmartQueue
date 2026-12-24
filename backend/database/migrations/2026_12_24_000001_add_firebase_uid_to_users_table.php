<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connexion Google par Firebase Authentication : firebase_uid est l'identifiant
 * stable de l'usager dans le projet Firebase (claim sub de l'ID token Firebase).
 * Sert à retrouver le compte et à supprimer le compte Firebase quand l'usager
 * supprime son compte SmartQ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('firebase_uid')->nullable()->unique()->after('apple_token');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['firebase_uid']);
            $table->dropColumn('firebase_uid');
        });
    }
};
