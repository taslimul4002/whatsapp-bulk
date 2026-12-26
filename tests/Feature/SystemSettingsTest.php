<?php

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->brandingTestDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'namaa-branding-test-'.Str::random(20);
    config(['filesystems.disks.local.root' => $this->brandingTestDirectory]);
    Storage::forgetDisk('local');
});

afterEach(function () {
    Storage::forgetDisk('local');
    File::deleteDirectory($this->brandingTestDirectory);
});

test('system settings require permission and only administrators can change branding', function () {
    $this->get('/settings/system')->assertRedirect('/login');
    $this->post('/settings/system', ['name' => 'New name'])->assertRedirect('/login');

    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Settings]);
    $this->actingAs($user)->get('/settings/system')->assertOk();
    $this->post('/settings/system', ['name' => 'New name'])->assertForbidden();
    $this->assertDatabaseCount('system_settings', 0);
});

test('branding uploads and name are shared on login and authenticated pages', function () {
    $admin = User::factory()->create(['type' => 'admin']);
    $images = [];
    foreach (['login_logo_light', 'login_logo_dark', 'system_logo_light', 'system_logo_dark', 'favicon'] as $field) {
        $images[$field] = UploadedFile::fake()->image("$field.png");
    }

    $this->actingAs($admin)->post('/settings/system', ['name' => 'Example', ...$images])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'flash.system_saved');
    $settings = DB::table('system_settings')->first();
    expect($settings->name)->toBe('Example');
    foreach (array_keys($images) as $field) {
        Storage::disk('local')->assertExists($settings->$field);
    }

    $url = '/branding/'.basename($settings->login_logo_light);
    $this->get('/profile')->assertInertia(fn (Assert $page) => $page
        ->where('branding.name', 'Example')->where('branding.login_logo_light', $url)
        ->where('branding.favicon', '/branding/'.basename($settings->favicon))
        ->where('flash.success', 'flash.system_saved'));
    $this->post('/logout');
    $this->get('/login')->assertInertia(fn (Assert $page) => $page
        ->where('branding.name', 'Example')->where('branding.login_logo_light', $url));
    $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get('/branding/not-found.png')->assertNotFound();
});

test('images can be replaced or removed and other images are retained', function () {
    $admin = User::factory()->create(['type' => 'admin']);
    $this->actingAs($admin)->post('/settings/system', [
        'name' => 'Example',
        'login_logo_light' => UploadedFile::fake()->image('light.png'),
        'login_logo_dark' => UploadedFile::fake()->image('dark.png'),
        'favicon' => UploadedFile::fake()->image('icon.png'),
    ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.system_saved');
    $old = DB::table('system_settings')->first();

    $this->post('/settings/system', [
        'name' => 'Updated',
        'login_logo_light' => UploadedFile::fake()->image('replacement.png'),
        'remove_favicon' => true,
    ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.system_saved');
    $settings = DB::table('system_settings')->first();
    expect($settings->name)->toBe('Updated')
        ->and($settings->login_logo_light)->not->toBe($old->login_logo_light)
        ->and($settings->login_logo_dark)->toBe($old->login_logo_dark)
        ->and($settings->favicon)->toBeNull();
    Storage::disk('local')->assertMissing([$old->login_logo_light, $old->favicon]);
    Storage::disk('local')->assertExists([$settings->login_logo_light, $settings->login_logo_dark]);
});

test('invalid system names and image uploads are rejected', function () {
    $admin = User::factory()->create(['type' => 'admin']);
    $this->actingAs($admin)->post('/settings/system', [
        'name' => '',
        'favicon' => UploadedFile::fake()->create('file.txt', 1, 'text/plain'),
    ])->assertSessionHasErrors(['name', 'favicon']);
    $this->post('/settings/system', [
        'name' => 'Example',
        'login_logo_light' => UploadedFile::fake()->image('large.png')->size(2049),
    ])->assertSessionHasErrors('login_logo_light');
    $this->assertDatabaseCount('system_settings', 0);
});
