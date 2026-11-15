<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\BroadcastAlert;
use Illuminate\Support\Facades\DB;

class BroadcastActivity
{
    public function created(int $broadcastId, int $actorId): void
    {
        DB::table('broadcast_activities')->insert([
            'broadcast_id' => $broadcastId, 'actor_id' => $actorId, 'event' => 'created', 'created_at' => now(),
        ]);
    }

    public function changed(object $recipient, string $status, ?int $actorId = null): void
    {
        if ($recipient->status === $status) {
            return;
        }
        DB::table('broadcast_activities')->insert([
            'broadcast_id' => $recipient->broadcast_id, 'recipient_id' => $recipient->id,
            'actor_id' => $actorId, 'event' => 'status_changed',
            'from_status' => $recipient->status, 'to_status' => $status, 'created_at' => now(),
        ]);
        if ($status === 'failed') {
            $this->notify((int) $recipient->broadcast_id, 'failed', (int) $recipient->id);
        }
    }

    private function notify(int $broadcastId, string $event, ?int $recipientId = null): void
    {
        $workspaceId = DB::table('broadcasts')->where('id', $broadcastId)->value('workspace_id');
        User::query()->where('type', 'admin')->each(
            fn (User $admin) => $admin->notify(new BroadcastAlert($broadcastId, (int) $workspaceId, $event, $recipientId))
        );
    }

    public function notifyCompleted(int $broadcastId): void
    {
        DB::transaction(function () use ($broadcastId): void {
            $broadcast = DB::table('broadcasts')->where('id', $broadcastId)->lockForUpdate()->first();
            if (! $broadcast || $broadcast->completion_notified_at !== null
                || ! DB::table('broadcast_recipients')->where('broadcast_id', $broadcastId)->exists()
                || DB::table('broadcast_recipients')->where('broadcast_id', $broadcastId)->whereNotIn('status', ['sent', 'delivered', 'read', 'failed'])->exists()) {
                return;
            }
            $this->notify($broadcastId, 'completed');
            DB::table('broadcasts')->where('id', $broadcastId)->update(['completion_notified_at' => now()]);
        }, 3);
    }
}
