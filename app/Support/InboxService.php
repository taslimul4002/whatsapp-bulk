<?php

namespace App\Support;

use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppEvent;
use App\Models\WhatsAppTemplate;
use App\Notifications\InboxAlert;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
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

    public function sendAttachment(int $conversationId, int $userId, string $requestId, string $body, UploadedFile $file): void
    {
        $this->sendMessage($conversationId, $userId, $requestId, $body, false, 'media', null, $file);
    }

    /** @param array{template_id: int, values: array<string, list<string>>} $template */
    public function sendTemplate(int $conversationId, int $userId, string $requestId, array $template, ?UploadedFile $file): void
    {
        $this->sendMessage($conversationId, $userId, $requestId, '', false, 'template', $template, $file);
    }

    /** @param array{template_id: int, values: array<string, list<string>>}|null $template */
    private function sendMessage(int $conversationId, ?int $userId, string $requestId, string $body, bool $automation, string $kind = 'text', ?array $template = null, ?UploadedFile $file = null): string
    {
        $media = $file ? $this->validateMedia($file) : null;
        $hash = $kind === 'text' ? null : hash('sha256', json_encode([
            $kind, $body, $template, $media['mime'] ?? null, $media['name'] ?? null,
            $file ? hash_file('sha256', $file->getRealPath()) : null,
        ], JSON_THROW_ON_ERROR));
        $claim = DB::transaction(function () use ($conversationId, $userId, $requestId, $body, $automation, $kind, $template, $media, $hash): array {
            $conversation = DB::table('inbox_conversations')->where('id', $conversationId)->lockForUpdate()->first();
            abort_unless($conversation, 404);
            $existing = DB::table('inbox_messages')->where('request_id', $requestId)->first();
            if ($existing) {
                $existingUserId = $existing->user_id === null ? null : (int) $existing->user_id;
                if ((int) $existing->conversation_id !== $conversationId || $existingUserId !== $userId
                    || ($kind === 'text' ? $existing->type !== 'text' || $existing->body !== $body : $existing->request_hash !== $hash)) {
                    throw ValidationException::withMessages([$kind === 'template' ? 'template_id' : 'body' => 'inbox.request_conflict']);
                }

                return ['status' => $existing->status];
            }
            $account = WhatsAppAccount::query()->whereKey(1)->lockForUpdate()->first();
            if (! $account || $account->business_account_id !== $conversation->business_account_id || $account->phone_number_id !== $conversation->phone_number_id) {
                if ($automation) {
                    return ['status' => 'blocked:account_changed'];
                }
                throw ValidationException::withMessages([$kind === 'template' ? 'template_id' : 'body' => 'inbox.account_changed']);
            }
            if ($kind !== 'template' && (! $conversation->last_customer_at || now()->gte(Carbon::parse($conversation->last_customer_at)->addHours(24)))) {
                if ($automation) {
                    return ['status' => 'blocked:window_closed'];
                }
                throw ValidationException::withMessages(['body' => 'inbox.window_closed_templates']);
            }
            if ($automation) {
                $optOut = DB::table('contact_opt_outs')->where('phone', '+'.$conversation->customer_phone)->lockForUpdate()->first();
                if ($optOut && $optOut->opted_in_at === null) {
                    return ['status' => 'blocked:opted_out'];
                }
            }
            $payload = null;
            $messageType = $kind === 'media' ? $media['type'] : $kind;
            $messageBody = $body;
            if ($kind === 'template') {
                $selected = WhatsAppTemplate::query()->whereKey($template['template_id'])->where('status', 'APPROVED')
                    ->where('business_account_id', $account->business_account_id)->lockForUpdate()->first();
                if (! $selected) {
                    throw ValidationException::withMessages(['template_id' => 'inbox.template_unavailable']);
                }
                $optOut = DB::table('contact_opt_outs')->where('phone', '+'.$conversation->customer_phone)->lockForUpdate()->first();
                if ($optOut && $optOut->opted_in_at === null) {
                    throw ValidationException::withMessages(['template_id' => 'inbox.contact_opted_out']);
                }
                $rendered = app(InboxTemplateRenderer::class)->render($selected, $template['values']);
                if (($rendered['media_type'] ?? null) !== ($media['type'] ?? null)) {
                    throw ValidationException::withMessages(['file' => 'inbox.template_media_required']);
                }
                $messageBody = $rendered['body'];
                $payload = [
                    'name' => $selected->name, 'language' => ['code' => $selected->language],
                    'components' => $rendered['components'],
                ];
            }
            if (DB::table('broadcast_send_attempts')->where('phone_number_id', $account->phone_number_id)->where('created_at', '>', now()->subMinute())->count() >= 60) {
                if ($automation) {
                    return ['status' => 'blocked:rate_limited'];
                }
                throw ValidationException::withMessages([$kind === 'template' ? 'template_id' : 'body' => 'inbox.rate_limited']);
            }
            DB::table('broadcast_send_attempts')->insert(['phone_number_id' => $account->phone_number_id, 'created_at' => now()]);
            $id = DB::table('inbox_messages')->insertGetId([
                'conversation_id' => $conversationId, 'user_id' => $userId, 'direction' => 'out', 'type' => $messageType,
                'body' => $messageBody, 'request_id' => $requestId, 'request_hash' => $hash,
                'media_name' => $media['name'] ?? null, 'media_mime' => $media['mime'] ?? null,
                'status' => 'sending', 'occurred_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('inbox_conversations')->where('id', $conversationId)->update(['updated_at' => now()]);

            return ['id' => $id, 'account' => $account, 'phone' => $conversation->customer_phone, 'status' => 'sending',
                'payload' => $payload, 'body' => $messageBody];
        }, 3);
        if ($claim['status'] !== 'sending' || ! isset($claim['id'])) {
            return $claim['status'];
        }
        $account = $claim['account'];
        $mediaId = null;
        if ($file && $media) {
            $path = $file->store('inbox-media', 'local');
            if ($path === false) {
                Log::error('Inbox attachment could not be stored.', ['inbox_message_id' => $claim['id']]);
                DB::table('inbox_messages')->where('id', $claim['id'])->update(['status' => 'failed', 'failure_reason' => 'inbox.upload_failed', 'updated_at' => now()]);

                return 'failed';
            }
            DB::table('inbox_messages')->where('id', $claim['id'])->update(['media_path' => $path, 'updated_at' => now()]);
            $stream = fopen($file->getRealPath(), 'rb');
            if ($stream === false) {
                Log::error('Inbox attachment could not be read.', ['inbox_message_id' => $claim['id']]);
                DB::table('inbox_messages')->where('id', $claim['id'])->update(['status' => 'failed', 'failure_reason' => 'inbox.upload_failed', 'updated_at' => now()]);

                return 'failed';
            }
            try {
                $upload = Http::withToken($account->access_token)->connectTimeout(5)->timeout(120)
                    ->attach('file', $stream, $media['name'], ['Content-Type' => $media['mime']])
                    ->post("https://graph.facebook.com/{$account->api_version}/{$account->phone_number_id}/media", [
                        'messaging_product' => 'whatsapp', 'type' => $media['mime'],
                    ]);
            } catch (ConnectionException $exception) {
                Log::warning('Inbox media upload failed.', ['inbox_message_id' => $claim['id']]);
                DB::table('inbox_messages')->where('id', $claim['id'])->update(['status' => 'failed', 'failure_reason' => 'inbox.upload_failed', 'updated_at' => now()]);

                return 'failed';
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $mediaId = $upload->json('id');
            if (! $upload->successful() || ! is_string($mediaId) || ! preg_match('/^[0-9]{1,32}$/', $mediaId)) {
                Log::warning('Inbox media upload was rejected.', ['inbox_message_id' => $claim['id'], 'http_status' => $upload->status()]);
                DB::table('inbox_messages')->where('id', $claim['id'])->update(['status' => 'failed', 'failure_reason' => 'inbox.upload_failed', 'updated_at' => now()]);

                return 'failed';
            }
        }
        $message = match ($kind) {
            'template' => ['type' => 'template', 'template' => $claim['payload']],
            'media' => ['type' => $media['type'], $media['type'] => [
                'id' => $mediaId,
                ...($body !== '' ? ['caption' => $body] : []),
                ...($media['type'] === 'document' ? ['filename' => $media['name']] : []),
            ]],
            default => ['type' => 'text', 'text' => ['body' => $body]],
        };
        if ($kind === 'template' && $mediaId !== null) {
            array_unshift($message['template']['components'], ['type' => 'header', 'parameters' => [[
                'type' => $media['type'], $media['type'] => [
                    'id' => $mediaId,
                    ...($media['type'] === 'document' ? ['filename' => $media['name']] : []),
                ],
            ]]]);
        }
        if ($kind === 'template' && ! $message['template']['components']) {
            unset($message['template']['components']);
        }
        try {
            $response = Http::withToken($account->access_token)->connectTimeout(5)->timeout(20)
                ->post("https://graph.facebook.com/{$account->api_version}/{$account->phone_number_id}/messages", [
                    'messaging_product' => 'whatsapp', 'to' => $claim['phone'], ...$message,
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

    /** @return array{type: string, mime: string, name: string} */
    private function validateMedia(UploadedFile $file): array
    {
        $mime = $file->getMimeType();
        $types = [
            'image/jpeg' => ['image', 'jpg', 5], 'image/png' => ['image', 'png', 5],
            'video/mp4' => ['video', 'mp4', 16], 'video/3gpp' => ['video', '3gp', 16],
            'application/pdf' => ['document', 'pdf', 100], 'text/plain' => ['document', 'txt', 100],
            'application/msword' => ['document', 'doc', 100],
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['document', 'docx', 100],
            'application/vnd.ms-excel' => ['document', 'xls', 100],
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['document', 'xlsx', 100],
            'application/vnd.ms-powerpoint' => ['document', 'ppt', 100],
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['document', 'pptx', 100],
        ];
        if (! is_string($mime) || ! isset($types[$mime]) || $file->getSize() > $types[$mime][2] * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'inbox.invalid_media']);
        }
        $basename = pathinfo(str_replace('\\', '/', $file->getClientOriginalName()), PATHINFO_FILENAME);
        $basename = trim(preg_replace('/[^\pL\pN _.-]/u', '_', $basename) ?? '', ". \t\n\r\0\x0B");
        $name = mb_substr($basename !== '' ? $basename : 'attachment', 0, 180).'.'.$types[$mime][1];

        return ['type' => $types[$mime][0], 'mime' => $mime, 'name' => $name];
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
