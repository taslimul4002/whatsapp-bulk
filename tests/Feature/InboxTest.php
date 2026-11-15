<?php

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\User;
use App\Models\WhatsAppAccount;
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
