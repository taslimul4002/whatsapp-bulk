<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class InboxAlert extends Notification
{
    public function __construct(public int $conversationId, public string $event) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['conversation_id' => $this->conversationId, 'event' => $this->event];
    }
}
