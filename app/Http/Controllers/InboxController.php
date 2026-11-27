<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\InboxAlert;
use App\Support\InboxService;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InboxController extends Controller
{
    public function index(?int $conversation = null): Response
    {
        $selected = $conversation !== null ? DB::table('inbox_conversations')->where('id', $conversation)->first() : null;
        abort_if($conversation !== null && ! $selected, 404);
        $users = User::query()->where(fn ($query) => $query->where('type', 'admin')
            ->orWhereHas('permissions', fn ($query) => $query->where('permission', Permissions::Inbox)))
            ->orderBy('name')->get(['id', 'name']);

        return Inertia::render('Inbox', [
            'conversations' => DB::table('inbox_conversations')->orderByDesc('updated_at')->orderByDesc('id')
                ->paginate(30, ['id', 'customer_name', 'customer_phone', 'status', 'assigned_to', 'updated_at'], 'conversations')->withQueryString(),
            'selected' => $selected,
            'windowOpen' => $selected && $selected->last_customer_at && now()->lt(Carbon::parse($selected->last_customer_at)->addHours(24)),
            'messages' => $selected ? DB::table('inbox_messages')->where('conversation_id', $conversation)
                ->orderByDesc('occurred_at')->orderByDesc('id')
                ->paginate(100, ['id', 'direction', 'type', 'body', 'status', 'occurred_at'], 'messages')->withQueryString() : null,
            'notes' => $selected ? DB::table('inbox_notes')->leftJoin('users', 'users.id', '=', 'inbox_notes.user_id')
                ->where('conversation_id', $conversation)->orderByDesc('inbox_notes.id')
                ->paginate(50, ['inbox_notes.id', 'inbox_notes.body', 'inbox_notes.created_at', 'users.name as author'], 'notes')->withQueryString() : null,
            'users' => $users,
        ]);
    }

    public function update(Request $request, int $conversation): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['open', 'closed'])],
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
}
