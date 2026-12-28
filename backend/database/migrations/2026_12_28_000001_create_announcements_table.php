<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Annonces des établissements à leurs clients (panne, fermeture, demande…).
 *
 * Nouvelle table seulement : aucune donnée existante n'est touchée. RLS et
 * retrait des droits Supabase sont appliqués après chaque migration
 * (App\Support\RowLevelSecurity).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('establishment_id')->constrained()->cascadeOnDelete();
            // Vide : l'annonce concerne tout l'établissement
            $table->foreignId('service_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 20); // info | disruption | closure | request
            $table->string('title', 120);
            $table->text('message');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            // Prise de ticket (app et QR) refusée tant que l'annonce est active
            $table->boolean('blocks_tickets')->default(false);
            $table->string('push_audience', 10)->default('none'); // none | today | all
            $table->timestamp('push_sent_at')->nullable();
            $table->unsignedInteger('push_recipients')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Fin anticipée (bouton « Terminer »)
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['establishment_id', 'ends_at']);
            $table->index(['service_id', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
