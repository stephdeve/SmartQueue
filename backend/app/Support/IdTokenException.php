<?php

namespace App\Support;

use RuntimeException;

/**
 * ID token refusé par IdTokenVerifier. Le motif technique sert aux journaux ;
 * le message renvoyé à l'usager reste générique.
 */
class IdTokenException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $serverSide = false)
    {
        parent::__construct($message);
    }

    /** Aucun identifiant client configuré : la connexion n'est pas proposée. */
    public static function notConfigured(): self
    {
        return new self('identifiants clients non configurés', serverSide: true);
    }

    /** Clés publiques du fournisseur injoignables. */
    public static function keysUnavailable(): self
    {
        return new self('clés publiques du fournisseur indisponibles', serverSide: true);
    }

    public static function wrongAudience(): self
    {
        return new self('audience étrangère à l\'application');
    }

    public static function invalid(string $reason): self
    {
        return new self('token invalide : '.$reason);
    }
}
