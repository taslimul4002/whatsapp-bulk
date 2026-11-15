<?php

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('only administrators can create and revoke their own report tokens', function () {
    $admin = User::factory()->create(['type' => 'admin']);
    $other = User::factory()->create(['type' => 'admin']);
    $user = User::factory()->create();
    $this->actingAs($user)->postJson('/settings/api-tokens', ['name' => 'Denied'])->assertForbidden();
    $this->actingAs($admin)->postJson('/settings/api-tokens', ['name' => ''])->assertUnprocessable();
    $response = $this->postJson('/settings/api-tokens', ['name' => 'Reporter'])->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
    $plain = $response->json('token');
    expect($plain)->toBeString()->not->toBeEmpty();
    $token = $admin->tokens()->firstOrFail();
    expect($token->token)->not->toBe($plain);
    $this->actingAs($other)->delete("/settings/api-tokens/{$token->id}")->assertNotFound();
    $this->actingAs($admin)->delete("/settings/api-tokens/{$token->id}")->assertRedirect();
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
});

test('report api requires an admin bearer token with the report ability and honors revocation and demotion', function () {
    $admin = User::factory()->create(['type' => 'admin']);
    $workspace = Workspace::factory()->create();
    $id = DB::table('broadcasts')->insertGetId([
        'workspace_id' => $workspace->id, 'created_by' => $admin->id, 'request_id' => (string) Str::uuid(),
        'name' => 'Report', 'business_account_id' => '123', 'phone_number_id' => '456',
        'template_name' => 'hello', 'template_language' => 'en', 'scheduled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $token = $admin->createToken('reports', ['broadcast-reports:read']);
    $wrongAbility = $admin->createToken('other', ['other']);
    $ordinaryUser = User::factory()->create();
    $ordinaryToken = $ordinaryUser->createToken('reports', ['broadcast-reports:read']);
    $this->getJson('/api/v1/broadcasts')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($wrongAbility->plainTextToken)->getJson('/api/v1/broadcasts')->assertForbidden();
    Auth::forgetGuards();
    $this->withToken($ordinaryToken->plainTextToken)->getJson('/api/v1/broadcasts')->assertForbidden();
    Auth::forgetGuards();
    $this->withToken($token->plainTextToken)->getJson('/api/v1/broadcasts')->assertOk()->assertJsonPath('data.0.id', $id);
    Auth::forgetGuards();
    $this->withToken($token->plainTextToken)->getJson("/api/v1/broadcasts/{$id}")->assertOk()->assertJsonPath('broadcast.name', 'Report');
    $this->withToken($token->plainTextToken)->postJson('/api/v1/broadcasts', [])->assertMethodNotAllowed();
    $admin->forceFill(['type' => 'user'])->save();
    Auth::forgetGuards();
    $this->withToken($token->plainTextToken)->getJson('/api/v1/broadcasts')->assertForbidden();
    $admin->forceFill(['type' => 'admin'])->save();
    $token->accessToken->delete();
    Auth::forgetGuards();
    $this->withToken($token->plainTextToken)->getJson('/api/v1/broadcasts')->assertUnauthorized();
});

test('demoting an administrator revokes existing tokens permanently', function () {
    $admin = User::factory()->create(['type' => 'admin']);
    $target = User::factory()->create(['type' => 'admin']);
    $token = $target->createToken('reports', ['broadcast-reports:read']);
    $this->actingAs($admin)->put("/users/{$target->id}", [
        'name' => $target->name, 'email' => $target->email, 'type' => 'user', 'permissions' => [], 'workspaces' => [],
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
});
