<?php

namespace App\Console\Commands;

use App\Models\WhatsAppEvent;
use App\Support\ContactOptOutService;
use App\Support\InboxService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('inbox:backfill')]
#[Description('Import previously recorded incoming WhatsApp events into the shared inbox')]
class BackfillInbox extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(InboxService $service, ContactOptOutService $optOuts): int
    {
        WhatsAppEvent::query()->where('type', 'message')->chunkById(500, function ($events) use ($service, $optOuts): void {
            foreach ($events as $event) {
                $optOuts->applyIncoming($event->payload);
                $service->recordIncoming($event);
            }
        });
        $this->info('Inbox backfill completed.');

        return self::SUCCESS;
    }
}
