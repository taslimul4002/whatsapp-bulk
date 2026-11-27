<?php

use App\Models\QuickReply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('lets inbox users create, update, and remove shared quick replies', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => 'inbox.manage']);

    $this->actingAs($user)->get('/settings/quick-replies')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('QuickReplies')->has('quickReplies', 0));

    $this->post('/settings/quick-replies', ['title' => 'Welcome', 'body' => 'Hello there'])->assertSessionHasNoErrors();
    $quickReply = QuickReply::query()->firstOrFail();
    $this->assertDatabaseHas('quick_replies', ['id' => $quickReply->id, 'title' => 'Welcome', 'body' => 'Hello there']);

    $this->post('/settings/quick-replies', ['title' => 'Welcome', 'body' => 'Duplicate'])->assertSessionHasErrors('title');
    $this->put("/settings/quick-replies/{$quickReply->id}", ['title' => 'Greeting', 'body' => 'Good morning'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('quick_replies', ['id' => $quickReply->id, 'title' => 'Greeting', 'body' => 'Good morning']);

    $this->get('/inbox')->assertInertia(fn (Assert $page) => $page->where('quickReplies.0.title', 'Greeting'));

    $this->delete("/settings/quick-replies/{$quickReply->id}")->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('quick_replies', ['id' => $quickReply->id]);
});

it('requires inbox permission to view or change quick replies', function () {
    $this->get('/settings/quick-replies')->assertRedirect('/login');
    $user = User::factory()->create();

    $this->actingAs($user)->get('/settings/quick-replies')->assertForbidden();
    $this->post('/settings/quick-replies', ['title' => 'Welcome', 'body' => 'Hello'])->assertForbidden();
    $this->assertDatabaseCount('quick_replies', 0);
});
