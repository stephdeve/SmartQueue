<?php

namespace App\Jobs;

use App\Models\Announcement;
use App\Models\NotificationLog;
use App\Services\AnnouncementAudience;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Envoie la notification d'une annonce à ses destinataires : notification dans
 * l'app (cloche) pour chacun, push sur les téléphones où elles sont activées
 * (SendPushNotification fait les deux).
 *
 * Lancé à la publication si l'annonce commence tout de suite, sinon par le passage
 * planifié announcements:send-due. L'envoi est réservé en base (push_sent_at) avant
 * de partir : deux lancements ne notifient jamais deux fois.
 */
class SendAnnouncementNotifications implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $announcementId)
    {
    }

    public function handle(AnnouncementAudience $audience): void
    {
        $now = Carbon::now();

        $claimed = Announcement::query()
            ->whereKey($this->announcementId)
            ->where('push_audience', '!=', 'none')
            ->whereNull('push_sent_at')
            ->active($now)
            ->update(['push_sent_at' => $now]);

        if ($claimed === 0) {
            return;
        }

        $announcement = Announcement::query()->with('establishment:id,name')->find($this->announcementId);
        if (!$announcement) {
            return;
        }

        $userIds = $audience
            ->query($announcement->establishment_id, $announcement->service_id, $announcement->push_audience)
            ->pluck('id');

        $title = trim(($announcement->establishment?->name ?? 'SmartQ').' — '.$announcement->title);
        $data = [
            // Type lu par la liste des notifications de l'app (info / warning / success)
            'type' => in_array($announcement->type, Announcement::BLOCKING_TYPES, true) ? 'warning' : 'info',
            'category' => 'announcement',
            'announcement_id' => $announcement->id,
            'announcement_type' => $announcement->type,
            'establishment_id' => $announcement->establishment_id,
            'service_id' => $announcement->service_id,
        ];

        foreach ($userIds as $userId) {
            SendPushNotification::dispatch((int) $userId, $title, $announcement->message, $data);
        }

        $announcement->update(['push_recipients' => $userIds->count()]);

        NotificationLog::create([
            'ticket_id' => null,
            'channel' => 'push',
            'type' => 'announcement',
            'status' => 'queued',
            'payload' => [
                'title' => $title,
                'body' => $announcement->message,
                'data' => $data,
                'audience' => $announcement->push_audience,
                'recipients' => $userIds->count(),
            ],
            'sent_at' => null,
        ]);
    }
}
