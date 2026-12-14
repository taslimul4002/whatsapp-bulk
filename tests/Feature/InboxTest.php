<?php

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Contact;
use App\Models\ContactTag;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\Workspace;
use App\Notifications\InboxAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function inboxAccount(): void
{
    $account = new WhatsAppAccount;
    $account->id = 1;
    $account->forceFill([
        'business_account_id' => '123', 'phone_number_id' => '456', 'api_version' => 'v22.0',
        'access_token' => 'secret', 'app_secret' => 'secret', 'verify_token' => 'secret',
    ])->save();
}

function incomingInboxMessage(string $id, int $timestamp): void
{
    (new ProcessWhatsAppWebhook([
        'entry' => [['id' => '123', 'changes' => [[
            'field' => 'messages', 'value' => [
                'metadata' => ['phone_number_id' => '456'],
                'contacts' => [['wa_id' => '123456789', 'profile' => ['name' => 'Customer']]],
                'messages' => [['id' => $id, 'from' => '123456789', 'timestamp' => (string) $timestamp, 'type' => 'text', 'text' => ['body' => 'Hello']]],
            ],
        ]]]],
    ], '123', '456'))->handle();
}

test('inbox access requires its own permission', function () {
    $this->get('/inbox')->assertRedirect('/login');
    $user = User::factory()->create();
    $this->actingAs($user)->get('/inbox')->assertForbidden();
    $user->permissions()->create(['permission' => 'inbox.manage']);
    $this->get('/inbox')->assertOk();
});

test('shared unread indicators preserve new messages when an old read request arrives', function () {
    inboxAccount();
    incomingInboxMessage('first', now()->subMinute()->timestamp);
    $conversation = DB::table('inbox_conversations')->first();
    $first = $conversation->last_incoming_message_id;
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'inbox.manage']);
    $this->actingAs($user)->get('/inbox?unread=1')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1));
    incomingInboxMessage('second', now()->timestamp);
    $second = DB::table('inbox_conversations')->value('last_incoming_message_id');
    $this->post("/inbox/{$conversation->id}/read", ['message_id' => $first])->assertSessionHasNoErrors();
    $this->get('/inbox?unread=1')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1));
    $this->post("/inbox/{$conversation->id}/read", ['message_id' => $second])->assertSessionHasNoErrors();
    $this->get('/inbox?unread=1')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));
    $this->post("/inbox/{$conversation->id}/read", ['message_id' => $first])->assertSessionHasNoErrors();
    expect(DB::table('inbox_conversations')->value('last_read_message_id'))->toBe($second);
    $this->post("/inbox/{$conversation->id}/read", ['message_id' => 99999])->assertNotFound();
    $user->permissions()->delete();
    $this->post("/inbox/{$conversation->id}/read", ['message_id' => $second])->assertForbidden();
});

test('conversation filters search and scope assignments and unread state', function () {
    inboxAccount();
    incomingInboxMessage('one', now()->timestamp);
    $first = DB::table('inbox_conversations')->first();
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'inbox.manage']);
    DB::table('inbox_conversations')->where('id', $first->id)->update(['assigned_to' => $user->id]);
    $this->actingAs($user)->get('/inbox?search=Customer&status=open&assignee=mine&unread=1')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1));
    $this->get('/inbox?search=%25')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));
    $this->get('/inbox?search=0')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));
    $this->get('/inbox?assignee=unassigned')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));
    $this->get('/inbox?status=unknown')->assertSessionHasErrors('status');
});

test('contact matches require contacts permission and accessible workspace', function () {
    inboxAccount();
    incomingInboxMessage('one', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $own = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $contact = Contact::factory()->create(['workspace_id' => $own->id, 'phone' => '+123456789', 'name' => 'Visible']);
    Contact::factory()->create(['workspace_id' => $other->id, 'phone' => '+123456789', 'name' => 'Secret']);
    $tag = ContactTag::factory()->create(['workspace_id' => $own->id, 'name' => 'VIP']);
    $contact->tags()->attach($tag);
    $user = User::factory()->create();
    $user->workspaces()->attach($own);
    $user->permissions()->create(['permission' => 'inbox.manage']);
    $this->actingAs($user)->get("/inbox/$id")->assertInertia(fn (Assert $page) => $page->where('canViewContacts', false)->has('contactMatches', 0));
    $user->permissions()->create(['permission' => 'contacts.view']);
    $this->get("/inbox/$id")->assertInertia(fn (Assert $page) => $page->where('canViewContacts', true)
        ->has('contactMatches', 1)->where('contactMatches.0.name', 'Visible')->where('contactMatches.0.tags.0.name', 'VIP'));
});

test('incoming media is fetched through the authenticated inbox without exposing the token', function () {
    inboxAccount();
    (new ProcessWhatsAppWebhook([
        'entry' => [['id' => '123', 'changes' => [[
            'field' => 'messages', 'value' => [
                'metadata' => ['phone_number_id' => '456'],
                'messages' => [['id' => 'image-one', 'from' => '123456789', 'timestamp' => (string) now()->timestamp,
                    'type' => 'image', 'image' => ['id' => '12345']]],
            ],
        ]]]],
    ], '123', '456'))->handle();
    $conversation = DB::table('inbox_conversations')->value('id');
    $message = DB::table('inbox_messages')->value('id');
    $url = "/inbox/$conversation/media/$message";
    $user = User::factory()->create();
    $this->actingAs($user)->get($url)->assertForbidden();
    $user->permissions()->create(['permission' => 'inbox.manage']);
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/*' => Http::response(['url' => 'https://lookaside.fbsbx.com/media/12345', 'file_size' => 4, 'mime_type' => 'image/png']),
        'lookaside.fbsbx.com/*' => Http::response('data'),
    ]);
    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->streamedContent())->toBe('data');
    $this->get("/inbox/$conversation/media/999")->assertNotFound();
    Http::assertSentCount(2);
});

test('media download rejects untrusted provider URLs before sending credentials', function () {
    inboxAccount();
    (new ProcessWhatsAppWebhook([
        'entry' => [['id' => '123', 'changes' => [[
            'field' => 'messages', 'value' => [
                'metadata' => ['phone_number_id' => '456'],
                'messages' => [['id' => 'media-one', 'from' => '123456789', 'timestamp' => (string) now()->timestamp,
                    'type' => 'document', 'document' => ['id' => '12345']]],
            ],
        ]]]],
    ], '123', '456'))->handle();
    $conversation = DB::table('inbox_conversations')->value('id');
    $message = DB::table('inbox_messages')->value('id');
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*' => Http::response(['url' => 'https://example.com/steal', 'file_size' => 4, 'mime_type' => 'text/html'])]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->get("/inbox/$conversation/media/$message")->assertStatus(502);
    Http::assertSentCount(1);
});

test('media download rejects truncated data and never renders documents inline', function () {
    inboxAccount();
    (new ProcessWhatsAppWebhook([
        'entry' => [['id' => '123', 'changes' => [[
            'field' => 'messages', 'value' => [
                'metadata' => ['phone_number_id' => '456'],
                'messages' => [['id' => 'doc-one', 'from' => '123456789', 'timestamp' => (string) now()->timestamp,
                    'type' => 'document', 'document' => ['id' => '12345']]],
            ],
        ]]]],
    ], '123', '456'))->handle();
    $conversation = DB::table('inbox_conversations')->value('id');
    $message = DB::table('inbox_messages')->value('id');
    $url = "/inbox/$conversation/media/$message";
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/*' => Http::sequence()
            ->push(['url' => 'https://lookaside.fbsbx.com/media/12345', 'file_size' => 5, 'mime_type' => 'text/html'])
            ->push(['url' => 'https://lookaside.fbsbx.com/media/12345', 'file_size' => 4, 'mime_type' => 'text/html']),
        'lookaside.fbsbx.com/*' => Http::sequence()->push('data')->push('data'),
    ]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->get($url)->assertStatus(502);
    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment');
    expect($response->streamedContent())->toBe('data');
});

test('incoming events create shared conversations idempotently and reopen only on newer messages', function () {
    inboxAccount();
    incomingInboxMessage('one', now()->subMinutes(2)->timestamp);
    incomingInboxMessage('one', now()->subMinutes(2)->timestamp);
    $this->assertDatabaseCount('inbox_conversations', 1);
    $this->assertDatabaseCount('inbox_messages', 1);
    DB::table('inbox_conversations')->update(['status' => 'closed']);
    incomingInboxMessage('old', now()->subMinutes(3)->timestamp);
    $this->assertDatabaseHas('inbox_conversations', ['status' => 'closed']);
    incomingInboxMessage('new', now()->subMinute()->timestamp);
    $this->assertDatabaseHas('inbox_conversations', ['status' => 'open', 'customer_phone' => '123456789']);
    $id = DB::table('inbox_conversations')->value('id');
    $this->actingAs(User::factory()->create(['type' => 'admin']))->get("/inbox/$id")->assertInertia(fn (Assert $page) => $page
        ->component('Inbox')->where('selected.customer_phone', '123456789')->where('windowOpen', true)
        ->has('messages.data', 3));
});

test('reply window is enforced and a repeated request does not send twice', function () {
    inboxAccount();
    $user = User::factory()->create(['type' => 'admin']);
    incomingInboxMessage('one', now()->subHours(23)->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'outgoing']]])]);
    $payload = ['body' => 'Reply', 'request_id' => (string) Str::uuid()];
    $this->actingAs($user)->post("/inbox/$id/messages", $payload)->assertSessionHasNoErrors();
    $this->post("/inbox/$id/messages", $payload)->assertSessionHasNoErrors();
    Http::assertSentCount(1);
    $this->assertDatabaseHas('inbox_messages', ['provider_id' => 'outgoing', 'status' => 'sent']);
    $this->assertDatabaseCount('credit_ledger', 0);
    DB::table('inbox_conversations')->where('id', $id)->update(['last_customer_at' => now()->subHours(24)]);
    $this->post("/inbox/$id/messages", ['body' => 'Too late', 'request_id' => (string) Str::uuid()])->assertSessionHasErrors('body');
    Http::assertSentCount(1);
});

test('assignment and internal notes require inbox access', function () {
    inboxAccount();
    incomingInboxMessage('one', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $admin = User::factory()->create(['type' => 'admin']);
    $other = User::factory()->create();
    $this->actingAs($other)->post("/inbox/$id/notes", ['body' => 'Private'])->assertForbidden();
    $this->actingAs($admin)->patch("/inbox/$id", ['status' => 'closed', 'assigned_to' => $other->id])->assertSessionHasErrors('assigned_to');
    $other->permissions()->create(['permission' => 'inbox.manage']);
    $this->patch("/inbox/$id", ['status' => 'closed', 'assigned_to' => $other->id])->assertSessionHasNoErrors();
    $this->post("/inbox/$id/notes", ['body' => 'Private'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('inbox_notes', ['conversation_id' => $id, 'body' => 'Private']);
    $this->get("/inbox/$id")->assertInertia(fn (Assert $page) => $page->has('notes.data', 1));
});

test('connection failures are recorded as uncertain and not resent', function () {
    inboxAccount();
    incomingInboxMessage('one', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    Http::fake(['graph.facebook.com/*' => Http::failedConnection()]);
    $payload = ['body' => 'Reply', 'request_id' => (string) Str::uuid()];
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/messages", $payload);
    $this->post("/inbox/$id/messages", $payload);
    Http::assertSentCount(1);
    $this->assertDatabaseHas('inbox_messages', ['request_id' => $payload['request_id'], 'status' => 'review']);
});

test('meta rejections and failed delivery statuses record a readable reason', function () {
    inboxAccount();
    incomingInboxMessage('one', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['error' => ['message' => '(#131030) Recipient phone number not in allowed list', 'code' => 131030]], 400)
        ->push(['messages' => [['id' => 'late']]])]);
    $payload = ['body' => 'Reply', 'request_id' => (string) Str::uuid()];
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/messages", $payload);
    $this->assertDatabaseHas('inbox_messages', [
        'request_id' => $payload['request_id'], 'status' => 'failed',
        'failure_reason' => '#131030 (#131030) Recipient phone number not in allowed list',
    ]);
    $this->get("/inbox/$id")->assertInertia(fn (Assert $page) => $page->where('messages.data.0.failure_reason', fn ($reason) => str_contains($reason, '131030')));

    $this->post("/inbox/$id/messages", ['body' => 'Again', 'request_id' => (string) Str::uuid()]);
    (new ProcessWhatsAppWebhook([
        'entry' => [['id' => '123', 'changes' => [[
            'field' => 'messages', 'value' => [
                'metadata' => ['phone_number_id' => '456'],
                'statuses' => [['id' => 'late', 'status' => 'failed', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '123456789',
                    'errors' => [['code' => 131047, 'title' => 'Re-engagement message']]]],
            ],
        ]]]],
    ], '123', '456'))->handle();
    $this->assertDatabaseHas('inbox_messages', ['provider_id' => 'late', 'status' => 'failed', 'failure_reason' => '#131047 Re-engagement message']);
});

test('recorded incoming events can be backfilled repeatedly', function () {
    inboxAccount();
    incomingInboxMessage('one', now()->timestamp);
    DB::table('inbox_conversations')->delete();
    $this->artisan('inbox:backfill')->assertSuccessful();
    $this->artisan('inbox:backfill')->assertSuccessful();
    $this->assertDatabaseCount('inbox_conversations', 1);
    $this->assertDatabaseCount('inbox_messages', 1);
});

test('delivery events reconcile replies even if they arrive before the send response', function () {
    inboxAccount();
    incomingInboxMessage('one', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    (new ProcessWhatsAppWebhook([
        'entry' => [['id' => '123', 'changes' => [[
            'field' => 'messages', 'value' => [
                'metadata' => ['phone_number_id' => '456'],
                'statuses' => [['id' => 'outgoing', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '123456789']],
            ],
        ]]]],
    ], '123', '456'))->handle();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'outgoing']]])]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/messages", [
        'body' => 'Reply', 'request_id' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('inbox_messages', ['provider_id' => 'outgoing', 'status' => 'delivered']);
});

test('assignment and incoming messages notify only the assigned inbox user once', function () {
    inboxAccount();
    incomingInboxMessage('first', now()->subMinute()->timestamp);
    $conversation = DB::table('inbox_conversations')->value('id');
    $admin = User::factory()->create(['type' => 'admin']);
    $assignee = User::factory()->create();
    $assignee->permissions()->create(['permission' => 'inbox.manage']);

    $this->actingAs($admin)->patch("/inbox/$conversation", ['status' => 'open', 'assigned_to' => $assignee->id])->assertSessionHasNoErrors();
    $this->patch("/inbox/$conversation", ['status' => 'open', 'assigned_to' => $assignee->id])->assertSessionHasNoErrors();
    incomingInboxMessage('second', now()->timestamp);
    incomingInboxMessage('second', now()->timestamp);

    expect($assignee->notifications()->where('type', InboxAlert::class)->count())->toBe(2);
    expect($admin->notifications()->where('type', InboxAlert::class)->count())->toBe(0);
    $assignee->permissions()->delete();
    incomingInboxMessage('third', now()->timestamp);
    expect($assignee->notifications()->where('type', InboxAlert::class)->count())->toBe(2);
});

test('inbox notifications require permission and can only be read by their recipient', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $user->permissions()->create(['permission' => 'inbox.manage']);
    $other->permissions()->create(['permission' => 'inbox.manage']);
    $user->notify(new InboxAlert(1, 'assigned'));
    $notification = $user->notifications()->firstOrFail();

    $this->get('/notifications')->assertRedirect('/login');
    $this->actingAs($other)->post("/notifications/{$notification->id}/read")->assertNotFound();
    $this->actingAs($user)->get('/notifications')->assertInertia(fn (Assert $page) => $page->has('notifications.data', 1));
    $this->post('/notifications/read-all')->assertRedirect();
    expect($user->notifications()->firstOrFail()->read_at)->not->toBeNull();
    $user->permissions()->delete();
    $this->get('/notifications')->assertForbidden();
    $this->post("/notifications/{$notification->id}/read")->assertForbidden();
});

test('dashboard inbox statistics require both dashboard and inbox permissions', function () {
    inboxAccount();
    incomingInboxMessage('dashboard', now()->timestamp);
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'dashboard.view']);
    $this->actingAs($user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('inboxStats', null));
    $user->permissions()->create(['permission' => 'inbox.manage']);
    $this->get('/dashboard?days=30')->assertInertia(fn (Assert $page) => $page
        ->where('days', 30)
        ->where('inboxStats.newConversations', 1)
        ->where('inboxStats.openConversations', 1)
        ->where('inboxStats.unassignedConversations', 1)
        ->where('inboxStats.incomingMessages', 1));
    $user->permissions()->where('permission', 'dashboard.view')->delete();
    $this->get('/dashboard')->assertForbidden();
});

test('dashboard reporting periods filter incoming messages and new conversations', function () {
    inboxAccount();
    incomingInboxMessage('older', now()->subDays(10)->timestamp);
    DB::table('inbox_conversations')->update(['created_at' => now()->subDays(10)]);
    incomingInboxMessage('recent', now()->subDay()->timestamp);
    $user = User::factory()->create(['type' => 'admin']);

    $this->actingAs($user)->get('/dashboard?days=7')->assertInertia(fn (Assert $page) => $page
        ->where('inboxStats.newConversations', 0)
        ->where('inboxStats.incomingMessages', 1));
    $this->get('/dashboard?days=30')->assertInertia(fn (Assert $page) => $page
        ->where('inboxStats.newConversations', 1)
        ->where('inboxStats.incomingMessages', 2));
    $this->get('/dashboard?days=8')->assertSessionHasErrors('days');
});
