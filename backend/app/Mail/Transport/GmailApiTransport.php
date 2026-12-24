<?php

namespace App\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Envoi par l'API Gmail (HTTPS, port 443), depuis le compte Gmail de l'éditeur.
 *
 * Le plan gratuit de Render bloque le SMTP. Par l'API, le message part des serveurs
 * de Google, signé pour gmail.com : il arrive en boîte de réception, et le relais
 * d'Apple (adresses @privaterelay.appleid.com) l'accepte une fois l'adresse Gmail
 * déclarée chez Apple. Accès : un client OAuth (ID + secret) et un jeton
 * d'actualisation accordé une fois pour le scope gmail.send (docs/MISE-EN-PRODUCTION.md).
 */
final class GmailApiTransport extends AbstractTransport
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SEND_URL = 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send';

    private ?string $accessToken = null;

    private int $accessTokenExpiresAt = 0;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $clientSecret,
        #[\SensitiveParameter] private readonly string $refreshToken,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'gmail+api://gmail.googleapis.com';
    }

    protected function doSend(SentMessage $message): void
    {
        $raw = $message->toString();

        // Symfony retire l'en-tête Bcc du message envoyé (les destinataires restent
        // dans l'enveloppe). L'API Gmail lit les destinataires dans les en-têtes : on
        // le remet, Gmail le retire à son tour avant la remise.
        $original = $message->getOriginalMessage();
        if ($original instanceof Email && $original->getBcc() !== []) {
            $bcc = array_map(fn (Address $address) => $address->getEncodedAddress(), $original->getBcc());
            $raw = 'Bcc: '.implode(', ', $bcc)."\r\n".$raw;
        }

        try {
            $response = $this->client->request('POST', self::SEND_URL, [
                // Délais bornés : un envoi ne bloque jamais le worker plus de 30 s
                'timeout' => 15,
                'max_duration' => 30,
                'auth_bearer' => $this->accessToken(),
                'json' => ['raw' => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=')],
            ]);
            $status = $response->getStatusCode();
            $body = $response->toArray(false);
        } catch (HttpClientException $e) {
            throw new TransportException('Gmail : envoi impossible ('.$e->getMessage().').', 0, $e);
        }

        if ($status !== 200) {
            // Jeton révoqué entre-temps : le prochain envoi en redemandera un.
            if ($status === 401) {
                $this->accessToken = null;
            }

            throw new TransportException(sprintf(
                'Gmail : envoi refusé (HTTP %d : %s).',
                $status,
                $body['error']['message'] ?? 'réponse inattendue',
            ));
        }

        if (isset($body['id'])) {
            $message->setMessageId((string) $body['id']);
        }
    }

    /**
     * Jeton d'accès (valable une heure), obtenu avec le jeton d'actualisation et
     * gardé tant qu'il reste valable : un worker de file d'attente envoie plusieurs
     * e-mails avec le même.
     */
    private function accessToken(): string
    {
        if ($this->accessToken !== null && time() < $this->accessTokenExpiresAt) {
            return $this->accessToken;
        }

        if ($this->clientId === '' || $this->clientSecret === '' || $this->refreshToken === '') {
            throw new TransportException('Gmail : GMAIL_CLIENT_ID, GMAIL_CLIENT_SECRET et GMAIL_REFRESH_TOKEN sont requis.');
        }

        try {
            $response = $this->client->request('POST', self::TOKEN_URL, [
                'timeout' => 15,
                'max_duration' => 30,
                'body' => [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'refresh_token' => $this->refreshToken,
                    'grant_type' => 'refresh_token',
                ],
            ]);
            $status = $response->getStatusCode();
            $body = $response->toArray(false);
        } catch (HttpClientException $e) {
            throw new TransportException('Gmail : jeton d\'accès impossible à obtenir ('.$e->getMessage().').', 0, $e);
        }

        if ($status !== 200 || ! isset($body['access_token'])) {
            // invalid_grant : jeton d'actualisation révoqué ou expiré (accès retiré,
            // mot de passe Google changé, écran de consentement resté en « Test »).
            // invalid_client : identifiant ou secret du client OAuth erroné.
            $error = (string) ($body['error'] ?? 'HTTP '.$status);
            throw new TransportException(sprintf(
                'Gmail : jeton d\'actualisation refusé (%s). %s',
                $error,
                $error === 'invalid_client'
                    ? 'Vérifiez GMAIL_CLIENT_ID et GMAIL_CLIENT_SECRET.'
                    : 'Générez-en un nouveau (GMAIL_REFRESH_TOKEN).',
            ));
        }

        $this->accessToken = (string) $body['access_token'];
        // Marge d'une minute avant l'expiration annoncée.
        $this->accessTokenExpiresAt = time() + max(0, (int) ($body['expires_in'] ?? 3600) - 60);

        return $this->accessToken;
    }
}
