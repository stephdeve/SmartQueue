<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connexion avec Apple :
 * - apple_id : identifiant stable de l'utilisateur chez Apple (claim sub) ;
 * - apple_token : jeton de rafraîchissement Apple et identifiant client qui l'a
 *   émis, chiffrés (cast encrypted:array). Sert à révoquer l'accès quand
 *   l'usager supprime son compte, comme l'exige l'App Store.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('apple_id')->nullable()->unique()->after('google_id');
            $table->text('apple_token')->nullable()->after('apple_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['apple_id']);
            $table->dropColumn(['apple_id', 'apple_token']);
        });
    }
};
