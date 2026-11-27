<?php

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Notifications\InboxAlert;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function flowWhatsAppAccount(): void
{
    $account = new WhatsAppAccount;
    $account->id = 1;
    $account->forceFill([
        'business_account_id' => '123',
        'phone_number_id' => '456',
        'api_version' => 'v22.0',
        'access_token' => 'access-secret',
        'app_secret' => 'app-secret',
        'verify_token' => 'verify-secret',
    ])->save();
}

function saveTestFlow(string $triggerType, array $nodes, ?string $keyword = null): int
{
    return DB::table('conversation_flows')->insertGetId([
        'name' => 'Test flow',
        'trigger_type' => $triggerType,
        'trigger_keyword' => $keyword,
        'nodes' => json_encode($nodes, JSON_THROW_ON_ERROR),
        'active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function sendFlowMessage(string $id, string $body, ?int $timestamp = null): void
{
    (new ProcessWhatsAppWebhook([
        'entry' => [['id' => '123', 'changes' => [[
            'field' => 'messages',
            'value' => [
                'metadata' => ['phone_number_id' => '456'],
                'messages' => [[
                    'id' => $id,
                    'from' => '123456789',
                    'timestamp' => (string) ($timestamp ?? now()->timestamp),
                    'type' => 'text',
                    'text' => ['body' => $body],
                ]],
            ],
        ]]]],
    ], '123', '456'))->handle();
}

test('flow management requires its permission and saves validated global flows', function () {
    $user = User::factory()->create();
    $this->get('/flows')->assertRedirect('/login');
    $this->actingAs($user)->get('/flows')->assertForbidden();

    $user->permissions()->create(['permission' => Permissions::Flows]);
    $this->get('/flows')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Flows')->has('flows', 0)->where('flow', null));

    $nodes = [
        ['id' => 'welcome', 'type' => 'message', 'message' => 'Welcome', 'next' => 'finish', 'options' => [], 'assigned_to' => null],
        ['id' => 'finish', 'type' => 'end', 'message' => '', 'next' => null, 'options' => [], 'assigned_to' => null],
    ];
    $this->post('/flows', [
        'name' => 'Support',
        'trigger_type' => 'keyword',
        'trigger_keyword' => '  HELP ',
        'active' => false,
        'nodes' => $nodes,
    ])->assertSessionHasNoErrors();

    $flowId = (int) DB::table('conversation_flows')->value('id');
    $this->assertDatabaseHas('conversation_flows', [
        'id' => $flowId,
        'name' => 'Support',
        'trigger_type' => 'keyword',
        'trigger_keyword' => 'HELP',
        'active' => false,
    ]);
    $this->get("/flows/$flowId")->assertInertia(fn (Assert $page) => $page
        ->component('Flows')
        ->where('flow.id', $flowId)
        ->where('flow.nodes.0.message', 'Welcome'));

    $user->permissions()->delete();
    $this->put("/flows/$flowId", [
        'name' => 'Changed',
        'trigger_type' => 'keyword',
        'trigger_keyword' => 'HELP',
        'active' => false,
        'nodes' => $nodes,
    ])->assertForbidden();
    $this->post('/flows', [
        'name' => 'Forbidden',
        'trigger_type' => 'keyword',
        'trigger_keyword' => 'HELP',
        'active' => false,
        'nodes' => $nodes,
    ])->assertForbidden();
    $this->patch("/flows/$flowId", ['active' => true])->assertForbidden();
    $this->delete("/flows/$flowId")->assertForbidden();
    $this->assertDatabaseHas('conversation_flows', [
        'id' => $flowId,
        'name' => 'Support',
        'active' => false,
    ]);
});

test('active shared triggers cannot be duplicated', function () {
    flowWhatsAppAccount();
    $admin = User::factory()->create(['type' => 'admin']);
    $nodes = [
        ['id' => 'welcome', 'type' => 'message', 'message' => 'Welcome', 'next' => 'finish', 'options' => [], 'assigned_to' => null],
        ['id' => 'finish', 'type' => 'end', 'message' => '', 'next' => null, 'options' => [], 'assigned_to' => null],
    ];
    $this->actingAs($admin)->post('/flows', [
        'name' => 'Inbound',
        'trigger_type' => 'inbound',
        'trigger_keyword' => '',
        'active' => true,
        'nodes' => $nodes,
    ])->assertSessionHasNoErrors();
    $this->post('/flows', [
        'name' => 'Second inbound',
        'trigger_type' => 'inbound',
        'trigger_keyword' => '',
        'active' => true,
        'nodes' => $nodes,
    ])->assertSessionHasErrors('trigger_type');

    $this->post('/flows', [
        'name' => 'Help keyword',
        'trigger_type' => 'keyword',
        'trigger_keyword' => 'Help',
        'active' => true,
        'nodes' => $nodes,
    ])->assertSessionHasNoErrors();
    $this->post('/flows', [
        'name' => 'Duplicate help',
        'trigger_type' => 'keyword',
        'trigger_keyword' => 'HELP',
        'active' => true,
        'nodes' => $nodes,
    ])->assertSessionHasErrors('trigger_keyword');
    $this->assertDatabaseCount('conversation_flows', 2);
});

test('active keyword triggers cannot collide after runtime normalization', function () {
    flowWhatsAppAccount();
    $admin = User::factory()->create(['type' => 'admin']);
    $nodes = [
        ['id' => 'welcome', 'type' => 'message', 'message' => 'Welcome', 'next' => 'finish', 'options' => [], 'assigned_to' => null],
        ['id' => 'finish', 'type' => 'end', 'message' => '', 'next' => null, 'options' => [], 'assigned_to' => null],
    ];
    saveTestFlow('keyword', $nodes, '  Help  ');

    $this->actingAs($admin)->post('/flows', [
        'name' => 'Duplicate help',
        'trigger_type' => 'keyword',
        'trigger_keyword' => 'HELP',
        'active' => true,
        'nodes' => $nodes,
    ])->assertSessionHasErrors('trigger_keyword');

    $this->assertDatabaseCount('conversation_flows', 1);
});

test('activating a flow cannot bypass normalized trigger uniqueness', function () {
    flowWhatsAppAccount();
    $admin = User::factory()->create(['type' => 'admin']);
    $nodes = [
        ['id' => 'welcome', 'type' => 'message', 'message' => 'Welcome', 'next' => 'finish', 'options' => [], 'assigned_to' => null],
        ['id' => 'finish', 'type' => 'end', 'message' => '', 'next' => null, 'options' => [], 'assigned_to' => null],
    ];
    saveTestFlow('keyword', $nodes, '  Help  ');
    $inactiveFlowId = DB::table('conversation_flows')->insertGetId([
        'name' => 'Inactive duplicate',
        'trigger_type' => 'keyword',
        'trigger_keyword' => 'help',
        'nodes' => json_encode($nodes, JSON_THROW_ON_ERROR),
        'active' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($admin)->patch("/flows/$inactiveFlowId", ['active' => true])
        ->assertSessionHasErrors('active');

    $this->assertDatabaseHas('conversation_flows', ['id' => $inactiveFlowId, 'active' => false]);
});

test('keyword choice replies branch to a human inbox handoff only once', function () {
    flowWhatsAppAccount();
    $assignee = User::factory()->create();
    $assignee->permissions()->create(['permission' => Permissions::Inbox]);
    $flowId = saveTestFlow('keyword', [
        ['id' => 'menu', 'type' => 'choice', 'message' => 'Choose a team', 'options' => [
            ['label' => 'Sales', 'next' => 'sales'],
            ['label' => 'Support', 'next' => 'support'],
        ]],
        ['id' => 'sales', 'type' => 'message', 'message' => 'Sales team selected', 'next' => 'done'],
        ['id' => 'support', 'type' => 'message', 'message' => 'Support team selected', 'next' => 'handoff'],
        ['id' => 'handoff', 'type' => 'handoff', 'assigned_to' => $assignee->id],
        ['id' => 'done', 'type' => 'end'],
    ], 'help');
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/*' => Http::sequence()
            ->push(['messages' => [['id' => 'outgoing-menu']]])
            ->push(['messages' => [['id' => 'outgoing-support']]]),
    ]);

    sendFlowMessage('incoming-start', 'HELP');
    $conversation = DB::table('inbox_conversations')->first();
    $this->assertDatabaseHas('conversation_flow_runs', ['flow_id' => $flowId, 'status' => 'waiting']);
    $this->assertDatabaseHas('inbox_messages', [
        'conversation_id' => $conversation->id,
        'direction' => 'out',
        'body' => "Choose a team\n\n1. Sales\n2. Support",
    ]);

    sendFlowMessage('incoming-choice', '2');
    $this->assertDatabaseHas('conversation_flow_runs', ['flow_id' => $flowId, 'status' => 'handed_off']);
    $this->assertDatabaseHas('inbox_conversations', [
        'id' => $conversation->id,
        'status' => 'open',
        'assigned_to' => $assignee->id,
    ]);
    $this->assertDatabaseHas('inbox_messages', [
        'conversation_id' => $conversation->id,
        'direction' => 'out',
        'body' => 'Support team selected',
    ]);
    expect($assignee->notifications()->where('type', InboxAlert::class)->count())->toBe(1);

    sendFlowMessage('incoming-start', 'HELP');
    Http::assertSentCount(2);
    $this->assertDatabaseCount('conversation_flow_runs', 1);
});

test('current opt-outs and stale inbound events never trigger flow sends', function () {
    flowWhatsAppAccount();
    saveTestFlow('inbound', [
        ['id' => 'reply', 'type' => 'message', 'message' => 'Automatic reply', 'next' => 'end'],
        ['id' => 'end', 'type' => 'end'],
    ]);
    DB::table('contact_opt_outs')->insert([
        'phone' => '+123456789',
        'opted_out_at' => now(),
        'opted_in_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Http::preventStrayRequests();

    sendFlowMessage('incoming-stop', 'STOP');
    $this->assertDatabaseCount('inbox_messages', 1);
    $this->assertDatabaseCount('conversation_flow_runs', 0);

    DB::table('contact_opt_outs')->delete();
    sendFlowMessage('incoming-stale', 'Hello', now()->subHours(25)->timestamp);
    $this->assertDatabaseCount('conversation_flow_runs', 0);
    $this->assertDatabaseCount('inbox_messages', 2);
});

test('a stop message suppresses an active flow before it can send another reply', function () {
    flowWhatsAppAccount();
    saveTestFlow('keyword', [
        ['id' => 'menu', 'type' => 'choice', 'message' => 'Choose', 'options' => [
            ['label' => 'One', 'next' => 'one'],
            ['label' => 'Two', 'next' => 'two'],
        ]],
        ['id' => 'one', 'type' => 'end'],
        ['id' => 'two', 'type' => 'end'],
    ], 'help');
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'outgoing-menu']]])]);

    sendFlowMessage('incoming-help', 'help');
    sendFlowMessage('incoming-stop-active', 'STOP');

    $this->assertDatabaseHas('conversation_flow_runs', ['status' => 'suppressed', 'error_code' => 'opted_out']);
    $this->assertDatabaseCount('inbox_messages', 3);
    Http::assertSentCount(1);
});

test('flow definitions reject missing branch targets and activation without a WhatsApp account', function () {
    $user = User::factory()->create(['type' => 'admin']);
    $this->actingAs($user)->post('/flows', [
        'name' => 'Invalid',
        'trigger_type' => 'inbound',
        'trigger_keyword' => '',
        'active' => true,
        'nodes' => [
            ['id' => 'choice', 'type' => 'choice', 'message' => 'Choose', 'options' => [
                ['label' => 'One', 'next' => 'missing'],
                ['label' => 'Two', 'next' => 'missing'],
            ]],
        ],
    ])->assertSessionHasErrors(['active', 'nodes.0.options.0.next']);
    $this->assertDatabaseCount('conversation_flows', 0);
});
