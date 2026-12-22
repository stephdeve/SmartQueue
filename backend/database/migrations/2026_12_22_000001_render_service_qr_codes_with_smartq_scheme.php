<?php

use App\Services\QrCodeService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Redessine l'image des QR codes existants avec le schéma smartq:// (SmartQ).
 *
 * Les tokens ne changent pas : les QR codes déjà imprimés en vqs:// restent
 * valides (QrCodeService::parseQrContent lit les deux schémas). Seule l'image
 * stockée en data URI dans services.qr_code_url est régénérée. Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        $qr = app(QrCodeService::class);

        DB::table('services')
            ->whereNotNull('qr_code_token')
            ->orderBy('id')
            ->select(['id', 'qr_code_token'])
            ->chunkById(100, function ($services) use ($qr) {
                foreach ($services as $service) {
                    DB::table('services')
                        ->where('id', $service->id)
                        ->update([
                            'qr_code_url' => $qr->renderDataUrl(QrCodeService::contentFor($service->qr_code_token)),
                        ]);
                }
            });
    }

    public function down(): void
    {
        // Rien à défaire : les anciens codes vqs:// restent lus avec le même token.
    }
};
