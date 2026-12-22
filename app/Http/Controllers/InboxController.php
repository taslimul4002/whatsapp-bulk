<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\QuickReply;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppEvent;
use App\Models\WhatsAppTemplate;
use App\Notifications\InboxAlert;
use App\Support\InboxService;
use App\Support\Permissions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InboxController extends Controller
{
    public function index(Request $request, ?int $conversation = null): Response
    {
        $preference = $request->user()->inboxPreference;
        $filters = array_merge([
            'search' => '',
            'status' => in_array($preference?->default_status, ['open', 'pending', 'closed'], true) ? $preference->default_status : '',
            'assignee' => in_array($preference?->default_assignee, ['mine', 'unassigned'], true) ? $preference->default_assignee : '',
            'unread' => $preference?->unread_only ? '1' : '',
            'view' => '',
        ], $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['open', 'pending', 'closed'])],
            'assignee' => ['nullable', 'string', Rule::in(['mine', 'unassigned'])],
            'unread' => ['nullable', Rule::in(['1'])],
            'view' => ['nullable', Rule::in(['waiting', 'closing'])],
        ]));
        $selected = $conversation !== null ? DB::table('inbox_conversations')->where('id', $conversation)->first() : null;
        abort_if($conversation !== null && ! $selected, 404);
        $users = User::query()->where(fn ($query) => $query->where('type', 'admin')
            ->orWhereHas('permissions', fn ($query) => $query->where('permission', Permissions::Inbox)))
            ->orderBy('name')->get(['id', 'name']);

        $conversations = DB::table('inbox_conversations');
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $conversations->where(fn ($query) => $query->whereRaw("customer_name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("customer_phone LIKE ? ESCAPE '!'", [$pattern]));
        }
        if ($status = $filters['status'] ?? null) {
            $conversations->where('status', $status);
        }
        if (($filters['assignee'] ?? null) === 'mine') {
            $conversations->where('assigned_to', $request->user()->id);
        } elseif (($filters['assignee'] ?? null) === 'unassigned') {
            $conversations->whereNull('assigned_to');
        }
        if (($filters['unread'] ?? null) === '1') {
            $conversations->whereNotNull('last_incoming_message_id')
                ->where(fn ($query) => $query->whereNull('last_read_message_id')->orWhereColumn('last_incoming_message_id', '>', 'last_read_message_id'));
        }
        if (($filters['view'] ?? null) === 'waiting') {
            $conversations->whereRaw('(select direction from inbox_messages where conversation_id = inbox_conversations.id order by occurred_at desc, id desc limit 1) = ?', ['in']);
        } elseif (($filters['view'] ?? null) === 'closing') {
            $conversations->where('last_customer_at', '>', now()->subHours(24))
                ->where('last_customer_at', '<=', now()->subHours(23));
        }
        $contacts = collect();
        if ($selected && $request->user()->hasPermission(Permissions::Contacts)) {
            $query = Contact::query()
                ->where('contacts.phone', '+'.$selected->customer_phone)
                ->with(['tags:id,name'])->orderBy('contacts.id');
            $contacts = $query->limit(20)->get(['contacts.id', 'contacts.name', 'contacts.phone', 'contacts.email', 'contacts.company']);
        }
        $messages = $selected ? DB::table('inbox_messages')->where('conversation_id', $conversation)
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate(100, ['id', 'direction', 'type', 'body', 'status', 'failure_reason', 'occurred_at', 'provider_id', 'media_name', 'media_mime', 'media_path'], 'messages')
            ->withQueryString() : null;
        if ($messages) {
            $documentIds = $messages->getCollection()->filter(fn ($message) => $message->direction === 'in' && $message->type === 'document')
                ->pluck('provider_id')->filter()->all();
            $documentEvents = $documentIds ? WhatsAppEvent::query()->where('business_account_id', $selected->business_account_id)
                ->where('phone_number_id', $selected->phone_number_id)->where('type', 'message')
                ->whereIn('message_id', $documentIds)->get(['message_id', 'payload'])->keyBy('message_id') : collect();
            $messages->through(function ($message) use ($documentEvents) {
                $message->has_media = $message->direction === 'in'
                    ? in_array($message->type, ['image', 'sticker', 'audio', 'video', 'document'], true)
                    : $message->media_path !== null;
                if ($message->direction === 'in' && $message->type === 'document') {
                    $name = $documentEvents->get($message->provider_id)?->payload['document']['filename'] ?? null;
                    $message->media_name = is_string($name) ? mb_substr(basename(str_replace('\\', '/', $name)), 0, 255) : null;
                }
                unset($message->media_path, $message->provider_id);

                return $message;
            });
        }

        return Inertia::render('Inbox', [
            'conversations' => $conversations->select(['id', 'customer_name', 'customer_phone', 'status', 'assigned_to', 'updated_at', 'last_incoming_message_id', 'last_read_message_id'])
                ->addSelect(['last_message_body' => DB::table('inbox_messages')->select('body')
                    ->whereColumn('conversation_id', 'inbox_conversations.id')->orderByDesc('occurred_at')->orderByDesc('id')->limit(1)])
                ->orderByDesc('updated_at')->orderByDesc('id')->paginate(30, ['*'], 'conversations')->withQueryString(),
            'selected' => $selected,
            'windowOpen' => $selected && $selected->last_customer_at && now()->lt(Carbon::parse($selected->last_customer_at)->addHours(24)),
            'messages' => $messages,
            'notes' => $selected ? DB::table('inbox_notes')->leftJoin('users', 'users.id', '=', 'inbox_notes.user_id')
                ->where('conversation_id', $conversation)->orderByDesc('inbox_notes.id')
                ->paginate(50, ['inbox_notes.id', 'inbox_notes.body', 'inbox_notes.created_at', 'users.name as author'], 'notes')->withQueryString() : null,
            'users' => $users,
            'filters' => $filters,
            'quickReplies' => QuickReply::query()->orderBy('title')->orderBy('id')->get(['id', 'title', 'body']),
            'contactMatches' => $contacts,
            'canViewContacts' => $request->user()->hasPermission(Permissions::Contacts),
            'templates' => fn () => ($account = WhatsAppAccount::find(1))
                ? WhatsAppTemplate::query()->where('business_account_id', $account->business_account_id)->where('status', 'APPROVED')
                    ->orderBy('name')->get(['id', 'name', 'language', 'components'])
                : [],
        ]);
    }

    public function contacts(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission(Permissions::Contacts), 403);
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $search = trim($data['search'] ?? '');
        $query = Contact::query()->orderBy('name')->orderBy('id');
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn ($query) => $query->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern]));
        }

        return response()->json($query->paginate(20, ['id', 'name', 'phone', 'opted_in']));
    }

    public function start(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission(Permissions::Contacts), 403);
        $data = $request->validate(['contact_id' => ['required', 'integer', 'exists:contacts,id']]);
        $id = DB::transaction(function () use ($data): int {
            $contact = Contact::query()->whereKey($data['contact_id'])->lockForUpdate()->firstOrFail();
            $account = WhatsAppAccount::query()->whereKey(1)->lockForUpdate()->first();
            if (! $account || ! preg_match('/^\+[1-9][0-9]{0,14}$/', $contact->phone)) {
                throw ValidationException::withMessages(['contact_id' => 'inbox.account_changed']);
            }
            $identity = ['business_account_id' => $account->business_account_id, 'phone_number_id' => $account->phone_number_id,
                'customer_phone' => ltrim($contact->phone, '+')];
            $existing = DB::table('inbox_conversations')->where($identity)->lockForUpdate()->first();
            if ($existing) {
                return (int) $existing->id;
            }
            $optOut = DB::table('contact_opt_outs')->where('phone', $contact->phone)->lockForUpdate()->first();
            if (! $contact->opted_in || ($optOut && $optOut->opted_in_at === null)) {
                throw ValidationException::withMessages(['contact_id' => 'inbox.contact_opted_out']);
            }
            DB::table('inbox_conversations')->upsert([[
                ...$identity, 'customer_name' => $contact->name, 'created_at' => now(), 'updated_at' => now(),
            ]], ['business_account_id', 'phone_number_id', 'customer_phone'], ['customer_phone']);

            return (int) DB::table('inbox_conversations')->where($identity)->firstOrFail()->id;
        }, 3);

        return redirect()->route('inbox.index', ['conversation' => $id]);
    }

    public function markRead(Request $request, int $conversation): RedirectResponse
    {
        $data = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($conversation, $data): void {
            $current = DB::table('inbox_conversations')->where('id', $conversation)->lockForUpdate()->first();
            abort_unless($current, 404);
            abort_unless(DB::table('inbox_messages')->where('conversation_id', $conversation)
                ->where('direction', 'in')->where('id', $data['message_id'])->exists(), 404);
            if ((int) $data['message_id'] > (int) $current->last_read_message_id) {
                DB::table('inbox_conversations')->where('id', $conversation)->update(['last_read_message_id' => $data['message_id']]);
            }
        }, 3);

        return back();
    }

    public function media(Request $request, int $conversation, int $message): StreamedResponse
    {
        $record = DB::table('inbox_messages')->join('inbox_conversations', 'inbox_conversations.id', '=', 'inbox_messages.conversation_id')
            ->where('inbox_messages.conversation_id', $conversation)->where('inbox_messages.id', $message)
            ->select('inbox_messages.type', 'inbox_messages.direction', 'inbox_messages.provider_id', 'inbox_messages.media_path',
                'inbox_messages.media_name', 'inbox_messages.media_mime', 'inbox_conversations.business_account_id', 'inbox_conversations.phone_number_id')->first();
        if ($record && $record->direction === 'out' && $record->media_path) {
            $disk = Storage::disk('local');
            abort_unless($disk->exists($record->media_path), 404);
            $stream = $disk->readStream($record->media_path);
            if (! is_resource($stream)) {
                Log::error('Inbox attachment could not be read.', ['message_id' => $message]);
                abort(500);
            }
            $contentType = in_array($record->media_mime, ['image/jpeg', 'image/png', 'video/mp4', 'video/3gpp'], true)
                ? $record->media_mime : 'application/octet-stream';
            $disposition = $request->boolean('download') || $contentType === 'application/octet-stream' ? 'attachment' : 'inline';
            $name = $record->media_name ?: 'media-'.$message;
            $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);

            return response()->stream(function () use ($stream): void {
                fpassthru($stream);
                fclose($stream);
            }, 200, [
                'Content-Type' => $contentType, 'Content-Length' => (string) $disk->size($record->media_path),
                'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $name, $fallback),
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ]);
        }
        abort_unless($record && $record->direction === 'in', 404);
        abort_unless($record && in_array($record->type, ['image', 'audio', 'video', 'document', 'sticker'], true), 404);
        $account = WhatsAppAccount::find(1);
        abort_unless($account && $account->business_account_id === $record->business_account_id && $account->phone_number_id === $record->phone_number_id, 404);
        $event = WhatsAppEvent::query()->where('business_account_id', $record->business_account_id)->where('phone_number_id', $record->phone_number_id)
            ->where('type', 'message')->where('message_id', $record->provider_id)->first();
        $mediaId = $event?->payload[$record->type]['id'] ?? null;
        abort_unless(is_string($mediaId) && preg_match('/^[0-9]{1,32}$/', $mediaId), 404);

        try {
            $metadata = Http::withToken($account->access_token)->connectTimeout(5)->timeout(20)->withoutRedirecting()
                ->get("https://graph.facebook.com/{$account->api_version}/{$mediaId}", ['phone_number_id' => $account->phone_number_id]);
            if (! $metadata->successful()) {
                Log::warning('Inbox media metadata could not be retrieved.', ['message_id' => $message, 'status' => $metadata->status()]);
                abort(502);
            }
            $url = $metadata->json('url');
            $size = $metadata->json('file_size');
            $mime = $metadata->json('mime_type');
            $parts = is_string($url) ? parse_url($url) : false;
            if (! (is_array($parts) && ($parts['scheme'] ?? null) === 'https'
                && ($parts['host'] ?? null) === 'lookaside.fbsbx.com' && ! isset($parts['user']) && ! isset($parts['pass'])
                && ! isset($parts['port']) && is_numeric($size) && (int) $size >= 0 && (int) $size <= 100 * 1024 * 1024
                && is_string($mime))) {
                Log::warning('Inbox media metadata was invalid.', ['message_id' => $message]);
                abort(502);
            }
            $allowed = match ($record->type) {
                'image' => ['image/jpeg', 'image/png'],
                'sticker' => ['image/webp'],
                'audio' => ['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/amr', 'audio/ogg'],
                'video' => ['video/mp4', 'video/3gpp'],
                default => [],
            };
            $contentType = in_array($mime, $allowed, true) ? $mime : 'application/octet-stream';
            $extension = match ($mime) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'audio/aac' => 'aac',
                'audio/mp4' => 'm4a',
                'audio/mpeg' => 'mp3',
                'audio/amr' => 'amr',
                'audio/ogg' => 'ogg',
                'video/mp4' => 'mp4',
                'video/3gpp' => '3gp',
                'application/pdf' => 'pdf',
                'text/plain' => 'txt',
                'application/msword' => 'doc',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
                'application/vnd.ms-excel' => 'xls',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
                'application/vnd.ms-powerpoint' => 'ppt',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
                default => 'bin',
            };
            $download = Http::withToken($account->access_token)->connectTimeout(5)->timeout(60)->withoutRedirecting()
                ->withOptions(['stream' => true])->get($url);
            if (! $download->successful()) {
                Log::warning('Inbox media download failed.', ['message_id' => $message, 'status' => $download->status()]);
                abort(502);
            }
            $file = tmpfile();
            if ($file === false) {
                Log::error('Inbox media temporary file could not be created.', ['message_id' => $message]);
                abort(500);
            }
            $body = $download->toPsrResponse()->getBody();
            $bytes = 0;
            while (! $body->eof()) {
                $chunk = $body->read(65536);
                $bytes += strlen($chunk);
                if (($chunk === '' && ! $body->eof()) || $bytes > (int) $size || fwrite($file, $chunk) !== strlen($chunk)) {
                    fclose($file);
                    Log::warning('Inbox media download had an invalid size or could not be stored.', ['message_id' => $message]);
                    abort(502);
                }
            }
            if ($bytes !== (int) $size) {
                fclose($file);
                Log::warning('Inbox media download was incomplete.', ['message_id' => $message]);
                abort(502);
            }
            rewind($file);

            return response()->stream(function () use ($file): void {
                fpassthru($file);
                fclose($file);
            }, 200, [
                'Content-Type' => $contentType, 'Content-Length' => (string) $bytes,
                'Content-Disposition' => ($request->boolean('download') || $contentType === 'application/octet-stream' ? 'attachment' : 'inline').'; filename="media-'.$message.'.'.$extension.'"',
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ]);
        } catch (ConnectionException $exception) {
            Log::warning('Inbox media connection failed.', ['message_id' => $message]);
            abort(502);
        }
    }

    public function update(Request $request, int $conversation): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['open', 'pending', 'closed'])],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ]);
        if (($data['assigned_to'] ?? null) !== null && ! User::findOrFail($data['assigned_to'])->hasPermission(Permissions::Inbox)) {
            throw ValidationException::withMessages(['assigned_to' => 'inbox.invalid_assignee']);
        }
        DB::transaction(function () use ($data, $conversation): void {
            $current = DB::table('inbox_conversations')->where('id', $conversation)->lockForUpdate()->first();
            abort_unless($current, 404);
            DB::table('inbox_conversations')->where('id', $conversation)->update([
                ...$data, 'updated_at' => now(),
            ]);
            $assigneeId = $data['assigned_to'] ?? null;
            if ($assigneeId !== null && (int) $current->assigned_to !== (int) $assigneeId) {
                User::findOrFail($assigneeId)->notify(new InboxAlert($conversation, 'assigned'));
            }
        }, 3);

        return back();
    }

    public function note(Request $request, int $conversation): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        abort_unless(DB::table('inbox_conversations')->where('id', $conversation)->exists(), 404);
        DB::table('inbox_notes')->insert([
            'conversation_id' => $conversation, 'user_id' => $request->user()->id,
            'body' => $data['body'], 'created_at' => now(), 'updated_at' => now(),
        ]);

        return redirect()->route('inbox.index', ['conversation' => $conversation]);
    }

    public function send(Request $request, int $conversation, InboxService $service): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:4096'], 'request_id' => ['required', 'uuid']]);
        $service->send($conversation, $request->user()->id, $data['request_id'], $data['body']);

        return redirect()->route('inbox.index', ['conversation' => $conversation]);
    }

    public function sendMedia(Request $request, int $conversation, InboxService $service): RedirectResponse
    {
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:1024'],
            'request_id' => ['required', 'uuid'],
            'file' => ['required', 'file', 'max:102400'],
        ]);
        $service->sendAttachment($conversation, $request->user()->id, $data['request_id'], $data['body'] ?? '', $data['file']);

        return redirect()->route('inbox.index', ['conversation' => $conversation]);
    }

    public function sendTemplate(Request $request, int $conversation, InboxService $service): RedirectResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'template_id' => ['required', 'integer'],
            'values' => ['nullable', 'array:header,body,buttons'],
            'values.header' => ['sometimes', 'array', 'max:20'],
            'values.body' => ['sometimes', 'array', 'max:20'],
            'values.buttons' => ['sometimes', 'array', 'max:10'],
            'values.*.*' => ['required', 'string', 'max:255'],
            'file' => ['nullable', 'file', 'max:102400'],
        ]);
        $service->sendTemplate($conversation, $request->user()->id, $data['request_id'],
            ['template_id' => (int) $data['template_id'], 'values' => [
                'header' => $data['values']['header'] ?? [], 'body' => $data['values']['body'] ?? [], 'buttons' => $data['values']['buttons'] ?? [],
            ]], $data['file'] ?? null);

        return redirect()->route('inbox.index', ['conversation' => $conversation]);
    }
}
