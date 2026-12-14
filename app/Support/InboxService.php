<?php

namespace App\Support;

use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppEvent;
use App\Notifications\InboxAlert;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class InboxService
{
    public function recordIncoming(WhatsAppEvent $event): void
    {
        $item = $event->payload;
        $phone = $item['from'] ?? null;
        $timestamp = $item['timestamp'] ?? null;
        $type = $item['type'] ?? null;
        if (! is_string($phone) || ! preg_match('/^[1-9][0-9]{0,14}$/', $phone)
            || ! is_string($timestamp) || ! preg_match('/^[0-9]{1,10}$/', $timestamp)
            || (int) $timestamp < 1 || (int) $timestamp > now()->timestamp
            || ! is_string($type) || ! preg_match('/^[a-z_]{1,32}$/', $type)) {
            Log::warning('Incoming WhatsApp event could not be added to inbox.', ['event_id' => $event->id]);

            return;
        }

        $name = null;
        foreach ($event->context['contacts'] ?? [] as $contact) {
            if (($contact['wa_id'] ?? null) === $phone && is_string($contact['profile']['name'] ?? null)) {
                $name = mb_substr($contact['profile']['name'], 0, 255);
                break;
            }
        }
        $body = $type === 'text' && is_string($item['text']['body'] ?? null)
            ? $item['text']['body']
            : (is_string($item[$type]['caption'] ?? null) ? mb_substr($item[$type]['caption'], 0, 4096) : null);
        $occurredAt = Carbon::createFromTimestampUTC((int) $timestamp);
        DB::transaction(function () use ($event, $phone, $name, $body, $type, $occurredAt): void {
            $identity = [
                'business_account_id' => $event->business_account_id,
                'phone_number_id' => $event->phone_number_id,
                'customer_phone' => $phone,
            ];
            DB::table('inbox_conversations')->upsert([[
                ...$identity, 'customer_name' => $name, 'created_at' => now(), 'updated_at' => now(),
            ]], ['business_account_id', 'phone_number_id', 'customer_phone'], ['customer_phone']);
            $conversation = DB::table('inbox_conversations')->where($identity)->lockForUpdate()->first();
            if (DB::table('inbox_messages')->where('conversation_id', $conversation->id)->where('provider_id', $event->message_id)->exists()) {
                return;
            }
            $messageId = DB::table('inbox_messages')->insertGetId([
                'conversation_id' => $conversation->id, 'direction' => 'in', 'type' => $type, 'body' => $body,
                'provider_id' => $event->message_id, 'status' => 'received', 'occurred_at' => $occurredAt,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('inbox_conversations')->where('id', $conversation->id)->update([
                'last_incoming_message_id' => $messageId,
            ]);
            if ($conversation->assigned_to) {
                $assignee = User::find($conversation->assigned_to);
                if ($assignee?->hasPermission(Permissions::Inbox)) {
                    $assignee->notify(new InboxAlert((int) $conversation->id, 'message'));
                }
            }
            if (! $conversation->last_customer_at || $occurredAt->gte(Carbon::parse($conversation->last_customer_at))) {
                DB::table('inbox_conversations')->where('id', $conversation->id)->update([
                    'last_customer_at' => $occurredAt, 'customer_name' => $name ?? $conversation->customer_name,
                    'status' => 'open', 'updated_at' => now(),
                ]);
            }
        }, 3);
    }

    public function send(int $conversationId, int $userId, string $requestId, string $body): void
    {
        $this->sendMessage($conversationId, $userId, $requestId, $body, false);
    }

    public function sendAutomation(int $conversationId, string $requestId, string $body): string
    {
        return $this->sendMessage($conversationId, null, $requestId, $body, true);
    }

    private function sendMessage(int $conversationId, ?int $userId, string $requestId, string $body, bool $automation): string
    {
        $claim = DB::transaction(function () use ($conversationId, $userId, $requestId, $body, $automation): array {
            $conversation = DB::table('inbox_conversations')->where('id', $conversationId)->lockForUpdate()->first();
            abort_unless($conversation, 404);
            $existing = DB::table('inbox_messages')->where('request_id', $requestId)->first();
            if ($existing) {
                $existingUserId = $existing->user_id === null ? null : (int) $existing->user_id;
                if ((int) $existing->conversation_id !== $conversationId || $existingUserId !== $userId || $existing->body !== $body) {
                    throw ValidationException::withMessages(['body' => 'inbox.request_conflict']);
                }

                return ['status' => $existing->status];
            }
            $account = WhatsAppAccount::query()->whereKey(1)->lockForUpdate()->first();
            if (! $account || $account->business_account_id !== $conversation->business_account_id || $account->phone_number_id !== $conversation->phone_number_id) {
                if ($automation) {
                    return ['status' => 'blocked:account_changed'];
                }
                throw ValidationException::withMessages(['body' => 'inbox.account_changed']);
            }
            if (! $conversation->last_customer_at || now()->gte(Carbon::parse($conversation->last_customer_at)->addHours(24))) {
                if ($automation) {
                    return ['status' => 'blocked:window_closed'];
                }
                throw ValidationException::withMessages(['body' => 'inbox.window_closed']);
            }
            if ($automation) {
                $optOut = DB::table('contact_opt_outs')->where('phone', '+'.$conversation->customer_phone)->lockForUpdate()->first();
                if ($optOut && $optOut->opted_in_at === null) {
                    return ['status' => 'blocked:opted_out'];
                }
            }
            if (DB::table('broadcast_send_attempts')->where('phone_number_id', $account->phone_number_id)->where('created_at', '>', now()->subMinute())->count() >= 60) {
                if ($automation) {
                    return ['status' => 'blocked:rate_limited'];
                }
                throw ValidationException::withMessages(['body' => 'inbox.rate_limited']);
            }
            DB::table('broadcast_send_attempts')->insert(['phone_number_id' => $account->phone_number_id, 'created_at' => now()]);
            $id = DB::table('inbox_messages')->insertGetId([
                'conversation_id' => $conversationId, 'user_id' => $userId, 'direction' => 'out', 'type' => 'text',
                'body' => $body, 'request_id' => $requestId, 'status' => 'sending', 'occurred_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('inbox_conversations')->where('id', $conversationId)->update(['updated_at' => now()]);

            return ['id' => $id, 'account' => $account, 'phone' => $conversation->customer_phone, 'status' => 'sending'];
        }, 3);
        if ($claim['status'] !== 'sending' || ! isset($claim['id'])) {
            return $claim['status'];
        }
        $account = $claim['account'];
        try {
            $response = Http::withToken($account->access_token)->connectTimeout(5)->timeout(20)
                ->post("https://graph.facebook.com/{$account->api_version}/{$account->phone_number_id}/messages", [
                    'messaging_product' => 'whatsapp', 'to' => $claim['phone'], 'type' => 'text',
                    'text' => ['body' => $body],
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Inbox send outcome is unknown.', ['inbox_message_id' => $claim['id']]);
            DB::table('inbox_messages')->where('id', $claim['id'])->update(['status' => 'review', 'updated_at' => now()]);

            return 'review';
        }
        $providerId = $response->json('messages.0.id');
        if ($response->successful() && is_string($providerId) && $providerId !== '' && strlen($providerId) <= 255) {
            DB::table('inbox_messages')->where('id', $claim['id'])->update(['status' => 'sent', 'provider_id' => $providerId, 'updated_at' => now()]);
            $this->reconcile($account->business_account_id, $account->phone_number_id, $providerId);

            return (string) DB::table('inbox_messages')->where('id', $claim['id'])->value('status');
        } elseif ($response->status() >= 400 && $response->status() < 500 && $response->status() !== 408) {
            $reason = $this->failureReason($response->json('error'));
            Log::warning('Inbox send was rejected by Meta.', ['inbox_message_id' => $claim['id'], 'http_status' => $response->status(), 'reason' => $reason]);
            DB::table('inbox_messages')->where('id', $claim['id'])->update([
                'status' => 'failed', 'failure_reason' => $reason ?? 'HTTP '.$response->status(), 'updated_at' => now(),
            ]);

            return 'failed';
        } else {
            Log::warning('Inbox send outcome is unknown.', ['inbox_message_id' => $claim['id'], 'http_status' => $response->status()]);
            DB::table('inbox_messages')->where('id', $claim['id'])->update(['status' => 'review', 'updated_at' => now()]);

            return 'review';
        }
    }

    public function reconcile(string $businessAccountId, string $phoneNumberId, string $providerId): void
    {
        DB::transaction(function () use ($businessAccountId, $phoneNumberId, $providerId): void {
            $message = DB::table('inbox_messages')->join('inbox_conversations', 'inbox_conversations.id', '=', 'inbox_messages.conversation_id')
                ->where('inbox_conversations.business_account_id', $businessAccountId)->where('inbox_conversations.phone_number_id', $phoneNumberId)
                ->where('inbox_messages.provider_id', $providerId)->where('inbox_messages.direction', 'out')
                ->select('inbox_messages.id')->lockForUpdate()->first();
            if (! $message) {
                return;
            }
            $events = WhatsAppEvent::query()->where('business_account_id', $businessAccountId)->where('phone_number_id', $phoneNumberId)
                ->where('type', 'status')->where('message_id', $providerId)->get(['status', 'payload']);
            $statuses = $events->pluck('status')->all();
            $status = in_array('read', $statuses, true) ? 'read'
                : (in_array('delivered', $statuses, true) ? 'delivered'
                    : (in_array('failed', $statuses, true) ? 'failed' : 'sent'));
            $update = ['status' => $status, 'updated_at' => now()];
            if ($status === 'failed') {
                $failed = $events->firstWhere('status', 'failed');
                $update['failure_reason'] = $this->failureReason($failed?->payload['errors'][0] ?? null);
            }
            DB::table('inbox_messages')->where('id', $message->id)->update($update);
        }, 3);
    }

    private function failureReason(mixed $error): ?string
    {
        if (! is_array($error)) {
            return null;
        }
        $code = is_scalar($error['code'] ?? null) ? (string) $error['code'] : null;
        $text = collect([$error['message'] ?? null, $error['title'] ?? null, $error['error_data']['details'] ?? null])
            ->first(fn ($value) => is_string($value) && $value !== '');
        $reason = trim(($code !== null ? "#{$code} " : '').($text ?? ''));

        return $reason === '' ? null : mb_substr($reason, 0, 500);
    }
}
