<?php

namespace App\Services;

use App\Models\Service;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class QrCodeService
{
    /**
     * Schéma des QR codes générés. Les codes déjà imprimés en vqs:// (ancien nom)
     * restent lus par parseQrContent : leur token n'a pas changé.
     */
    public const SCHEME = 'smartq';

    /** Contenu encodé dans le QR code d'un service. */
    public static function contentFor(string $token): string
    {
        return self::SCHEME."://service/{$token}";
    }

    /**
     * Image SVG du QR code, en data URI (aucun fichier stocké).
     */
    public function renderDataUrl(string $qrContent): string
    {
        // SVG : ne nécessite pas imagick et s'affiche dans tous les navigateurs
        $qrImage = QrCode::format('svg')
            ->size(512)
            ->margin(2)
            ->errorCorrection('H') // Haute tolérance aux erreurs
            ->generate($qrContent);

        return 'data:image/svg+xml;base64,'.base64_encode((string) $qrImage);
    }

    /**
     * Génère un QR code permanent pour un service.
     * Le QR code encode l'URL: smartq://service/{service_uuid}
     * 
     * @param Service $service
     * @return array{token: string, url: string, generated_at: \Illuminate\Support\Carbon}
     */
    public function generateForService(Service $service): array
    {
        // Générer un nouveau token UUID (invalide l'ancien si existe)
        $token = (string) Str::uuid();
        
        // Construire l'URL du QR code: smartq://service/{uuid}
        $qrContent = self::contentFor($token);

        // Data URI : pas de fichier à stocker
        $dataUrl = $this->renderDataUrl($qrContent);
        
        $generatedAt = now();
        
        // Mettre à jour le service (stocker le data URL)
        $service->update([
            'qr_code_token' => $token,
            'qr_code_url' => $dataUrl,
            'qr_generated_at' => $generatedAt,
        ]);
        
        return [
            'token' => $token,
            'url' => $dataUrl,
            'generated_at' => $generatedAt,
            'content' => $qrContent,
        ];
    }
    
    /**
     * Récupère les informations du QR code d'un service.
     * 
     * @param Service $service
     * @return array|null
     */
    public function getServiceQrInfo(Service $service): ?array
    {
        if (!$service->qr_code_token) {
            return null;
        }
        
        return [
            'token' => $service->qr_code_token,
            'url' => $service->qr_code_url,
            'generated_at' => $service->qr_generated_at,
            'content' => self::contentFor($service->qr_code_token),
            'service_name' => $service->name,
            'establishment_name' => $service->establishment?->name,
        ];
    }
    
    /**
     * Extrait le token du service d'un QR code.
     * Formats lus : smartq://service/{uuid}, vqs://service/{uuid} (codes imprimés
     * avant le changement de nom) et https://{hôte}/s/{uuid}.
     *
     * @param string $qrContent
     * @return string|null UUID du service
     */
    public function parseQrContent(string $qrContent): ?string
    {
        $qrContent = trim($qrContent);

        if (preg_match('/^(?:smartq|vqs):\/\/service\/([a-f0-9-]{36})$/i', $qrContent, $matches)) {
            return $matches[1];
        }

        // Format web : https://{hôte}/s/{uuid}
        if (preg_match('/^https?:\/\/[^\/]+\/s\/([a-f0-9-]{36})$/i', $qrContent, $matches)) {
            return $matches[1];
        }
        
        return null;
    }
    
    /**
     * Trouve un service par son token QR.
     * 
     * @param string $token
     * @return Service|null
     */
    public function findServiceByToken(string $token): ?Service
    {
        return Service::where('qr_code_token', $token)->first();
    }
    
    /**
     * Génère un PDF prêt à imprimer avec le QR code.
     * 
     * @param Service $service
     * @return string PDF content
     */
    public function generatePrintablePdf(Service $service): string
    {
        if (!$service->qr_code_url) {
            throw new \Exception('QR code non généré pour ce service');
        }
        
        // Pour l'instant, retourner l'image PNG
        // TODO: Implémenter avec une lib PDF (dompdf, tcpdf, etc.)
        $path = str_replace(Storage::disk('public')->url(''), '', $service->qr_code_url);
        return Storage::disk('public')->get($path);
    }
}
