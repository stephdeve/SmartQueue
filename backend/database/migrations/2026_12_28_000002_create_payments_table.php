<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Règlements des abonnements par FedaPay (Mobile Money, carte).
 *
 * Nouvelle table seulement : aucune donnée existante n'est touchée. RLS et
 * retrait des droits Supabase sont appliqués après chaque migration
 * (App\Support\RowLevelSecurity).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            // Un règlement reste une trace comptable : il survit à la suppression
            // de l'établissement ou de l'admin qui l'a lancé.
            $table->foreignId('establishment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 20)->default('fedapay');
            // Identifiant de la transaction chez FedaPay
            $table->string('provider_transaction_id', 64)->nullable()->unique();
            // Référence marchand envoyée à FedaPay (unique chez eux comme ici)
            $table->string('reference', 64)->unique();
            $table->string('plan', 32);
            $table->string('billing_cycle', 8); // month | year
            $table->unsignedSmallInteger('months');
            $table->unsignedInteger('amount');
            $table->string('currency', 8)->default('XOF');
            // pending | approved | declined | canceled | expired | refunded | failed
            $table->string('status', 20)->default('pending');
            $table->timestamp('paid_at')->nullable();
            // Période d'abonnement prolongée (une seule fois par règlement)
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['establishment_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
