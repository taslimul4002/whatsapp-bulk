<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Support\BroadcastActivity;
use App\Support\BroadcastService;
use App\Support\ContactSpreadsheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BroadcastController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Broadcasts', [
            'groups' => fn () => DB::table('contact_groups')->orderBy('name')->get(['id', 'name']),
            'tags' => fn () => DB::table('contact_tags')->orderBy('name')->get(['id', 'name']),
            'customFields' => fn () => DB::table('contact_custom_fields')->orderBy('name')->get(['id', 'name']),
            'eligibleContacts' => fn () => Contact::query()->where('opted_in', true)
                ->with(['groups:id', 'tags:id'])->get(['id']),
            'templates' => function () {
                $account = WhatsAppAccount::find(1);

                return $account ? WhatsAppTemplate::query()->where('business_account_id', $account->business_account_id)
                    ->where('status', 'APPROVED')->orderBy('name')->get(['id', 'name', 'language', 'category', 'components']) : [];
            },
            'drafts' => fn () => DB::table('broadcast_drafts')->where('created_by', request()->user()->id)
                ->whereNull('broadcast_id')->orderByDesc('updated_at')->get()
                ->map(fn ($draft) => [
                    'id' => $draft->id,
                    'data' => json_decode($draft->data, true, 512, JSON_THROW_ON_ERROR),
                    'updated_at' => $draft->updated_at,
                ]),
            'broadcasts' => fn () => $this->overview(),
        ]);
    }

    public function saveDraft(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'max:255'],
            'template_id' => ['nullable', 'integer'],
            'audience' => ['required', Rule::in(['all', 'groups', 'tags', 'csv', 'custom'])],
            'classification_ids' => ['present', 'array', 'max:100'],
            'classification_ids.*' => ['integer', 'distinct'],
            'selected_contact_ids' => ['nullable', 'array', 'max:10000'],
            'custom_field_id' => ['nullable', 'integer'],
            'custom_field_value' => ['nullable', 'string', 'max:4000'],
            'mapping' => ['present', 'array', 'max:40'],
            'mapping.*' => ['nullable', 'string', 'max:4000'],
            'media' => ['nullable', 'array', 'max:11'],
            'media.*' => ['nullable', 'string', 'max:2048'],
            'scheduled_at' => ['nullable', 'date'],
        ]);
        DB::transaction(function () use ($request, $data): void {
            $draft = DB::table('broadcast_drafts')->where('request_id', $data['request_id'])->lockForUpdate()->first();
            if ($draft && ((int) $draft->created_by !== $request->user()->id || $draft->broadcast_id !== null)) {
                throw ValidationException::withMessages(['request_id' => 'This draft is no longer available for editing.']);
            }
            if (DB::table('broadcasts')->where('request_id', $data['request_id'])->exists()) {
                throw ValidationException::withMessages(['request_id' => 'This broadcast has already been submitted.']);
            }
            if ($draft) {
                DB::table('broadcast_drafts')->where('id', $draft->id)->update([
                    'data' => json_encode($data, JSON_THROW_ON_ERROR), 'updated_at' => now(),
                ]);
            } else {
                DB::table('broadcast_drafts')->insert([
                    'created_by' => $request->user()->id, 'request_id' => $data['request_id'],
                    'data' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }, 3);

        return back();
    }

    public function importAudience(Request $request, ContactSpreadsheet $spreadsheet): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'extensions:csv', 'max:10240']]);
        $rows = $spreadsheet->read($request->file('file'), BroadcastService::MaxRecipients);
        if (collect($rows)->contains(fn (array $row): bool => array_key_exists('tags', $row))) {
            throw ValidationException::withMessages(['file' => 'broadcasts.csv_tags_unsupported']);
        }

        return DB::transaction(function () use ($rows): JsonResponse {
            $ids = [];
            $created = 0;
            foreach (array_chunk($rows, 100) as $chunk) {
                $phones = array_column($chunk, 'phone');
                $existing = Contact::query()->whereIn('phone', $phones)->get(['id', 'phone', 'opted_in'])->keyBy('phone');
                $optedOut = DB::table('contact_opt_outs')->whereIn('phone', $phones)
                    ->whereNull('opted_in_at')->pluck('phone')->flip();
                $new = [];
                foreach ($chunk as $row) {
                    if ($existing->has($row['phone']) || $optedOut->has($row['phone']) || ! ($row['opted_in'] ?? false)) {
                        continue;
                    }
                    $new[] = [
                        'name' => $row['name'], 'phone' => $row['phone'], 'email' => $row['email'] ?? null,
                        'company' => $row['company'] ?? null, 'opted_in' => true,
                        'created_at' => now(), 'updated_at' => now(),
                    ];
                }
                if ($new) {
                    DB::table('contacts')->insert($new);
                    $created += count($new);
                }
                $ids = array_merge($ids, Contact::query()->whereIn('phone', $phones)->where('opted_in', true)
                    ->whereNotIn('phone', $optedOut->keys()->all())->pluck('id')->all());
            }

            return response()->json(['contact_ids' => $ids, 'imported' => $created, 'skipped' => count($rows) - count($ids)]);
        }, 3);
    }

    public function previewAudience(Request $request, BroadcastService $service): JsonResponse
    {
        $data = $request->validate([
            'custom_field_id' => ['required', 'integer'],
            'custom_field_value' => ['required', 'string', 'max:4000'],
        ]);

        return response()->json(['count' => $service->audience([...$data, 'audience' => 'custom'])->count()]);
    }

    public function uploadMedia(Request $request): JsonResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'type' => ['required', Rule::in(['image', 'video', 'document'])],
            'file' => ['required', 'file', 'max:102400'],
        ]);
        $file = $request->file('file');
        $mime = $file->getMimeType();
        $allowed = match ($data['type']) {
            'image' => ['image/jpeg', 'image/png'],
            'video' => ['video/mp4', 'video/3gpp'],
            'document' => ['application/pdf'],
        };
        $limit = match ($data['type']) {
            'image' => 5,
            'video' => 16,
            'document' => 100,
        };
        if (! in_array($mime, $allowed, true) || $file->getSize() > $limit * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'inbox.invalid_media']);
        }
        $draft = DB::table('broadcast_drafts')->where('request_id', $data['request_id'])->first();
        if (($draft && ((int) $draft->created_by !== $request->user()->id || $draft->broadcast_id !== null))
            || DB::table('broadcasts')->where('request_id', $data['request_id'])->exists()) {
            throw ValidationException::withMessages(['request_id' => 'This draft is no longer available for editing.']);
        }
        $path = $file->store('broadcast-media', 'local');
        if ($path === false) {
            throw ValidationException::withMessages(['file' => 'inbox.upload_failed']);
        }
        $extension = match ($mime) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'video/mp4' => 'mp4',
            'video/3gpp' => '3gp', 'application/pdf' => 'pdf',
        };
        $id = DB::table('broadcast_media')->insertGetId([
            'created_by' => $request->user()->id, 'request_id' => $data['request_id'],
            'type' => $data['type'], 'path' => $path, 'mime' => $mime,
            'filename' => 'broadcast-media.'.$extension, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['id' => $id]);
    }

    public function previewMedia(Request $request, int $media): StreamedResponse
    {
        $asset = DB::table('broadcast_media')->where('id', $media)
            ->where('created_by', $request->user()->id)->first();
        abort_unless($asset, 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($asset->path), 404);

        return $disk->response($asset->path, $asset->filename, [
            'Content-Type' => $asset->mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function overview(): LengthAwarePaginator
    {
        $broadcasts = DB::table('broadcasts')->orderByDesc('id')->paginate(50)->withQueryString();
        $counts = DB::table('broadcast_recipients')->whereIn('broadcast_id', $broadcasts->getCollection()->pluck('id'))
            ->select('broadcast_id', 'status')->selectRaw('count(*) as total')->groupBy('broadcast_id', 'status')->get()
            ->groupBy('broadcast_id');

        return $broadcasts->through(function ($broadcast) use ($counts) {
            $statuses = $counts->get($broadcast->id, collect())->pluck('total', 'status');
            $total = (int) $statuses->sum();
            $delivered = (int) $statuses->get('delivered', 0) + (int) $statuses->get('read', 0);
            $read = (int) $statuses->get('read', 0);
            $active = (int) $statuses->get('pending', 0) + (int) $statuses->get('sending', 0);

            $broadcast->recipient_counts = (object) $statuses->map(fn ($count) => (int) $count)->all();
            $broadcast->recipient_total = $total;
            $broadcast->delivery_rate = $total ? round($delivered * 100 / $total, 1) : null;
            $broadcast->read_rate = $total ? round($read * 100 / $total, 1) : null;
            $broadcast->overview_status = match (true) {
                $total === 0 => 'empty',
                $active > 0 && (int) $statuses->get('sending', 0) === 0 && now()->lt($broadcast->scheduled_at) => 'scheduled',
                $active > 0 => 'processing',
                (int) $statuses->get('review', 0) > 0 => 'review',
                $statuses->keys()->diff(['pending', 'sending', 'sent', 'delivered', 'read', 'failed', 'review'])->isNotEmpty() => 'unknown',
                default => 'completed',
            };

            return $broadcast;
        });
    }

    public function store(Request $request, BroadcastService $service): RedirectResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
            'template_id' => ['required', 'integer'],
            'audience' => ['required', Rule::in(['all', 'groups', 'tags', 'csv', 'custom'])],
            'classification_ids' => ['present', 'array', 'max:100'],
            'classification_ids.*' => ['integer', 'distinct'],
            'selected_contact_ids' => ['nullable', 'array', 'max:10000'],
            'custom_field_id' => ['nullable', 'required_if:audience,custom', 'integer'],
            'custom_field_value' => ['nullable', 'required_if:audience,custom', 'string', 'max:4000'],
            'mapping' => ['present', 'array', 'max:40'],
            'mapping.*' => ['required', 'string', 'max:4000'],
            'media' => ['nullable', 'array', 'max:11'],
            'media.*' => ['required', 'string', 'max:2048'],
            'scheduled_at' => ['nullable', 'date', 'after:now'],
        ]);
        if (in_array($data['audience'], ['groups', 'tags'], true)) {
            $table = $data['audience'] === 'groups' ? 'contact_groups' : 'contact_tags';
            $count = DB::table($table)->whereIn('id', $data['classification_ids'])->count();
            if ($count === 0 || $count !== count($data['classification_ids'])) {
                throw ValidationException::withMessages(['classification_ids' => 'Select valid groups or tags.']);
            }
        }
        $id = DB::transaction(function () use ($request, $service, $data): int {
            $draft = DB::table('broadcast_drafts')->where('request_id', $data['request_id'])->lockForUpdate()->first();
            if ($draft && (int) $draft->created_by !== $request->user()->id) {
                throw ValidationException::withMessages(['request_id' => 'This draft belongs to another user.']);
            }
            $id = $service->create($request->user()->id, $data);
            if ($draft && $draft->broadcast_id === null) {
                DB::table('broadcast_drafts')->where('id', $draft->id)->update(['broadcast_id' => $id, 'updated_at' => now()]);
            }

            return $id;
        }, 3);

        return redirect()->route('broadcasts.show', $id);
    }

    public function show(Request $request, int $broadcast): Response
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'sending', 'sent', 'delivered', 'read', 'failed', 'review'])],
        ]);
        $record = DB::table('broadcasts')->where('id', $broadcast)->first();
        abort_unless($record, 404);

        return Inertia::render('BroadcastReport', [
            'broadcast' => $record,
            'counts' => DB::table('broadcast_recipients')->where('broadcast_id', $broadcast)->selectRaw('status, count(*) as total')->groupBy('status')->get(),
            'statusFilter' => $data['status'] ?? '',
            'recipients' => DB::table('broadcast_recipients')
                ->leftJoin('contacts', 'contacts.id', '=', 'broadcast_recipients.contact_id')
                ->where('broadcast_recipients.broadcast_id', $broadcast)
                ->when($data['status'] ?? null, fn ($query, $status) => $query->where('broadcast_recipients.status', $status))
                ->orderBy('broadcast_recipients.id')
                ->paginate(50, [
                    'broadcast_recipients.id', 'broadcast_recipients.phone', 'broadcast_recipients.status',
                    'broadcast_recipients.attempts', 'broadcast_recipients.error', 'broadcast_recipients.message_id',
                    'broadcast_recipients.updated_at', 'contacts.name as contact_name',
                ])->withQueryString(),
        ]);
    }

    public function retry(int $broadcast, int $recipient, BroadcastService $service): RedirectResponse
    {
        abort_unless(DB::table('broadcast_recipients')->where('id', $recipient)->where('broadcast_id', $broadcast)->exists()
            && DB::table('broadcasts')->where('id', $broadcast)->exists(), 404);
        $service->retry($recipient, request()->user()->id);

        return back();
    }

    public function resolve(Request $request, int $broadcast, int $recipient, BroadcastService $service): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['sent', 'failed'])],
            'message_id' => ['nullable', 'required_if:outcome,sent', 'string', 'max:255', Rule::unique('broadcast_recipients', 'message_id')],
        ]);
        DB::transaction(function () use ($broadcast, $recipient, $service, $data, $request): void {
            $record = DB::table('broadcast_recipients')->where('id', $recipient)->where('broadcast_id', $broadcast)->lockForUpdate()->first();
            $parent = DB::table('broadcasts')->where('id', $broadcast)->first();
            abort_unless($record && $parent, 404);
            if ($record->status !== 'review' || ! $record->attempted_at || now()->lt(Carbon::parse($record->attempted_at)->addMinutes(2))) {
                throw ValidationException::withMessages(['outcome' => 'Only review items at least two minutes old can be resolved.']);
            }
            DB::table('broadcast_recipients')->where('id', $recipient)->update([
                'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'updated_at' => now(),
            ]);
            if ($data['outcome'] === 'failed') {
                $service->fail($recipient, 'Manually confirmed as not sent.', actorId: $request->user()->id);
            } else {
                DB::table('broadcast_recipients')->where('id', $recipient)->update([
                    'status' => 'sent', 'message_id' => $data['message_id'], 'error' => null, 'updated_at' => now(),
                ]);
                app(BroadcastActivity::class)->changed($record, 'sent', $request->user()->id);
                $service->reconcile($data['message_id'], $parent->phone_number_id);
            }
        }, 3);

        return back();
    }
}
