<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Twilio\Rest\Client as TwilioClient;
use Illuminate\Support\Facades\Log;
use App\Models\NotificationLog;

class SendSmsNotification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $phone, public string $message, public array $meta = []) {}

    /**
     * SMS utilisables : activés (SMS_ENABLED=true) et Twilio configuré.
     */
    public static function available(): bool
    {
        return (bool) config('services.sms.enabled')
            && filled(config('services.twilio.sid'))
            && filled(config('services.twilio.token'))
            && filled(config('services.twilio.from'));
    }

    /**
     * Met le SMS en file s'ils sont disponibles. Renvoie false sinon : l'appelant
     * se rabat alors sur le push (qui enregistre aussi la notification in-app).
     */
    public static function dispatchIfAvailable(string $phone, string $message, array $meta = []): bool
    {
        if (!self::available()) {
            return false;
        }

        dispatch(new self($phone, $message, $meta));

        return true;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // SMS coupés entre la mise en file et l'exécution : rien n'est envoyé ni
        // journalisé (pas de numéro de téléphone conservé pour rien).
        if (!self::available()) {
            Log::info('[SMS] désactivés : envoi ignoré', ['type' => $this->meta['type'] ?? 'generic']);
            return;
        }

        $sid = config('services.twilio.sid');
        $token = config('services.twilio.token');
        $from = config('services.twilio.from');

        try {
            $client = new TwilioClient($sid, $token);
            $client->messages->create($this->phone, [
                'from' => $from,
                'body' => $this->message,
            ]);
            NotificationLog::create([
                'ticket_id' => $this->meta['ticket_id'] ?? null,
                'channel' => 'sms',
                'type' => $this->meta['type'] ?? 'generic',
                'status' => 'sent',
                'payload' => ['to' => $this->phone, 'message' => $this->message],
                'sent_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Twilio SMS error: '.$e->getMessage());
            NotificationLog::create([
                'ticket_id' => $this->meta['ticket_id'] ?? null,
                'channel' => 'sms',
                'type' => $this->meta['type'] ?? 'generic',
                'status' => 'failed',
                'payload' => ['to' => $this->phone, 'message' => $this->message],
                'sent_at' => null,
            ]);
        }
    }
}
