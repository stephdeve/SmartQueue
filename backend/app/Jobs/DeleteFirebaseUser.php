<?php

namespace App\Jobs;

use App\Services\FirebaseAuthService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Supprime le compte Firebase Authentication d'un usager qui a supprimé son
 * compte SmartQ : Firebase garde sinon son nom, son e-mail et sa photo. En file
 * pour que la suppression du compte ne dépende pas de la disponibilité de Google.
 */
class DeleteFirebaseUser implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var int[] secondes entre deux essais */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public string $firebaseUid) {}

    public function handle(FirebaseAuthService $firebase): void
    {
        if (!$firebase->deleteUser($this->firebaseUid) && $firebase->canDeleteUsers()) {
            // Refus ou panne côté Google : nouvel essai selon $backoff
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
        }
    }
}
