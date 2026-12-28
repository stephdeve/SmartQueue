<?php

namespace App\Console\Commands;

use App\Jobs\SendAnnouncementNotifications;
use App\Models\Announcement;
use Illuminate\Console\Command;

/**
 * Passage planifié : envoie la notification des annonces programmées dont l'heure
 * de début est arrivée. Si le service dormait (offre gratuite de Render), l'envoi
 * part au premier passage après le réveil, tant que l'annonce est encore active.
 */
class AnnouncementsSendDue extends Command
{
    protected $signature = 'announcements:send-due';
    protected $description = 'Send the notifications of scheduled announcements that have started';

    public function handle(): int
    {
        $ids = Announcement::query()
            ->where('push_audience', '!=', 'none')
            ->whereNull('push_sent_at')
            ->active()
            ->pluck('id');

        foreach ($ids as $id) {
            SendAnnouncementNotifications::dispatch((int) $id);
        }

        $this->info("Annonces à notifier : {$ids->count()}");

        return self::SUCCESS;
    }
}
