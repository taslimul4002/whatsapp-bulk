<?php

use App\Jobs\ProcessWhatsAppWebhook;
use App\Jobs\SendBroadcastRecipient;
use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Models\Workspace;
use App\Support\BillingService;
use App\Support\BroadcastService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function broadcastFixture(int $credits = 2): array
{
    $admin = User::factory()->create(['type' => 'admin']);
    $workspace = Workspace::factory()->create();
    $account = new WhatsAppAccount;
    $account->id = 1;
    $account->forceFill(['business_account_id' => '123', 'phone_number_id' => '456', 'api_version' => 'v22.0',
        'access_token' => 'token', 'app_secret' => 'secret', 'verify_token' => 'verify'])->save();
    $template = WhatsAppTemplate::factory()->create(['status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}']]]);
    $plan = DB::table('billing_plans')->insertGetId(['name' => 'Test', 'price_cents' => 100, 'credits' => $credits, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $purchase = DB::table('billing_purchases')->insertGetId([
        'workspace_id' => $workspace->id, 'plan_id' => $plan, 'plan_name' => 'Test', 'price_cents' => 100,
        'credits' => $credits, 'status' => 'paid', 'request_id' => (string) Str::uuid(), 'capture_request_id' => (string) Str::uuid(),
        'paypal_capture_id' => 'capture', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('credit_ledger')->insert(['workspace_id' => $workspace->id, 'purchase_id' => $purchase, 'type' => 'purchase', 'idempotency_key' => 'purchase:'.$purchase, 'credits' => $credits, 'created_at' => now()]);
    $data = ['request_id' => (string) Str::uuid(), 'name' => 'News', 'template_id' => $template->id, 'audience' => 'all',
        'classification_ids' => [], 'mapping' => ['name'], 'scheduled_at' => null];

    return [$admin, $workspace, $purchase, $data];
}

test('broadcasts require permission and workspace membership', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    $user = User::factory()->create();
    $this->get('/broadcasts')->assertRedirect('/login');
    $this->actingAs($user)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertForbidden();
    $user->permissions()->create(['permission' => 'broadcasts.manage']);
    $this->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertNotFound();
    $this->assertDatabaseCount('broadcasts', 0);
});

test('broadcast overview reports current recipient outcomes and refreshes without exposing other workspaces', function () {
    $this->freezeTime();
    [$admin, $workspace, $purchase, $data] = broadcastFixture(7);
    Contact::factory()->count(7)->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $data['scheduled_at'] = now()->addHour()->toIso8601String();
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $broadcast = DB::table('broadcasts')->first();
    $recipients = DB::table('broadcast_recipients')->orderBy('id')->get();
    $this->get("/workspaces/{$workspace->id}/broadcasts")->assertInertia(fn ($page) => $page
        ->where('broadcasts.data.0.delivery_rate', 0)
        ->where('broadcasts.data.0.read_rate', 0)
        ->where('broadcasts.data.0.overview_status', 'scheduled'));
    foreach (['pending', 'sending', 'sent', 'delivered', 'read', 'failed', 'review'] as $index => $status) {
        DB::table('broadcast_recipients')->where('id', $recipients[$index]->id)->update(['status' => $status]);
    }

    $otherWorkspace = Workspace::factory()->create();
    $other = (array) $broadcast;
    unset($other['id']);
    $other['workspace_id'] = $otherWorkspace->id;
    $other['request_id'] = (string) Str::uuid();
    DB::table('broadcasts')->insert($other);

    $url = "/workspaces/{$workspace->id}/broadcasts";
    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->has('broadcasts.data', 1)
        ->where('broadcasts.data.0.recipient_total', 7)
        ->where('broadcasts.data.0.recipient_counts.review', 1)
        ->where('broadcasts.data.0.recipient_counts.read', 1)
        ->where('broadcasts.data.0.delivery_rate', 28.6)
        ->where('broadcasts.data.0.read_rate', 14.3)
        ->where('broadcasts.data.0.overview_status', 'processing'));

    DB::table('broadcast_recipients')->where('id', $recipients[1]->id)->update(['status' => 'sent']);
    $this->get($url)->assertInertia(fn ($page) => $page->where('broadcasts.data.0.overview_status', 'scheduled'));
    DB::table('broadcasts')->where('id', $broadcast->id)->update(['scheduled_at' => now()->subMinute()]);
    DB::table('broadcast_recipients')->where('id', $recipients[2]->id)->update(['status' => 'read']);
    $version = $this->get($url)->viewData('page')['version'];
    $this->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'Broadcasts', 'X-Inertia-Partial-Data' => 'broadcasts'])
        ->assertOk()->assertJsonPath('props.broadcasts.data.0.overview_status', 'processing')
        ->assertJsonPath('props.broadcasts.data.0.delivery_rate', 42.9)
        ->assertJsonPath('props.broadcasts.data.0.read_rate', 28.6)
        ->assertJsonMissingPath('props.eligibleContacts');
    DB::table('broadcast_recipients')->where('id', $recipients[0]->id)->update(['status' => 'sent']);
    $this->get($url)->assertInertia(fn ($page) => $page->where('broadcasts.data.0.overview_status', 'review'));
    DB::table('broadcast_recipients')->where('id', $recipients[6]->id)->update(['status' => 'failed']);
    $this->get($url)->assertInertia(fn ($page) => $page->where('broadcasts.data.0.overview_status', 'completed'));
    DB::table('broadcast_recipients')->where('id', $recipients[6]->id)->update(['status' => 'unknown']);
    $this->get($url)->assertInertia(fn ($page) => $page->where('broadcasts.data.0.overview_status', 'unknown'));
});

test('broadcast overview handles a campaign with no recipients', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $broadcast = (array) DB::table('broadcasts')->first();
    unset($broadcast['id']);
    for ($i = 0; $i < 50; $i++) {
        $broadcast['request_id'] = (string) Str::uuid();
        DB::table('broadcasts')->insert($broadcast);
    }

    $this->get("/workspaces/{$workspace->id}/broadcasts")->assertInertia(fn ($page) => $page
        ->has('broadcasts.data', 50)
        ->where('broadcasts.data.0.recipient_total', 0)
        ->where('broadcasts.data.0.delivery_rate', null)
        ->where('broadcasts.data.0.read_rate', null)
        ->where('broadcasts.data.0.overview_status', 'empty'));
    $this->get("/workspaces/{$workspace->id}/broadcasts?page=2")->assertInertia(fn ($page) => $page
        ->has('broadcasts.data', 1)
        ->where('broadcasts.data.0.recipient_total', 1)
        ->where('broadcasts.data.0.recipient_counts.pending', 1));
});

test('broadcast activity requires permission and is workspace scoped', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    $secondAdmin = User::factory()->create(['type' => 'admin']);
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    $this->assertDatabaseHas('broadcast_activities', ['broadcast_id' => $recipient->broadcast_id, 'event' => 'created', 'actor_id' => $admin->id]);
    app(BroadcastService::class)->fail($recipient->id, 'Failure');
    app(BroadcastService::class)->fail($recipient->id, 'Failure');
    $this->assertDatabaseHas('broadcast_activities', ['recipient_id' => $recipient->id, 'from_status' => 'pending', 'to_status' => 'failed']);
    expect($admin->notifications()->count())->toBe(1);
    expect($admin->notifications()->first()->data['recipient_id'])->toBe($recipient->id);
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    expect($admin->notifications()->count())->toBe(2);
    expect($secondAdmin->notifications()->count())->toBe(2);
    $notification = $admin->unreadNotifications()->firstOrFail();
    $this->get('/activity')->assertOk()->assertInertia(fn ($page) => $page->has('activities.data', 2)->has('notifications.data', 2));
    $this->actingAs($secondAdmin)->post("/activity/notifications/{$notification->id}/read")->assertNotFound();
    $this->actingAs($admin)->post("/activity/notifications/{$notification->id}/read")->assertRedirect();
    expect($admin->notifications()->whereKey($notification->id)->first()->read_at)->not->toBeNull();
    $user = User::factory()->create();
    $this->actingAs($user)->get('/activity')->assertForbidden();

    $otherWorkspace = Workspace::factory()->create();
    $otherBroadcast = (array) DB::table('broadcasts')->where('id', $recipient->broadcast_id)->first();
    unset($otherBroadcast['id']);
    $otherBroadcast['workspace_id'] = $otherWorkspace->id;
    $otherBroadcast['request_id'] = (string) Str::uuid();
    $otherBroadcast['name'] = 'Private campaign';
    $otherBroadcastId = DB::table('broadcasts')->insertGetId($otherBroadcast);
    DB::table('broadcast_activities')->insert([
        'broadcast_id' => $otherBroadcastId,
        'event' => 'created',
        'created_at' => now(),
    ]);
    $user->permissions()->create(['permission' => Permissions::BroadcastActivity]);
    $user->workspaces()->attach($workspace->id);
    $this->actingAs($user)->get('/activity')->assertOk()->assertInertia(fn ($page) => $page
        ->where('canViewBroadcasts', false)
        ->has('activities.data', 2)
        ->has('notifications.data', 0)
        ->where('activities.data.0.broadcast_name', 'News')
        ->where('activities.data.1.broadcast_name', 'News'));

    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasNoErrors();
    $this->assertDatabaseHas('broadcast_activities', ['recipient_id' => $recipient->id, 'from_status' => 'failed', 'to_status' => 'pending', 'actor_id' => $admin->id]);
    Queue::fake();
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    expect($admin->notifications()->count())->toBe(2);
    app(BroadcastService::class)->transition($recipient->id, 2, 0, 'pending', 'sent');
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    expect($admin->notifications()->count())->toBe(3);
});

test('broadcast activity permission is available to assign in user management', function () {
    $admin = User::factory()->create(['type' => 'admin']);
    $this->actingAs($admin)->get('/users')->assertOk()->assertInertia(fn ($page) => $page
        ->where('availablePermissions', Permissions::All));

    $this->post('/users', [
        'name' => 'Activity Viewer',
        'email' => 'activity-viewer@example.com',
        'password' => 'ValidPassword1!',
        'password_confirmation' => 'ValidPassword1!',
        'type' => 'user',
        'permissions' => [Permissions::BroadcastActivity],
        'workspaces' => [],
    ])->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'activity-viewer@example.com')->firstOrFail();
    $this->assertDatabaseHas('user_permissions', [
        'user_id' => $user->id,
        'permission' => Permissions::BroadcastActivity,
    ]);
});

test('inbox notifications and broadcast activity use separate permissions', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get('/notifications')->assertForbidden();
    $this->get('/activity')->assertForbidden();

    $user->permissions()->create(['permission' => Permissions::Inbox]);
    $this->get('/notifications')->assertOk()->assertInertia(fn ($page) => $page->component('Notifications'));
    $this->get('/activity')->assertForbidden();

    $user->permissions()->delete();
    $user->permissions()->create(['permission' => Permissions::BroadcastActivity]);
    $this->get('/activity')->assertOk()->assertInertia(fn ($page) => $page->component('BroadcastActivity'));
    $this->get('/notifications')->assertForbidden();
});

test('completion waits for all recipients including uncertain sends and records send transitions', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->count(2)->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipients = DB::table('broadcast_recipients')->orderBy('id')->get();
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.activity']]])]);
    (new SendBroadcastRecipient($recipients[0]->id))->handle(app(BroadcastService::class));
    $this->assertDatabaseHas('broadcast_activities', ['recipient_id' => $recipients[0]->id, 'from_status' => 'pending', 'to_status' => 'sending']);
    $this->assertDatabaseHas('broadcast_activities', ['recipient_id' => $recipients[0]->id, 'from_status' => 'sending', 'to_status' => 'sent']);
    Queue::fake();
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    expect($admin->notifications()->count())->toBe(0);
    app(BroadcastService::class)->transition($recipients[1]->id, 1, 0, 'pending', 'review');
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    expect($admin->notifications()->count())->toBe(0);
    app(BroadcastService::class)->transition($recipients[1]->id, 1, 0, 'review', 'sent');
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    expect($admin->notifications()->count())->toBe(1);
});

test('administrator dashboard and csv report include workspace recipient statuses', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();

    $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
        ->where('workspaces.0.id', $workspace->id)
        ->where('workspaces.0.broadcasts', 1)
        ->where('statuses.0.status', 'pending')
        ->where('statuses.0.total', 1));
    $this->get('/dashboard/recipients.csv')->assertOk()
        ->assertStreamedContent("workspace_id,broadcast_id,recipient_id,status\n{$workspace->id},{$recipient->broadcast_id},{$recipient->id},pending\n");
});

test('global dashboard reporting is unavailable to non administrators', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'dashboard.view']);
    $this->actingAs($user)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
        ->where('workspaces', [])->where('statuses', []));
    $this->get('/dashboard/recipients.csv')->assertForbidden();
    auth()->logout();
    $this->get('/dashboard/recipients.csv')->assertRedirect('/login');
});

test('creation reserves one credit per opted-in recipient and is idempotent', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true, 'name' => 'Alice']);
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => false]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $this->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('broadcasts', 1);
    $this->assertDatabaseCount('broadcast_recipients', 1);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
    expect(json_decode(DB::table('broadcast_recipients')->value('components'), true)[0]['parameters'][0]['text'])->toBe('Alice');
});

test('insufficient credits roll back the broadcast', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture(1);
    Contact::factory()->count(2)->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasErrors('audience');
    $this->assertDatabaseCount('broadcasts', 0);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('duplicate jobs send once and a failed delivery refunds once', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    Http::assertSentCount(1);
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'sent', 'message_id' => 'wamid.1']);
    app(BroadcastService::class)->fail($recipient->id, 'Rejected');
    app(BroadcastService::class)->fail($recipient->id, 'Rejected');
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
    $this->post("/workspaces/{$workspace->id}/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasNoErrors();
    $this->post("/workspaces/{$workspace->id}/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasErrors('retry');
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('uncertain send outcomes are held without retrying or refunding', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::failedConnection()]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    Http::assertSentCount(1);
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'review']);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
    $this->post("/workspaces/{$workspace->id}/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasErrors('retry');
});

test('the account limit prevents more than sixty attempts in a rolling minute', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->count(2)->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipients = DB::table('broadcast_recipients')->orderBy('id')->get();
    for ($i = 0; $i < 59; $i++) {
        DB::table('broadcast_send_attempts')->insert(['phone_number_id' => '456', 'created_at' => now()]);
    }
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.limit']]])]);
    (new SendBroadcastRecipient($recipients[0]->id))->handle(app(BroadcastService::class));
    (new SendBroadcastRecipient($recipients[1]->id))->handle(app(BroadcastService::class));
    Http::assertSentCount(1);
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipients[0]->id, 'status' => 'sent']);
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipients[1]->id, 'status' => 'pending']);
});

test('reserved credits remain reserved across expiry and cannot be refunded as a purchase', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $this->post("/settings/billing/purchases/{$purchase}/refund")->assertStatus(409);
    DB::table('billing_purchases')->where('id', $purchase)->update(['expires_at' => now()->subSecond()]);
    app(BillingService::class)->expire($purchase);
    $recipient = DB::table('broadcast_recipients')->first();
    app(BroadcastService::class)->fail($recipient->id, 'Failed');
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(0);
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $recipient->id, 'balance' => 1]);
    $this->get('/settings/billing')->assertInertia(fn ($page) => $page->where('balances.0.credits', 1));
    $this->post("/workspaces/{$workspace->id}/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasNoErrors();
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $recipient->id, 'balance' => 0]);
    app(BroadcastService::class)->fail($recipient->id, 'Failed again');
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $recipient->id, 'balance' => 1]);
});

test('scheduled recipients are not sent early and opted out recipients are refunded', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $data['scheduled_at'] = now()->addHour()->toIso8601String();
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake();
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    Http::assertNothingSent();
    $contact->update(['opted_in' => false]);
    $this->travel(61)->minutes();
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'failed']);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
});

test('failed webhook delivery is refunded and later delivery reverses the refund only once', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.2']]])]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    $event = ['business_account_id' => '123', 'phone_number_id' => '456', 'type' => 'status', 'message_id' => 'wamid.2',
        'status' => 'failed', 'event_timestamp' => '100', 'payload' => '{}', 'context' => '{}', 'created_at' => now(), 'updated_at' => now()];
    DB::table('whatsapp_events')->insert(['event_key' => str_repeat('a', 64), ...$event]);
    $service = app(BroadcastService::class);
    $service->reconcile('wamid.2', '456');
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
    DB::table('whatsapp_events')->insert(['event_key' => str_repeat('b', 64), ...$event, 'status' => 'delivered']);
    $service->reconcile('wamid.2', '456');
    $service->reconcile('wamid.2', '456');
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'delivered']);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('review resolution requires an administrator and a waiting period', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::failedConnection()]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    $url = "/workspaces/{$workspace->id}/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/resolve";
    $this->post($url, ['outcome' => 'failed'])->assertSessionHasErrors('outcome');
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'broadcasts.manage']);
    $user->workspaces()->attach($workspace);
    $this->actingAs($user)->post($url, ['outcome' => 'failed'])->assertForbidden();
    $this->travel(3)->minutes();
    $this->actingAs($admin)->post($url, ['outcome' => 'failed'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'failed', 'reviewed_by' => $admin->id]);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
});

test('audiences are scoped to workspace groups and only opted-in contacts', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture(3);
    $otherWorkspace = Workspace::factory()->create();
    $group = $workspace->contactGroups()->create(['name' => 'Selected']);
    $foreign = $otherWorkspace->contactGroups()->create(['name' => 'Other']);
    $selected = Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $selected->groups()->attach($group);
    $optedOut = Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => false]);
    $optedOut->groups()->attach($group);
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $data['audience'] = 'groups';
    $data['classification_ids'] = [$foreign->id];
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasErrors('classification_ids');
    $data['classification_ids'] = [$group->id];
    $this->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('broadcast_recipients', 1);
    $this->assertDatabaseHas('broadcast_recipients', ['contact_id' => $selected->id]);
    $this->get("/workspaces/{$workspace->id}/broadcasts")->assertOk()
        ->assertInertia(fn ($page) => $page->component('Broadcasts')->has('eligibleContacts', 2));
});

test('scheduler dispatches only due recipients and webhook events update reports', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $data['scheduled_at'] = now()->addHour()->toIso8601String();
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Queue::fake();
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    Queue::assertNothingPushed();
    $this->travel(61)->minutes();
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    Queue::assertPushed(SendBroadcastRecipient::class, fn ($job) => $job->recipientId === $recipient->id);
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.3']]])]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    $payload = ['entry' => [['id' => '123', 'changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => '456'], 'statuses' => [['id' => 'wamid.3', 'status' => 'read', 'timestamp' => '123', 'recipient_id' => ltrim($recipient->phone, '+')]],
    ]]]]]];
    (new ProcessWhatsAppWebhook($payload, '123', '456'))->handle();
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'read']);
    $this->get("/workspaces/{$workspace->id}/broadcasts/{$recipient->broadcast_id}")->assertOk()
        ->assertInertia(fn ($page) => $page->component('BroadcastReport')->where('recipients.data.0.status', 'read'));
});

test('rate limit responses are delayed and retried at most three times', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::response(['error' => 'rate limit'], 429)]);
    $job = new SendBroadcastRecipient($recipient->id);
    $job->handle(app(BroadcastService::class));
    $job->handle(app(BroadcastService::class));
    Http::assertSentCount(1);
    $this->travel(3)->minutes();
    $job->handle(app(BroadcastService::class));
    $this->travel(3)->minutes();
    $job->handle(app(BroadcastService::class));
    Http::assertSentCount(3);
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'failed', 'attempts' => 3]);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
});

test('a late response from an earlier attempt cannot fail a newer reservation', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(function () use ($recipient, $workspace) {
        DB::table('broadcast_recipients')->where('id', $recipient->id)->update(['status' => 'review']);
        app(BroadcastService::class)->fail($recipient->id, 'Confirmed not sent');
        app(BroadcastService::class)->retry($workspace, $recipient->id);
        DB::table('broadcast_recipients')->where('id', $recipient->id)->update(['status' => 'sending', 'attempts' => 1]);

        return Http::response(['error' => 'rejected'], 400);
    });
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'sending', 'cycle' => 2]);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('interrupted sending is marked for review rather than resent', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    DB::table('broadcast_recipients')->where('id', $recipient->id)->update(['status' => 'sending', 'attempted_at' => now()->subMinutes(3)]);
    Queue::fake();
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    Queue::assertNothingPushed();
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'review']);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('queue worker marks an unexpected send exception for review without refunding or resending', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    DB::table('broadcast_recipients')->where('id', $recipient->id)->update(['components' => 'not-json']);
    config(['queue.default' => 'database']);
    Http::preventStrayRequests();
    SendBroadcastRecipient::dispatch($recipient->id);

    $this->artisan('queue:work', ['--once' => true, '--no-interaction' => true])->assertSuccessful();

    $this->assertDatabaseHas('broadcast_recipients', [
        'id' => $recipient->id,
        'status' => 'review',
        'attempts' => 1,
        'error' => 'The send job failed before delivery could be confirmed.',
    ]);
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 1);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('external purchase refunds stop pending sends and do not restore spendable credits', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    app(BillingService::class)->recordRefund($purchase, 'external-refund', 100, true);
    Http::fake();
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    Http::assertNothingSent();
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'failed']);
    $this->assertDatabaseHas('billing_purchases', ['id' => $purchase, 'status' => 'review']);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(0);
});

test('active global opt-outs block sends even if a contact is incorrectly still opted in', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    DB::table('contact_opt_outs')->insert([
        'phone' => $contact->phone, 'opted_out_at' => now(), 'opted_in_at' => null,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Http::preventStrayRequests();

    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));

    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'failed']);
    $this->assertDatabaseHas('contacts', ['id' => $contact->id, 'opted_in' => true]);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
});

test('a template without variables is sent without an empty components array', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture();
    WhatsAppTemplate::query()->whereKey($data['template_id'])->update(['components' => [['type' => 'BODY', 'text' => 'Hello']]]);
    $data['mapping'] = [];
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.static']]])]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    Http::assertSent(fn ($request) => ! array_key_exists('components', $request['template']));
});

test('a late delivery reverses an expired refund even if its credit was reused', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture(1);
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.late']]])]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    DB::table('billing_purchases')->where('id', $purchase)->update(['expires_at' => now()->subSecond()]);
    app(BroadcastService::class)->fail($recipient->id, 'Delivery failed');
    $data['request_id'] = (string) Str::uuid();
    $this->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $recipient->id, 'balance' => 0]);
    DB::table('whatsapp_events')->insert([
        'event_key' => str_repeat('c', 64), 'business_account_id' => '123', 'phone_number_id' => '456',
        'type' => 'status', 'message_id' => 'wamid.late', 'status' => 'delivered', 'event_timestamp' => '123',
        'payload' => '{}', 'context' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(BroadcastService::class)->reconcile('wamid.late', '456');
    app(BroadcastService::class)->reconcile('wamid.late', '456');
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $recipient->id, 'balance' => -1]);
    $data['request_id'] = (string) Str::uuid();
    $this->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasErrors('audience');
    app(BillingService::class)->recordRefund($purchase, 'late-external-refund', 100, true);
    $this->get('/settings/billing')->assertInertia(fn ($page) => $page->where('balances.0.credits', -1));
});

test('external payment refunds revoke reusable expired credits', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture(1);
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    DB::table('billing_purchases')->where('id', $purchase)->update(['expires_at' => now()->subSecond()]);
    app(BroadcastService::class)->fail($recipient->id, 'Failed');
    app(BillingService::class)->recordRefund($purchase, 'expired-external-refund', 100, true);
    $this->post("/workspaces/{$workspace->id}/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasErrors('retry');
    $this->get('/settings/billing')->assertInertia(fn ($page) => $page->has('balances', 0));
});

test('a reused credit is charged once if a failed delivery is later confirmed', function () {
    [$admin, $workspace, $purchase, $data] = broadcastFixture(1);
    Contact::factory()->create(['workspace_id' => $workspace->id, 'opted_in' => true]);
    $this->actingAs($admin)->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $original = DB::table('broadcast_recipients')->first();
    DB::table('billing_purchases')->where('id', $purchase)->update(['expires_at' => now()->subSecond()]);
    app(BroadcastService::class)->fail($original->id, 'Failed');
    $data['request_id'] = (string) Str::uuid();
    $this->post("/workspaces/{$workspace->id}/broadcasts", $data)->assertSessionHasNoErrors();
    $next = DB::table('broadcast_recipients')->where('id', '!=', $original->id)->first();
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.reused']]])]);
    (new SendBroadcastRecipient($next->id))->handle(app(BroadcastService::class));
    app(BroadcastService::class)->fail($next->id, 'Failed again');
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $original->id, 'balance' => 1]);
    DB::table('whatsapp_events')->insert([
        'event_key' => str_repeat('d', 64), 'business_account_id' => '123', 'phone_number_id' => '456',
        'type' => 'status', 'message_id' => 'wamid.reused', 'status' => 'read', 'event_timestamp' => '123',
        'payload' => '{}', 'context' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(BroadcastService::class)->reconcile('wamid.reused', '456');
    app(BroadcastService::class)->reconcile('wamid.reused', '456');
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $original->id, 'balance' => 0]);
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $next->id, 'status' => 'read']);
});
