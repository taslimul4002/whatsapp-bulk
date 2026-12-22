<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('stores personal inbox defaults and applies them until query filters override them', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'inbox.manage']);
    $this->actingAs($user);

    $this->get('/settings/inbox')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('InboxPreferences')
        ->where('preferences.default_status', 'all')
        ->where('preferences.default_assignee', 'all')
        ->where('preferences.unread_only', false));

    $this->put('/settings/inbox', [
        'default_status' => 'open',
        'default_assignee' => 'mine',
        'unread_only' => true,
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('inbox_preferences', [
        'user_id' => $user->id,
        'default_status' => 'open',
        'default_assignee' => 'mine',
        'unread_only' => true,
    ]);
    $this->put('/settings/inbox', [
        'default_status' => 'invalid',
        'default_assignee' => 'mine',
        'unread_only' => true,
    ])->assertSessionHasErrors('default_status');

    $now = now();
    DB::table('inbox_conversations')->insert([
        [
            'business_account_id' => 'account',
            'phone_number_id' => 'phone',
            'customer_phone' => '1000001',
            'customer_name' => 'Open and unread',
            'status' => 'open',
            'assigned_to' => $user->id,
            'last_customer_at' => $now,
            'last_incoming_message_id' => 1,
            'last_read_message_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'business_account_id' => 'account',
            'phone_number_id' => 'phone',
            'customer_phone' => '1000002',
            'customer_name' => 'Closed and read',
            'status' => 'closed',
            'assigned_to' => null,
            'last_customer_at' => $now,
            'last_incoming_message_id' => 2,
            'last_read_message_id' => 2,
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);

    $this->actingAs($user->fresh());
    $this->get('/inbox')->assertInertia(fn (Assert $page) => $page
        ->has('conversations.data', 1)
        ->where('conversations.data.0.customer_name', 'Open and unread')
        ->where('filters.status', 'open')
        ->where('filters.assignee', 'mine')
        ->where('filters.unread', '1'));

    $this->get('/inbox?status=closed&assignee=unassigned&unread=')->assertInertia(fn (Assert $page) => $page
        ->has('conversations.data', 1)
        ->where('conversations.data.0.customer_name', 'Closed and read')
        ->where('filters.status', 'closed')
        ->where('filters.assignee', 'unassigned')
        ->where('filters.unread', null));

    $other = User::factory()->create();
    $other->permissions()->create(['permission' => 'inbox.manage']);
    $this->actingAs($other)->get('/settings/inbox')->assertInertia(fn (Assert $page) => $page
        ->where('preferences.default_status', 'all')
        ->where('preferences.default_assignee', 'all')
        ->where('preferences.unread_only', false));
});

it('requires inbox permission to view or change inbox preferences', function () {
    $this->get('/settings/inbox')->assertRedirect('/login');
    $user = User::factory()->create();

    $this->actingAs($user)->get('/settings/inbox')->assertForbidden();
    $this->put('/settings/inbox', [
        'default_status' => 'invalid',
        'default_assignee' => 'all',
        'unread_only' => false,
    ])->assertForbidden();
    $this->assertDatabaseCount('inbox_preferences', 0);
});

it('allows pending as a personal inbox default', function () {
    $user = User::factory()->create(['type' => 'admin']);
    $this->actingAs($user)->put('/settings/inbox', [
        'default_status' => 'pending',
        'default_assignee' => 'all',
        'unread_only' => false,
    ])->assertSessionHasNoErrors();

    $this->actingAs($user->fresh())->get('/inbox')->assertInertia(fn (Assert $page) => $page
        ->where('filters.status', 'pending'));
});
