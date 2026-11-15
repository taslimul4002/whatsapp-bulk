<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class BroadcastAlert extends Notification
{
    public function __construct(public int $broadcastId, public int $workspaceId, public string $event, public ?int $recipientId = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['broadcast_id' => $this->broadcastId, 'workspace_id' => $this->workspaceId, 'event' => $this->event, 'recipient_id' => $this->recipientId];
    }
}
