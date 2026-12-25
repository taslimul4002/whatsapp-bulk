<?php

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Contact;
use App\Models\ContactTag;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Notifications\InboxAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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

test('contact matches are global and require contacts permission', function () {
    inboxAccount();
    incomingInboxMessage('one', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $contact = Contact::factory()->create(['phone' => '+123456789', 'name' => 'Visible']);
    $tag = ContactTag::factory()->create(['name' => 'VIP']);
    $contact->tags()->attach($tag);
    $user = User::factory()->create();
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
        'lookaside.fbsbx.com/*' => Http::sequence()->push('data')->push('data'),
    ]);
    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->streamedContent())->toBe('data');
    $download = $this->get($url.'?download=1')->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($download->headers->get('Content-Disposition'))->toBe('attachment; filename="media-'.$message.'.png"')
        ->and($download->streamedContent())->toBe('data');
    $this->get("/inbox/$conversation/media/999")->assertNotFound();
    Http::assertSentCount(4);
});

test('conversations can be marked pending and filtered by pending status', function () {
    inboxAccount();
    incomingInboxMessage('pending-one', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->patch("/inbox/$id", ['status' => 'pending', 'assigned_to' => null])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('inbox_conversations', ['id' => $id, 'status' => 'pending']);
    $this->get('/inbox?status=pending')->assertInertia(fn (Assert $page) => $page
        ->has('conversations.data', 1)->where('conversations.data.0.status', 'pending'));
    $this->get('/inbox?status=open')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));
    incomingInboxMessage('pending-two', now()->timestamp);
    $this->assertDatabaseHas('inbox_conversations', ['id' => $id, 'status' => 'open']);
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
                    'type' => 'document', 'document' => ['id' => '12345', 'filename' => '../../Quarterly Report.pdf']]],
            ],
        ]]]],
    ], '123', '456'))->handle();
    $conversation = DB::table('inbox_conversations')->value('id');
    $message = DB::table('inbox_messages')->value('id');
    $url = "/inbox/$conversation/media/$message";
    $this->actingAs(User::factory()->create(['type' => 'admin']))->get("/inbox/$conversation")->assertInertia(fn (Assert $page) => $page
        ->where('messages.data.0.media_name', 'Quarterly Report.pdf')
        ->missing('messages.data.0.provider_id'));
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/*' => Http::sequence()
            ->push(['url' => 'https://lookaside.fbsbx.com/media/12345', 'file_size' => 5, 'mime_type' => 'text/html'])
            ->push(['url' => 'https://lookaside.fbsbx.com/media/12345', 'file_size' => 4, 'mime_type' => 'text/html'])
            ->push(['url' => 'https://lookaside.fbsbx.com/media/12345', 'file_size' => 4, 'mime_type' => 'application/pdf']),
        'lookaside.fbsbx.com/*' => Http::sequence()->push('data')->push('data')->push('data'),
    ]);
    $this->get($url)->assertStatus(502);
    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment');
    expect($response->streamedContent())->toBe('data');
    $pdf = $this->get($url.'?download=1')->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    expect($pdf->headers->get('Content-Disposition'))->toBe('attachment; filename="media-'.$message.'.pdf"')
        ->and($pdf->streamedContent())->toBe('data');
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

test('approved templates render substituted content and send outside the reply window exactly once', function () {
    inboxAccount();
    incomingInboxMessage('template-incoming', now()->subDays(2)->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $template = WhatsAppTemplate::factory()->create(['status' => 'APPROVED', 'components' => [
        ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hello {{1}}'],
        ['type' => 'BODY', 'text' => 'Order {{1}} for {{2}}'],
        ['type' => 'FOOTER', 'text' => 'Thank you'],
    ]]);
    $payload = ['request_id' => (string) Str::uuid(), 'template_id' => $template->id,
        'values' => ['header' => ['Alice'], 'body' => ['A-1', 'Alice']]];
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'template-out']]])]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/templates", $payload)->assertSessionHasNoErrors();
    $this->post("/inbox/$id/templates", $payload)->assertSessionHasNoErrors();
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['type'] === 'template'
        && $request['template']['components'][1]['parameters'][0]['text'] === 'A-1');
    $this->assertDatabaseHas('inbox_messages', ['type' => 'template', 'body' => "Hello Alice\nOrder A-1 for Alice\nThank you", 'status' => 'sent']);
    $this->assertDatabaseCount('credit_ledger', 0);
    $payload['values']['body'][0] = 'different';
    $this->post("/inbox/$id/templates", $payload)->assertSessionHasErrors('template_id');
});

test('template sends reject unavailable templates, missing variables and opted out recipients', function () {
    inboxAccount();
    incomingInboxMessage('template-validation', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $template = WhatsAppTemplate::factory()->create(['status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}']]]);
    $payload = ['request_id' => (string) Str::uuid(), 'template_id' => $template->id, 'values' => ['header' => [], 'body' => []]];
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/templates", $payload)->assertSessionHasErrors('values');
    $payload['values']['body'] = ['Alice'];
    $template->update(['status' => 'PAUSED']);
    $this->post("/inbox/$id/templates", $payload)->assertSessionHasErrors('template_id');
    $template->update(['status' => 'APPROVED']);
    DB::table('contact_opt_outs')->insert(['phone' => '+123456789', 'opted_out_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $this->post("/inbox/$id/templates", $payload)->assertSessionHasErrors('template_id');
    Http::assertNothingSent();
});

test('named template variables and dynamic URL buttons are rendered and sent correctly', function () {
    inboxAccount();
    incomingInboxMessage('named-template', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $template = WhatsAppTemplate::factory()->create(['status' => 'APPROVED', 'components' => [
        ['type' => 'BODY', 'text' => 'Hello {{name}}, order {{order}}'],
        ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'View order', 'url' => 'https://example.test/{{code}}']]],
    ]]);
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'named-out']]])]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/templates", [
        'request_id' => (string) Str::uuid(), 'template_id' => $template->id,
        'values' => ['header' => [], 'body' => ['{{order}}', '123'], 'buttons' => ['a/b']],
    ])->assertSessionHasNoErrors();
    Http::assertSent(fn ($request) => $request['template']['components'][0]['parameters'][0]['parameter_name'] === 'name'
        && $request['template']['components'][1]['parameters'][0]['parameter_name'] === 'code'
        && $request['template']['components'][1]['parameters'][0]['text'] === 'a%2Fb');
    $this->assertDatabaseHas('inbox_messages', ['provider_id' => 'named-out', 'body' => "Hello {{order}}, order 123\nView order"]);
});

test('attachments upload once and remain available through authenticated private media routes', function () {
    inboxAccount();
    incomingInboxMessage('media-incoming', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $disk = 'inbox-'.Str::uuid();
    Storage::fake($disk);
    Storage::set('local', Storage::disk($disk));
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII=');
    $file = UploadedFile::fake()->createWithContent('photo.png', $png);
    $payload = ['request_id' => (string) Str::uuid(), 'body' => 'Caption', 'file' => $file];
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/*/media' => Http::response(['id' => '12345']),
        'graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'media-out']]]),
    ]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/media", $payload)->assertSessionHasNoErrors();
    $this->post("/inbox/$id/media", $payload)->assertSessionHasNoErrors();
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/messages')
        && $request['type'] === 'image' && $request['image']['id'] === '12345' && $request['image']['caption'] === 'Caption');
    $message = DB::table('inbox_messages')->where('provider_id', 'media-out')->first();
    expect($message->status)->toBe('sent')->and(Storage::disk($disk)->exists($message->media_path))->toBeTrue();
    $response = $this->get("/inbox/$id/media/{$message->id}")->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($response->streamedContent())->toBe($png);
    $this->get("/inbox/999999/media/{$message->id}")->assertNotFound();
    $download = $this->get("/inbox/$id/media/{$message->id}?download=1")->assertOk();
    expect($download->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($download->streamedContent())->toBe($png);
    $this->actingAs(User::factory()->create())->get("/inbox/$id/media/{$message->id}")->assertForbidden();
    Storage::disk($disk)->deleteDirectory('inbox-media');
    rmdir(Storage::disk($disk)->path(''));
});

test('unsupported attachments are rejected before creating a send', function () {
    inboxAccount();
    incomingInboxMessage('bad-media', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/media", [
        'request_id' => (string) Str::uuid(),
        'file' => UploadedFile::fake()->createWithContent('script.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
    ])->assertSessionHasErrors('file');
    Http::assertNothingSent();
    $this->assertDatabaseCount('inbox_messages', 1);
});

test('an uncertain template delivery is recorded and never automatically sent again', function () {
    inboxAccount();
    incomingInboxMessage('template-uncertain', now()->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $template = WhatsAppTemplate::factory()->create(['status' => 'APPROVED']);
    $payload = ['request_id' => (string) Str::uuid(), 'template_id' => $template->id, 'values' => ['header' => [], 'body' => []]];
    Http::fake(['graph.facebook.com/*/messages' => Http::failedConnection()]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/templates", $payload)->assertSessionHasNoErrors();
    $this->post("/inbox/$id/templates", $payload)->assertSessionHasNoErrors();
    Http::assertSentCount(1);
    $this->assertDatabaseHas('inbox_messages', ['request_id' => $payload['request_id'], 'type' => 'template', 'status' => 'review']);
});

test('media header templates can be sent outside the reply window with no variables', function () {
    inboxAccount();
    incomingInboxMessage('template-media-incoming', now()->subDays(2)->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $template = WhatsAppTemplate::factory()->create(['status' => 'APPROVED', 'components' => [
        ['type' => 'HEADER', 'format' => 'IMAGE'],
        ['type' => 'BODY', 'text' => 'Welcome'],
    ]]);
    $disk = 'inbox-'.Str::uuid();
    Storage::fake($disk);
    Storage::set('local', Storage::disk($disk));
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII=');
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/*/media' => Http::response(['id' => '45678']),
        'graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'template-media-out']]]),
    ]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/templates", [
        'request_id' => (string) Str::uuid(), 'template_id' => $template->id,
        'file' => UploadedFile::fake()->createWithContent('welcome.png', $png),
    ])->assertSessionHasNoErrors();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/messages')
        && $request['template']['components'][0]['parameters'][0]['image']['id'] === '45678');
    $message = DB::table('inbox_messages')->where('provider_id', 'template-media-out')->first();
    expect($message->body)->toBe('Welcome');
    $response = $this->get("/inbox/$id/media/{$message->id}")->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($response->streamedContent())->toBe($png);
    Storage::disk($disk)->deleteDirectory('inbox-media');
    rmdir(Storage::disk($disk)->path(''));
});

test('attachments respect the reply window and upload failures are not resent', function () {
    inboxAccount();
    incomingInboxMessage('media-failure', now()->subDays(2)->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $disk = 'inbox-'.Str::uuid();
    Storage::fake($disk);
    Storage::set('local', Storage::disk($disk));
    $payload = ['request_id' => (string) Str::uuid(), 'file' => UploadedFile::fake()->createWithContent('notes.txt', 'Hello')];
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*/media' => Http::response(['error' => ['message' => 'failed']], 400)]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/inbox/$id/media", $payload)->assertSessionHasErrors('body');
    Http::assertNothingSent();
    DB::table('inbox_conversations')->where('id', $id)->update(['last_customer_at' => now()]);
    $this->post("/inbox/$id/media", $payload)->assertSessionHasNoErrors();
    $this->post("/inbox/$id/media", $payload)->assertSessionHasNoErrors();
    Http::assertSentCount(1);
    $this->assertDatabaseHas('inbox_messages', ['request_id' => $payload['request_id'], 'status' => 'failed', 'failure_reason' => 'inbox.upload_failed']);
    Storage::disk($disk)->deleteDirectory('inbox-media');
    rmdir(Storage::disk($disk)->path(''));
});

test('conversation views identify waiting and closing reply windows', function () {
    inboxAccount();
    incomingInboxMessage('filter-message', now()->subHours(23)->subMinutes(30)->timestamp);
    $id = DB::table('inbox_conversations')->value('id');
    $this->actingAs(User::factory()->create(['type' => 'admin']))->get('/inbox?view=waiting')
        ->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1));
    $this->get('/inbox?view=closing')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1));
    Http::fake(['graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'filter-out']]])]);
    $this->post("/inbox/$id/messages", ['body' => 'Reply', 'request_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
    $this->get('/inbox?view=waiting')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));
});

test('new conversations require contacts access and an opted in contact', function () {
    inboxAccount();
    $contact = Contact::factory()->create(['phone' => '+123456789', 'opted_in' => false]);
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'inbox.manage']);
    $this->actingAs($user)->get('/inbox/contacts')->assertForbidden();
    $this->post('/inbox/conversations', ['contact_id' => $contact->id])->assertForbidden();
    $user->permissions()->create(['permission' => 'contacts.view']);
    $this->post('/inbox/conversations', ['contact_id' => $contact->id])->assertSessionHasErrors('contact_id');
    $contact->update(['opted_in' => true]);
    $this->post('/inbox/conversations', ['contact_id' => $contact->id])->assertSessionHasNoErrors();
    $this->post('/inbox/conversations', ['contact_id' => $contact->id])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('inbox_conversations', 1);
    $contact->update(['opted_in' => false]);
    $this->post('/inbox/conversations', ['contact_id' => $contact->id])->assertSessionHasNoErrors();
    $this->get('/inbox/contacts?search=123456')->assertJsonCount(1, 'data');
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

test('dashboard message activity groups both directions within the selected period', function () {
    $this->travelTo(now()->startOfDay()->addHours(12));
    inboxAccount();
    incomingInboxMessage('recent-activity', now()->subDay()->timestamp);
    $conversation = DB::table('inbox_conversations')->first();
    DB::table('inbox_messages')->insert([
        ['conversation_id' => $conversation->id, 'direction' => 'out', 'type' => 'text', 'status' => 'sent', 'occurred_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()],
        ['conversation_id' => $conversation->id, 'direction' => 'out', 'type' => 'text', 'status' => 'sent', 'occurred_at' => now()->subDays(8), 'created_at' => now(), 'updated_at' => now()],
        ['conversation_id' => $conversation->id, 'direction' => 'in', 'type' => 'text', 'status' => 'received', 'occurred_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()],
    ]);
    $user = User::factory()->create();
    $user->permissions()->createMany([['permission' => 'dashboard.view'], ['permission' => 'inbox.manage']]);

    $this->actingAs($user)->get('/dashboard?days=7')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('inboxStats.incomingMessages', 1)
        ->where('inboxStats.outgoingMessages', 1)
        ->has('inboxStats.activity', 8)
        ->where('inboxStats.activity.6.date', now()->subDay()->toDateString())
        ->where('inboxStats.activity.6.incoming', 1)
        ->where('inboxStats.activity.6.outgoing', 1)
        ->where('inboxStats.activity.7.incoming', 0));
});

test('dashboard reply queue and closing windows use open conversations and inbox permissions', function () {
    $this->travelTo(now()->startOfDay()->addHours(12));
    $createConversation = function (string $phone, $lastCustomerAt, string $status = 'open', bool $replied = false): int {
        $id = DB::table('inbox_conversations')->insertGetId([
            'business_account_id' => '123', 'phone_number_id' => '456', 'customer_phone' => $phone,
            'status' => $status, 'last_customer_at' => $lastCustomerAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inbox_messages')->insert([
            'conversation_id' => $id, 'direction' => 'in', 'type' => 'text', 'status' => 'received',
            'occurred_at' => $lastCustomerAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($replied) {
            DB::table('inbox_messages')->insert([
                'conversation_id' => $id, 'direction' => 'out', 'type' => 'text', 'status' => 'sent',
                'occurred_at' => $lastCustomerAt->copy()->addMinute(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    };
    $oldest = $createConversation('100', now()->subHours(24));
    $middle = $createConversation('101', now()->subHours(23)->subMinutes(30));
    $newest = $createConversation('102', now()->subHours(23));
    $createConversation('103', now()->subHours(23)->subMinutes(30), replied: true);
    $createConversation('104', now()->subHours(23)->subMinutes(30), status: 'closed');
    $createConversation('105', now()->subHours(22));
    $createConversation('106', now()->subHours(21));
    $createConversation('107', now()->subHours(20));
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'dashboard.view']);

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('inboxStats', null));
    $user->permissions()->create(['permission' => 'inbox.manage']);
    $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('inboxStats.waitingCount', 6)
        ->where('inboxStats.closingCount', 3)
        ->has('inboxStats.waitingConversations', 5)
        ->where('inboxStats.waitingConversations.0.id', $oldest)
        ->where('inboxStats.waitingConversations.1.id', $middle)
        ->where('inboxStats.waitingConversations.2.id', $newest));
});
