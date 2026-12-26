<?php

use App\Models\Contact;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

test('the first administrator created on a new installation is protected', function () {
    $this->artisan('app:create-admin')
        ->expectsQuestion('Name', 'First admin')
        ->expectsQuestion('Email', 'first@example.com')
        ->expectsQuestion('Password', 'strong-password')
        ->expectsQuestion('Confirm password', 'strong-password')
        ->assertSuccessful();

    $first = User::where('email', 'first@example.com')->firstOrFail();
    expect($first->is_super_admin)->toBeTrue();
    expect($first->isAdmin())->toBeTrue();
});

test('upgrading protects and promotes the earliest existing user', function () {
    $migration = require database_path('migrations/2026_12_26_205239_add_user_access_controls_to_users_table.php');
    $migration->down();
    DB::table('users')->insert([
        ['name' => 'First', 'email' => 'first@example.com', 'password' => 'hash', 'type' => 'user'],
        ['name' => 'Second', 'email' => 'second@example.com', 'password' => 'hash', 'type' => 'admin'],
    ]);

    $migration->up();

    $this->assertDatabaseHas('users', ['email' => 'first@example.com', 'type' => 'admin', 'is_super_admin' => true]);
    $this->assertDatabaseHas('users', ['email' => 'second@example.com', 'is_super_admin' => false]);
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

test('admins can change permissions but cannot edit themselves in user management', function () {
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
    $this->put('/users/'.$admin->id, $payload)->assertForbidden();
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

test('login chooses a permitted landing page and rejects inactive users', function () {
    $user = User::factory()->create(['password' => 'correct-password']);
    $this->withSession(['url.intended' => url('/dashboard')])->post('/login', [
        'email' => $user->email, 'password' => 'correct-password',
    ])->assertRedirect('/profile');
    $this->post('/logout');

    $user->permissions()->create(['permission' => Permissions::Dashboard]);
    $this->withSession(['url.intended' => url('/profile')])->post('/login', [
        'email' => $user->email, 'password' => 'correct-password',
    ])->assertRedirect('/dashboard');
    $this->post('/logout');

    $user->is_active = false;
    $user->save();
    $this->post('/login', ['email' => $user->email, 'password' => 'correct-password'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('user management lists newest accounts first and protects self and the super administrator', function () {
    $owner = admin();
    $owner->is_super_admin = true;
    $owner->save();
    $admin = admin();
    $newest = User::factory()->create();
    $this->actingAs($admin)->get('/users')->assertInertia(fn (Assert $page) => $page
        ->where('users.0.id', $newest->id)
        ->where('users.1.id', $admin->id)
        ->where('users.2.id', $owner->id)
        ->where('users.2.is_super_admin', true));

    foreach ([$admin, $owner] as $protected) {
        $this->put("/users/{$protected->id}", [
            'name' => 'Changed', 'email' => $protected->email, 'type' => 'user',
            'is_active' => false, 'permissions' => [],
        ])->assertForbidden();
        $this->delete("/users/{$protected->id}")->assertForbidden();
        expect($protected->fresh()->is_active)->toBeTrue();
    }

    $this->actingAs($owner)->patch('/profile', ['name' => 'Owner updated', 'email' => $owner->email])->assertSessionHasNoErrors();
    expect($owner->fresh()->name)->toBe('Owner updated');
});

test('deactivation revokes tokens and invalidates old sessions even after reactivation', function () {
    $admin = admin();
    $user = User::factory()->create(['type' => 'admin', 'password' => 'correct-password']);
    $token = $user->createToken('reports', ['broadcast-reports:read']);
    $payload = ['name' => $user->name, 'email' => $user->email, 'type' => 'admin',
        'is_active' => false, 'permissions' => []];

    $this->actingAs($admin)->put("/users/{$user->id}", $payload)->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
    expect($user->fresh()->remember_token)->toBeNull();
    $this->actingAs($user->fresh())->withSession(['auth_session_version' => 0])->get('/profile')->assertRedirect('/login');
    $this->assertGuest();

    $payload['is_active'] = true;
    $this->actingAs($admin)->put("/users/{$user->id}", $payload)->assertSessionHasNoErrors();
    $this->actingAs($user->fresh())->withSession(['auth_session_version' => 0])->patch('/profile', [
        'name' => 'Should not change', 'email' => $user->email,
    ])->assertRedirect('/login');
    expect($user->fresh()->name)->toBe($user->name);

    $this->post('/login', ['email' => $user->email, 'password' => 'correct-password'])->assertRedirect('/dashboard');
    $this->get('/profile')->assertOk();
});

test('deleting users revokes tokens and denies their existing sessions without deleting their history', function () {
    $admin = admin();
    $user = User::factory()->create(['type' => 'admin']);
    $token = $user->createToken('reports', ['broadcast-reports:read']);

    $this->actingAs($admin)->delete("/users/{$user->id}")->assertSessionHasNoErrors();
    $this->assertSoftDeleted('users', ['id' => $user->id]);
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
    Auth::forgetGuards();
    $this->withToken($token->plainTextToken)->getJson('/api/v1/broadcasts')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id])
        ->get('/profile')->assertRedirect('/login');
});

test('deactivation removes only the target user database sessions', function () {
    $admin = admin();
    $user = User::factory()->create();
    config(['session.driver' => 'database']);
    DB::table('sessions')->insert([
        ['id' => 'target-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
        ['id' => 'other-session', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()],
    ]);

    $this->actingAs($admin)->put("/users/{$user->id}", [
        'name' => $user->name, 'email' => $user->email, 'type' => 'user',
        'is_active' => false, 'permissions' => [],
    ])->assertSessionHasNoErrors();

    $this->assertDatabaseMissing('sessions', ['id' => 'target-session']);
    $this->assertDatabaseHas('sessions', ['id' => 'other-session']);
});

test('template and translation permissions grant their menu actions independently of administration', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get('/templates')->assertForbidden();
    $this->get('/translations')->assertForbidden();
    $user->permissions()->createMany([
        ['permission' => Permissions::Templates],
        ['permission' => Permissions::Translations],
    ]);
    $this->get('/templates')->assertOk();
    $this->post('/templates', [])->assertSessionHasErrors('name');
    $this->get('/translations')->assertOk();
    $this->post('/translations', ['key' => 'custom.test', 'en' => 'Hello', 'ar' => 'مرحبا'])
        ->assertSessionHasNoErrors();
    $this->assertDatabaseHas('translations', ['key' => 'custom.test', 'locale' => 'en', 'value' => 'Hello']);
    $this->get('/users')->assertForbidden();
});

test('each menu route requires its corresponding permission', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    foreach ([
        ['/dashboard', Permissions::Dashboard],
        ['/inbox', Permissions::Inbox],
        ['/notifications', Permissions::Inbox],
        ['/activity', Permissions::BroadcastActivity],
        ['/contacts', Permissions::Contacts],
        ['/broadcasts', Permissions::Broadcasts],
        ['/templates', Permissions::Templates],
        ['/translations', Permissions::Translations],
        ['/settings', Permissions::Settings],
    ] as [$path, $permission]) {
        $this->get($path)->assertForbidden();
        $user->permissions()->create(['permission' => $permission]);
        $this->get($path)->assertOk();
        $user->permissions()->delete();
    }
    $this->get('/profile')->assertOk();
    $this->get('/users')->assertForbidden();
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
