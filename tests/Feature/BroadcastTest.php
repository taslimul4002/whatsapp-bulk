<?php

use App\Jobs\ProcessWhatsAppWebhook;
use App\Jobs\SendBroadcastRecipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Support\BillingService;
use App\Support\BroadcastService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function broadcastFixture(int $credits = 2): array
{
    $admin = User::factory()->create(['type' => 'admin']);
    $account = new WhatsAppAccount;
    $account->id = 1;
    $account->forceFill(['business_account_id' => '123', 'phone_number_id' => '456', 'api_version' => 'v22.0',
        'access_token' => 'token', 'app_secret' => 'secret', 'verify_token' => 'verify'])->save();
    $template = WhatsAppTemplate::factory()->create(['status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}']]]);
    $plan = DB::table('billing_plans')->insertGetId(['name' => 'Test', 'price_cents' => 100, 'credits' => $credits, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $purchase = DB::table('billing_purchases')->insertGetId([
        'plan_id' => $plan, 'plan_name' => 'Test', 'price_cents' => 100,
        'credits' => $credits, 'status' => 'paid', 'request_id' => (string) Str::uuid(), 'capture_request_id' => (string) Str::uuid(),
        'paypal_capture_id' => 'capture', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('credit_ledger')->insert(['purchase_id' => $purchase, 'type' => 'purchase', 'idempotency_key' => 'purchase:'.$purchase, 'credits' => $credits, 'created_at' => now()]);
    $data = ['request_id' => (string) Str::uuid(), 'name' => 'News', 'template_id' => $template->id, 'audience' => 'all',
        'classification_ids' => [], 'mapping' => ['name'], 'scheduled_at' => null];

    return [$admin, $purchase, $data];
}

test('broadcasts require the broadcasts permission', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    $user = User::factory()->create();
    $this->get('/broadcasts')->assertRedirect('/login');
    $this->actingAs($user)->post('/broadcasts', $data)->assertForbidden();
    $user->permissions()->create(['permission' => 'broadcasts.manage']);
    $this->post('/broadcasts', $data)->assertSessionHasErrors('audience');
    $this->assertDatabaseCount('broadcasts', 0);
});

test('drafts preserve the wizard without reserving credits and are retained after submission', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $draft = [...$data, 'name' => 'Draft campaign', 'mapping' => []];

    $this->actingAs($admin)->post('/broadcasts/drafts', $draft)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('broadcasts', 0);
    $this->assertDatabaseCount('broadcast_recipients', 0);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
    $this->get('/broadcasts')->assertInertia(fn ($page) => $page
        ->has('drafts', 1)->where('drafts.0.data.name', 'Draft campaign'));

    $data['name'] = 'Ready campaign';
    $this->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('broadcast_drafts', ['request_id' => $data['request_id'], 'broadcast_id' => DB::table('broadcasts')->value('id')]);
    $this->get('/broadcasts')->assertInertia(fn ($page) => $page->has('drafts', 0));
    $this->post('/broadcasts/drafts', $draft)->assertSessionHasErrors('request_id');
});

test('a different user cannot edit or submit another users draft', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    $other = User::factory()->create(['type' => 'admin']);
    $this->actingAs($admin)->post('/broadcasts/drafts', $data)->assertSessionHasNoErrors();

    $this->actingAs($other)->post('/broadcasts/drafts', $data)->assertSessionHasErrors('request_id');
    $this->post('/broadcasts', $data)->assertSessionHasErrors('request_id');
    $this->assertDatabaseCount('broadcasts', 0);
});

test('uploaded broadcast media previews are private to their owner', function () {
    Storage::fake('local');
    [$admin, $purchase, $data] = broadcastFixture();
    $other = User::factory()->create(['type' => 'admin']);
    $response = $this->actingAs($admin)->postJson('/broadcasts/media', [
        'request_id' => $data['request_id'], 'type' => 'image',
        'file' => UploadedFile::fake()->image('photo.jpg'),
    ])->assertOk();
    $url = '/broadcasts/media/'.$response->json('id');

    $data['media'] = ['header' => 'asset:'.$response->json('id')];
    $this->post('/broadcasts/drafts', $data)->assertSessionHasNoErrors();
    $preview = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('Cache-Control', 'no-store, private');
    expect($preview->streamedContent())->not->toBeEmpty();
    $this->actingAs($other)->get($url)->assertNotFound();
    $this->get('/broadcasts/media/999999')->assertNotFound();
    $user = User::factory()->create();
    $this->actingAs($user)->get($url)->assertForbidden();
    auth()->logout();
    $this->get($url)->assertRedirect('/login');
    Storage::disk('local')->delete(DB::table('broadcast_media')->where('id', $response->json('id'))->value('path'));
    $this->actingAs($admin)->get($url)->assertNotFound();
});

test('CSV audiences import only explicitly opted-in new contacts without overwriting existing contacts', function () {
    [$admin, $purchase, $data] = broadcastFixture(4);
    $existing = Contact::factory()->create(['phone' => '+15550000001', 'name' => 'Original', 'opted_in' => true]);
    $notSelected = Contact::factory()->create(['phone' => '+15550000002', 'opted_in' => true]);
    DB::table('contact_opt_outs')->insert([
        'phone' => '+15550000004', 'opted_out_at' => now(), 'opted_in_at' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $file = UploadedFile::fake()->createWithContent('audience.csv',
        "phone,name,opted_in\n+15550000001,Changed,1\n+15550000003,New,1\n+15550000004,Opted out,1\n+15550000005,No consent,0\n");

    $response = $this->actingAs($admin)->postJson('/broadcasts/audience/import', ['file' => $file])
        ->assertOk()->assertJsonPath('imported', 1)->assertJsonPath('skipped', 2);
    $this->assertDatabaseHas('contacts', ['id' => $existing->id, 'name' => 'Original']);
    $this->assertDatabaseMissing('contacts', ['phone' => '+15550000004']);
    $this->assertDatabaseMissing('contacts', ['phone' => '+15550000005']);
    $data['audience'] = 'csv';
    $data['selected_contact_ids'] = $response->json('contact_ids');
    $this->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('broadcast_recipients', 2);
    $this->assertDatabaseMissing('broadcast_recipients', ['contact_id' => $notSelected->id]);
});

test('custom field audiences preview and send only matching opted-in contacts', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    $matched = Contact::factory()->create(['opted_in' => true]);
    $other = Contact::factory()->create(['opted_in' => true]);
    $field = DB::table('contact_custom_fields')->insertGetId(['name' => 'City', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('contact_custom_values')->insert([
        ['contact_id' => $matched->id, 'field_id' => $field, 'value' => 'Riyadh'],
        ['contact_id' => $other->id, 'field_id' => $field, 'value' => 'Jeddah'],
    ]);
    $data['audience'] = 'custom';
    $data['custom_field_id'] = $field;
    $data['custom_field_value'] = 'Riyadh';

    $this->actingAs($admin)->postJson('/broadcasts/audience/preview', $data)->assertOk()->assertJsonPath('count', 1);
    $this->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('broadcast_recipients', ['contact_id' => $matched->id]);
    $this->assertDatabaseMissing('broadcast_recipients', ['contact_id' => $other->id]);
});

test('CSV audience import accepts 10000 rows and rejects additional rows atomically', function () {
    [$admin] = broadcastFixture();
    $csv = "phone,name,opted_in\n";
    for ($number = 0; $number < 10000; $number++) {
        $csv .= '+1555'.str_pad((string) $number, 7, '0', STR_PAD_LEFT).",Customer,1\n";
    }

    $this->actingAs($admin)->postJson('/broadcasts/audience/import', [
        'file' => UploadedFile::fake()->createWithContent('audience.csv', $csv),
    ])->assertOk()->assertJsonCount(10000, 'contact_ids')->assertJsonPath('imported', 10000);
    $this->assertDatabaseCount('contacts', 10000);
    $csv .= "+16660000000,Extra,1\n";
    $this->postJson('/broadcasts/audience/import', [
        'file' => UploadedFile::fake()->createWithContent('audience.csv', $csv),
    ])->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->assertDatabaseCount('contacts', 10000);
});

test('CSV audience import rejects unsupported tags rather than silently ignoring them', function () {
    [$admin] = broadcastFixture();
    $file = UploadedFile::fake()->createWithContent('audience.csv', "phone,opted_in,tags\n+15550000001,1,VIP\n");

    $this->actingAs($admin)->postJson('/broadcasts/audience/import', ['file' => $file])
        ->assertUnprocessable()->assertJsonPath('errors.file.0', 'broadcasts.csv_tags_unsupported');
    $this->assertDatabaseCount('contacts', 0);
});

test('broadcast overview reports current recipient outcomes and refreshes globally', function () {
    $this->freezeTime();
    [$admin, $purchase, $data] = broadcastFixture(7);
    Contact::factory()->count(7)->create(['opted_in' => true]);
    $data['scheduled_at'] = now()->addHour()->toIso8601String();
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $broadcast = DB::table('broadcasts')->first();
    $recipients = DB::table('broadcast_recipients')->orderBy('id')->get();
    $this->get('/broadcasts')->assertInertia(fn ($page) => $page
        ->where('broadcasts.data.0.delivery_rate', 0)
        ->where('broadcasts.data.0.read_rate', 0)
        ->where('broadcasts.data.0.overview_status', 'scheduled'));
    foreach (['pending', 'sending', 'sent', 'delivered', 'read', 'failed', 'review'] as $index => $status) {
        DB::table('broadcast_recipients')->where('id', $recipients[$index]->id)->update(['status' => $status]);
    }

    $url = '/broadcasts';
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

test('broadcast reports filter recipients without changing overall outcome counts', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['name' => 'Successful contact', 'opted_in' => true]);
    Contact::factory()->create(['name' => 'Failed contact', 'opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipients = DB::table('broadcast_recipients')->orderBy('id')->get();
    DB::table('broadcast_recipients')->where('id', $recipients[0]->id)->update(['status' => 'sent']);
    DB::table('broadcast_recipients')->where('id', $recipients[1]->id)->update(['status' => 'failed', 'error' => 'Rejected']);

    $this->get("/broadcasts/{$recipients[0]->broadcast_id}?status=failed")->assertOk()
        ->assertInertia(fn ($page) => $page->where('statusFilter', 'failed')
            ->has('counts', 2)->has('recipients.data', 1)
            ->where('recipients.data.0.contact_name', 'Failed contact')
            ->where('recipients.data.0.error', 'Rejected'));
});

test('broadcast overview handles a campaign with no recipients', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $broadcast = (array) DB::table('broadcasts')->first();
    unset($broadcast['id']);
    for ($i = 0; $i < 50; $i++) {
        $broadcast['request_id'] = (string) Str::uuid();
        DB::table('broadcasts')->insert($broadcast);
    }

    $this->get('/broadcasts')->assertInertia(fn ($page) => $page
        ->has('broadcasts.data', 50)
        ->where('broadcasts.data.0.recipient_total', 0)
        ->where('broadcasts.data.0.delivery_rate', null)
        ->where('broadcasts.data.0.read_rate', null)
        ->where('broadcasts.data.0.overview_status', 'empty'));
    $this->get('/broadcasts?page=2')->assertInertia(fn ($page) => $page
        ->has('broadcasts.data', 1)
        ->where('broadcasts.data.0.recipient_total', 1)
        ->where('broadcasts.data.0.recipient_counts.pending', 1));
});

test('broadcast activity requires permission and is global', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    $secondAdmin = User::factory()->create(['type' => 'admin']);
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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

    $otherBroadcast = (array) DB::table('broadcasts')->where('id', $recipient->broadcast_id)->first();
    unset($otherBroadcast['id']);
    $otherBroadcast['request_id'] = (string) Str::uuid();
    $otherBroadcast['name'] = 'Private campaign';
    $otherBroadcastId = DB::table('broadcasts')->insertGetId($otherBroadcast);
    DB::table('broadcast_activities')->insert([
        'broadcast_id' => $otherBroadcastId,
        'event' => 'created',
        'created_at' => now(),
    ]);
    $user->permissions()->create(['permission' => Permissions::BroadcastActivity]);
    $this->actingAs($user)->get('/activity')->assertOk()->assertInertia(fn ($page) => $page
        ->where('canViewBroadcasts', false)
        ->has('activities.data', 3)
        ->has('notifications.data', 0));

    $this->actingAs($admin)->post("/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasNoErrors();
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
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->count(2)->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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

test('administrator dashboard and csv report include global recipient statuses', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();

    $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
        ->where('broadcastCount', 1)
        ->where('statuses.0.status', 'pending')
        ->where('statuses.0.total', 1));
    $this->get('/dashboard/recipients.csv')->assertOk()
        ->assertStreamedContent("broadcast_id,recipient_id,status\n{$recipient->broadcast_id},{$recipient->id},pending\n");
});

test('global dashboard reporting is unavailable to non administrators', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'dashboard.view']);
    $this->actingAs($user)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
        ->where('broadcastCount', 0)->where('statuses', []));
    $this->get('/dashboard/recipients.csv')->assertForbidden();
    auth()->logout();
    $this->get('/dashboard/recipients.csv')->assertRedirect('/login');
});

test('creation reserves one credit per opted-in recipient and is idempotent', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true, 'name' => 'Alice']);
    Contact::factory()->create(['opted_in' => false]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $this->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('broadcasts', 1);
    $this->assertDatabaseCount('broadcast_recipients', 1);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
    expect(json_decode(DB::table('broadcast_recipients')->value('components'), true)[0]['parameters'][0]['text'])->toBe('Alice');
});

test('a broadcast accepts 10000 recipients but rejects a larger audience without reserving credits', function () {
    [$admin, $purchase, $data] = broadcastFixture(10000);
    for ($batch = 0; $batch < 100; $batch++) {
        $contacts = [];
        for ($offset = 0; $offset < 100; $offset++) {
            $number = $batch * 100 + $offset;
            $contacts[] = [
                'name' => 'Customer '.$number,
                'phone' => '+1555'.str_pad((string) $number, 7, '0', STR_PAD_LEFT),
                'opted_in' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('contacts')->insert($contacts);
    }

    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('broadcast_recipients', 10000);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(0);

    Contact::factory()->create(['opted_in' => true]);
    $data['request_id'] = (string) Str::uuid();
    $this->post('/broadcasts', $data)->assertSessionHasErrors(['audience' => 'A broadcast can have at most 10,000 recipients.']);
    $this->assertDatabaseCount('broadcasts', 1);
    $this->assertDatabaseCount('broadcast_recipients', 10000);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(0);
});

test('broadcasts resolve static and custom contact values in named template variables', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    WhatsAppTemplate::query()->whereKey($data['template_id'])->update(['components' => [[
        'type' => 'BODY', 'text' => 'Hi {{customer}}, use {{offer}}.',
    ]]]);
    $contact = Contact::factory()->create(['opted_in' => true]);
    $field = DB::table('contact_custom_fields')->insertGetId(['name' => 'Customer code', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('contact_custom_values')->insert(['contact_id' => $contact->id, 'field_id' => $field, 'value' => 'ACME']);
    $data['mapping'] = ['custom:'.$field, 'literal:SAVE20'];

    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();

    expect(json_decode(DB::table('broadcast_recipients')->value('components'), true))->toBe([[
        'type' => 'body', 'parameters' => [
            ['type' => 'text', 'parameter_name' => 'customer', 'text' => 'ACME'],
            ['type' => 'text', 'parameter_name' => 'offer', 'text' => 'SAVE20'],
        ],
    ]]);
});

test('missing custom values roll back the entire broadcast and credit reservations', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->count(2)->create(['opted_in' => true]);
    $field = DB::table('contact_custom_fields')->insertGetId(['name' => 'Customer code', 'created_at' => now(), 'updated_at' => now()]);
    $data['mapping'] = ['custom:'.$field];

    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasErrors('mapping');

    $this->assertDatabaseCount('broadcasts', 0);
    $this->assertDatabaseCount('broadcast_recipients', 0);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
});

test('carousel media is uploaded to WhatsApp once and sent with each card', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    WhatsAppTemplate::query()->whereKey($data['template_id'])->update(['components' => [
        ['type' => 'BODY', 'text' => 'Hello {{1}}'],
        ['type' => 'CAROUSEL', 'cards' => [
            ['components' => [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'First {{1}}']]],
            ['components' => [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'Second'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Shop', 'url' => 'https://example.com/{{1}}']]]]],
        ]],
    ]]);
    Contact::factory()->create(['opted_in' => true]);
    $disk = 'broadcast-'.Str::uuid();
    Storage::fake($disk);
    Storage::set('local', Storage::disk($disk));
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII=');
    $upload = $this->actingAs($admin)->postJson('/broadcasts/media', [
        'request_id' => $data['request_id'], 'type' => 'image',
        'file' => UploadedFile::fake()->createWithContent('card.png', $png),
    ])->assertOk();
    $asset = 'asset:'.$upload->json('id');
    $data['media'] = ['card:0' => $asset, 'card:1' => $asset];
    $data['mapping'] = ['name', 'literal:Promo', 'literal:a/b'];
    $this->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/*/media' => Http::response(['id' => '12345']),
        'graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.carousel']]]),
    ]);

    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'pending']);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/messages')
        && $request['template']['components'][1]['cards'][0]['components'][0]['parameters'][0]['image']['id'] === '12345'
        && $request['template']['components'][1]['cards'][0]['components'][1]['parameters'][0]['text'] === 'Promo'
        && $request['template']['components'][1]['cards'][1]['components'][0]['parameters'][0]['image']['id'] === '12345'
        && $request['template']['components'][1]['cards'][1]['components'][1]['parameters'][0]['text'] === 'a%2Fb');
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'sent']);
});

test('a failed media upload fails the recipient and refunds without sending a message', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    WhatsAppTemplate::query()->whereKey($data['template_id'])->update(['components' => [
        ['type' => 'HEADER', 'format' => 'IMAGE'],
        ['type' => 'BODY', 'text' => 'Hello {{1}}'],
    ]]);
    Contact::factory()->create(['opted_in' => true]);
    $disk = 'broadcast-'.Str::uuid();
    Storage::fake($disk);
    Storage::set('local', Storage::disk($disk));
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII=');
    $upload = $this->actingAs($admin)->postJson('/broadcasts/media', [
        'request_id' => $data['request_id'], 'type' => 'image',
        'file' => UploadedFile::fake()->createWithContent('header.png', $png),
    ])->assertOk();
    $data['media'] = ['header' => 'asset:'.$upload->json('id')];
    $this->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*/media' => Http::response(['error' => 'Rejected'], 400)]);

    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));

    Http::assertSentCount(1);
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'failed']);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
});

test('insufficient credits roll back the broadcast', function () {
    [$admin, $purchase, $data] = broadcastFixture(1);
    Contact::factory()->count(2)->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasErrors('audience');
    $this->assertDatabaseCount('broadcasts', 0);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('duplicate jobs send once and a failed delivery refunds once', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    Http::assertSentCount(1);
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'sent', 'message_id' => 'wamid.1']);
    app(BroadcastService::class)->fail($recipient->id, 'Rejected');
    app(BroadcastService::class)->fail($recipient->id, 'Rejected');
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
    $this->post("/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasNoErrors();
    $this->post("/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasErrors('retry');
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('uncertain send outcomes are held without retrying or refunding', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::failedConnection()]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    Http::assertSentCount(1);
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'review']);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
    $this->post("/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasErrors('retry');
});

test('the account limit prevents more than sixty attempts in a rolling minute', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->count(2)->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $this->post("/settings/billing/purchases/{$purchase}/refund")->assertStatus(409);
    DB::table('billing_purchases')->where('id', $purchase)->update(['expires_at' => now()->subSecond()]);
    app(BillingService::class)->expire($purchase);
    $recipient = DB::table('broadcast_recipients')->first();
    app(BroadcastService::class)->fail($recipient->id, 'Failed');
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(0);
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $recipient->id, 'balance' => 1]);
    $this->get('/settings/billing')->assertInertia(fn ($page) => $page->where('balance', 1));
    $this->post("/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasNoErrors();
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $recipient->id, 'balance' => 0]);
    app(BroadcastService::class)->fail($recipient->id, 'Failed again');
    $this->assertDatabaseHas('broadcast_credit_grants', ['source_recipient_id' => $recipient->id, 'balance' => 1]);
});

test('scheduled recipients are not sent early and opted out recipients are refunded', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    $contact = Contact::factory()->create(['opted_in' => true]);
    $data['scheduled_at'] = now()->addHour()->toIso8601String();
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::failedConnection()]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    $url = "/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/resolve";
    $this->post($url, ['outcome' => 'failed'])->assertSessionHasErrors('outcome');
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'broadcasts.manage']);
    $this->actingAs($user)->post($url, ['outcome' => 'failed'])->assertForbidden();
    $this->travel(3)->minutes();
    $this->actingAs($admin)->post($url, ['outcome' => 'failed'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'failed', 'reviewed_by' => $admin->id]);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(2);
});

test('group audiences are global and include only opted-in contacts', function () {
    [$admin, $purchase, $data] = broadcastFixture(3);
    $group = ContactGroup::query()->create(['name' => 'Selected']);
    $selected = Contact::factory()->create(['opted_in' => true]);
    $selected->groups()->attach($group);
    $optedOut = Contact::factory()->create(['opted_in' => false]);
    $optedOut->groups()->attach($group);
    Contact::factory()->create(['opted_in' => true]);
    $data['audience'] = 'groups';
    $data['classification_ids'] = [999999];
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasErrors('classification_ids');
    $data['classification_ids'] = [$group->id];
    $this->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('broadcast_recipients', 1);
    $this->assertDatabaseHas('broadcast_recipients', ['contact_id' => $selected->id]);
    $this->get('/broadcasts')->assertOk()
        ->assertInertia(fn ($page) => $page->component('Broadcasts')->has('eligibleContacts', 2));
});

test('scheduler dispatches only due recipients and webhook events update reports', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $data['scheduled_at'] = now()->addHour()->toIso8601String();
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
    $this->get("/broadcasts/{$recipient->broadcast_id}")->assertOk()
        ->assertInertia(fn ($page) => $page->component('BroadcastReport')->where('recipients.data.0.status', 'read'));
});

test('rate limit responses are delayed and retried at most three times', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(function () use ($recipient) {
        DB::table('broadcast_recipients')->where('id', $recipient->id)->update(['status' => 'review']);
        app(BroadcastService::class)->fail($recipient->id, 'Confirmed not sent');
        app(BroadcastService::class)->retry($recipient->id);
        DB::table('broadcast_recipients')->where('id', $recipient->id)->update(['status' => 'sending', 'attempts' => 1]);

        return Http::response(['error' => 'rejected'], 400);
    });
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'sending', 'cycle' => 2]);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('interrupted sending is marked for review rather than resent', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    DB::table('broadcast_recipients')->where('id', $recipient->id)->update(['status' => 'sending', 'attempted_at' => now()->subMinutes(3)]);
    Queue::fake();
    $this->artisan('broadcasts:dispatch')->assertSuccessful();
    Queue::assertNothingPushed();
    $this->assertDatabaseHas('broadcast_recipients', ['id' => $recipient->id, 'status' => 'review']);
    expect(DB::table('credit_ledger')->where('purchase_id', $purchase)->sum('credits'))->toBe(1);
});

test('queue worker marks an unexpected send exception for review without refunding or resending', function () {
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
    [$admin, $purchase, $data] = broadcastFixture();
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
    [$admin, $purchase, $data] = broadcastFixture();
    $contact = Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
    [$admin, $purchase, $data] = broadcastFixture();
    WhatsAppTemplate::query()->whereKey($data['template_id'])->update(['components' => [['type' => 'BODY', 'text' => 'Hello']]]);
    $data['mapping'] = [];
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.static']]])]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    Http::assertSent(fn ($request) => ! array_key_exists('components', $request['template']));
});

test('a late delivery reverses an expired refund even if its credit was reused', function () {
    [$admin, $purchase, $data] = broadcastFixture(1);
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.late']]])]);
    (new SendBroadcastRecipient($recipient->id))->handle(app(BroadcastService::class));
    DB::table('billing_purchases')->where('id', $purchase)->update(['expires_at' => now()->subSecond()]);
    app(BroadcastService::class)->fail($recipient->id, 'Delivery failed');
    $data['request_id'] = (string) Str::uuid();
    $this->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
    $this->post('/broadcasts', $data)->assertSessionHasErrors('audience');
    app(BillingService::class)->recordRefund($purchase, 'late-external-refund', 100, true);
    $this->get('/settings/billing')->assertInertia(fn ($page) => $page->where('balance', -1));
});

test('external payment refunds revoke reusable expired credits', function () {
    [$admin, $purchase, $data] = broadcastFixture(1);
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $recipient = DB::table('broadcast_recipients')->first();
    DB::table('billing_purchases')->where('id', $purchase)->update(['expires_at' => now()->subSecond()]);
    app(BroadcastService::class)->fail($recipient->id, 'Failed');
    app(BillingService::class)->recordRefund($purchase, 'expired-external-refund', 100, true);
    $this->post("/broadcasts/{$recipient->broadcast_id}/recipients/{$recipient->id}/retry")->assertSessionHasErrors('retry');
    $this->get('/settings/billing')->assertInertia(fn ($page) => $page->where('balance', 0));
});

test('a reused credit is charged once if a failed delivery is later confirmed', function () {
    [$admin, $purchase, $data] = broadcastFixture(1);
    Contact::factory()->create(['opted_in' => true]);
    $this->actingAs($admin)->post('/broadcasts', $data)->assertSessionHasNoErrors();
    $original = DB::table('broadcast_recipients')->first();
    DB::table('billing_purchases')->where('id', $purchase)->update(['expires_at' => now()->subSecond()]);
    app(BroadcastService::class)->fail($original->id, 'Failed');
    $data['request_id'] = (string) Str::uuid();
    $this->post('/broadcasts', $data)->assertSessionHasNoErrors();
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
