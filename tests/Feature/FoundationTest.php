<?php

use App\Models\Contact;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function admin(): User
{
    $user = User::factory()->create();
    $user->type = 'admin';
    $user->save();

    return $user;
}

test('guests must authenticate and cannot register', function () {
    $this->get('/profile')->assertRedirect('/login');
    $this->get('/users')->assertRedirect('/login');
    $this->get('/register')->assertNotFound();
    $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Login'));
});

test('login validates credentials and logout ends the session', function () {
    $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'correct-password']);
    $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->post('/login', ['email' => $user->email, 'password' => 'correct-password'])->assertRedirect('/profile');
    $this->assertAuthenticatedAs($user);
    $this->post('/logout')->assertRedirect('/login');
    $this->assertGuest();
});

test('login attempts are rate limited', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->post('/login', ['email' => 'user@example.com', 'password' => 'wrong']);
    }

    $this->post('/login', ['email' => 'user@example.com', 'password' => 'wrong'])->assertTooManyRequests();
});

test('administrators can access protected pages without explicit permissions', function () {
    $this->actingAs(admin())->get('/dashboard')->assertOk();
    $this->get('/users')->assertOk();
    $this->get('/contacts')->assertOk();
    $this->get('/pipelines')->assertOk();
    $this->get('/broadcasts')->assertOk();
});

test('ordinary users are denied ungranted pages and administration endpoints', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get('/dashboard')->assertForbidden();
    $this->get('/users')->assertForbidden();
    $this->post('/users', [])->assertForbidden();
    $this->get('/profile')->assertOk();
    $this->get('/contacts')->assertForbidden();
    $this->get('/settings')->assertForbidden();
    $this->get('/settings/currency')->assertForbidden();
});

test('granted permissions enable global CRM pages', function () {
    $user = User::factory()->create();
    $user->permissions()->createMany([
        ['permission' => Permissions::Dashboard],
        ['permission' => Permissions::Contacts],
        ['permission' => Permissions::Settings],
    ]);

    $this->actingAs($user)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        ->where('auth.user.type', 'user')
        ->where('auth.permissions', [Permissions::Contacts, Permissions::Dashboard, Permissions::Settings]));
    $this->get('/contacts')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contacts'));
    $this->get('/settings')->assertOk();
    $this->get('/settings/currency')->assertOk();
    $this->get('/users')->assertForbidden();
});

test('dashboard contact overview requires contacts permission', function () {
    Contact::factory()->create(['opted_in' => true]);
    Contact::factory()->create(['opted_in' => false]);
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Dashboard]);

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('contactStats', null)->where('inboxStats', null));

    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('contactStats.total', 2)->where('contactStats.optedIn', 1)->where('inboxStats', null));
});

test('administrator creation requires an interactive terminal', function () {
    $this->artisan('app:create-admin', ['--no-interaction' => true])->assertFailed();
    expect(User::count())->toBe(0);
});

test('administrators create users and assign access', function () {
    $this->actingAs(admin())->post('/users', [
        'name' => 'New User', 'email' => 'new@example.com', 'type' => 'user',
        'password' => 'strong-password', 'password_confirmation' => 'strong-password',
        'permissions' => [Permissions::Dashboard],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $user = User::where('email', 'new@example.com')->firstOrFail();
    expect($user->type)->toBe('user');
    expect(Hash::check('strong-password', $user->password))->toBeTrue();
    expect($user->hasPermission(Permissions::Dashboard))->toBeTrue();
});

test('user assignment is validated and ordinary users cannot elevate their privileges', function () {
    $user = User::factory()->create();
    $this->actingAs(admin())->post('/users', [
        'name' => 'Invalid', 'email' => 'invalid@example.com', 'type' => 'user',
        'password' => 'strong-password', 'password_confirmation' => 'strong-password',
        'permissions' => ['users.manage'],
    ])->assertSessionHasErrors('permissions.0');
    $this->assertDatabaseMissing('users', ['email' => 'invalid@example.com']);

    $this->actingAs($user)->put('/users/'.$user->id, [
        'name' => $user->name, 'email' => $user->email, 'type' => 'admin',
        'permissions' => [Permissions::Dashboard],
    ])->assertForbidden();
    expect($user->fresh()->type)->toBe('user');
});

test('admins can change permissions but cannot demote themselves', function () {
    $admin = admin();
    $user = User::factory()->create();
    $payload = ['name' => $user->name, 'email' => $user->email, 'type' => 'user',
        'permissions' => [Permissions::Contacts]];
    $this->actingAs($admin)->put('/users/'.$user->id, $payload)->assertSessionHasNoErrors();
    expect($user->fresh()->hasPermission(Permissions::Contacts))->toBeTrue();
    $payload['permissions'] = [];
    $this->put('/users/'.$user->id, $payload)->assertSessionHasNoErrors();
    expect($user->fresh()->hasPermission(Permissions::Contacts))->toBeFalse();

    $payload['name'] = $admin->name;
    $payload['email'] = $admin->email;
    $this->put('/users/'.$admin->id, $payload)->assertSessionHasErrors('type');
    expect($admin->fresh()->isAdmin())->toBeTrue();
});

test('profile changes validate identity and password without accepting account type', function () {
    $user = User::factory()->create(['password' => 'old-password']);
    $this->actingAs($user)->patch('/profile', ['name' => 'Updated', 'email' => 'updated@example.com', 'type' => 'admin'])
        ->assertSessionHasNoErrors();
    expect($user->fresh()->name)->toBe('Updated');
    expect($user->fresh()->type)->toBe('user');
    $this->put('/profile/password', ['current_password' => 'wrong', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
        ->assertSessionHasErrors('current_password');
    $this->put('/profile/password', ['current_password' => 'old-password', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
        ->assertSessionHasNoErrors();
    expect(Hash::check('new-password', $user->fresh()->password))->toBeTrue();
});

test('workspace routes are no longer available', function () {
    $this->actingAs(admin())->get('/workspaces')->assertNotFound();
});

test('workspace tables and ownership columns are removed from the global schema', function () {
    expect(Schema::hasTable('workspaces'))->toBeFalse();
    expect(Schema::hasTable('user_workspace'))->toBeFalse();

    foreach (['contacts', 'contact_groups', 'contact_tags', 'billing_purchases', 'credit_ledger', 'broadcasts', 'contact_custom_fields', 'pipelines'] as $table) {
        expect(Schema::hasColumn($table, 'workspace_id'))->toBeFalse();
    }
});
