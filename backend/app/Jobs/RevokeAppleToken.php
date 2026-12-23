<?php

namespace App\Jobs;

use App\Services\AppleSignInService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Révoque chez Apple l'accès d'un compte supprimé (exigence App Store pour les
 * apps qui proposent « Se connecter avec Apple »). En file pour que la
 * suppression du compte ne dépende pas de la disponibilité d'Apple ; contenu
 * chiffré dans la table jobs (le jeton est un secret).
 */
class RevokeAppleToken implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public int $tries = 5;

    /** @var int[] secondes entre deux essais */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public string $clientId, public string $refreshToken) {}

    public function handle(AppleSignInService $apple): void
    {
        if (!$apple->revoke($this->refreshToken, $this->clientId) && $apple->canCallApple()) {
            // Refus ou panne côté Apple : nouvel essai selon $backoff
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
        }
    }
}
