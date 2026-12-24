<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * E-mail « mot de passe oublié », envoyé par le worker de la file et non pendant la
 * requête HTTP : l'API Gmail (jeton d'accès puis envoi) ne ralentit plus la réponse,
 * qui ne trahit donc plus par sa durée si l'adresse a un compte. Un refus passager de
 * Gmail (limite d'envoi, panne) est retenté. Même contenu et même lien que
 * ResetPassword (AppServiceProvider : createUrlUsing).
 */
class ResetPasswordQueued extends ResetPassword implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> secondes avant chaque nouvel essai */
    public array $backoff = [60, 300];
}
