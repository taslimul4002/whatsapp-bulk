<?php

use App\Models\Contact;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('workspace members can manage pipelines stages and deals and see analytics by currency', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->workspaces()->attach($workspace);
    $user->permissions()->createMany([['permission' => Permissions::Pipelines], ['permission' => Permissions::Contacts]]);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'name' => 'Jane']);
    DB::table('currencies')->insert(['code' => 'USD']);
    $base = "/workspaces/{$workspace->id}/pipelines";

    $this->actingAs($user)->post($base, ['name' => 'Sales'])->assertSessionHasNoErrors();
    $pipeline = DB::table('pipelines')->value('id');
    $url = "$base/$pipeline";
    $this->post($base, ['name' => 'Renewals'])->assertSessionHasNoErrors();
    $this->put($url, ['name' => 'New sales'])->assertSessionHasNoErrors();
    $this->post("$url/stages", ['name' => 'Lead', 'position' => 10, 'outcome' => 'open'])->assertSessionHasNoErrors();
    $lead = DB::table('pipeline_stages')->where('name', 'Lead')->value('id');
    $this->post("$url/stages", ['name' => 'Closed', 'position' => 20, 'outcome' => 'won'])->assertSessionHasNoErrors();
    $closed = DB::table('pipeline_stages')->where('name', 'Closed')->value('id');
    $this->put("$url/stages/$closed", ['name' => 'Won', 'position' => 30, 'outcome' => 'won'])->assertSessionHasNoErrors();
    $data = ['title' => 'First deal', 'stage_id' => $lead, 'value' => '100.50', 'currency' => 'SAR', 'description' => 'Follow up', 'contact_id' => $contact->id];
    $this->post("$url/deals", $data)->assertSessionHasNoErrors();
    $deal = DB::table('deals')->value('id');
    $this->delete("$url/stages/$lead")->assertSessionHasErrors('stage');
    $this->patch("$url/deals/$deal/stage", ['stage_id' => $closed])->assertSessionHasNoErrors();
    $this->delete("$url/stages/$lead")->assertSessionHasNoErrors();
    $this->post("$url/deals", [...$data, 'title' => 'Dollar deal', 'stage_id' => $closed, 'value' => '25', 'currency' => 'USD'])->assertSessionHasNoErrors();
    $this->put("$url/deals/$deal", [...$data, 'stage_id' => $closed, 'title' => 'Updated deal'])->assertSessionHasNoErrors();
    $this->get("$base?pipeline=$pipeline")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Pipelines')->has('pipelines', 2)->has('stages', 1)->has('deals', 2)
        ->where('deals.0.title', 'Updated deal')->where('deals.0.contact.name', 'Jane')
        ->has('analytics', 2)->where('analytics.0.currency', 'SAR')->where('analytics.0.deal_count', 1)
        ->where('analytics.0.total_value', fn ($value) => (float) $value === 100.5)
        ->where('analytics.1.currency', 'USD')->where('analytics.1.deal_count', 1)
        ->where('analytics.1.total_value', fn ($value) => (float) $value === 25.0));
    $this->assertDatabaseHas('deals', ['id' => $deal, 'stage_id' => $closed, 'contact_id' => $contact->id]);
    $this->delete("$url/deals/$deal")->assertSessionHasNoErrors();
    $this->delete($url)->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('deals', ['pipeline_id' => $pipeline]);
    $this->assertDatabaseMissing('pipeline_stages', ['pipeline_id' => $pipeline]);
});

test('pipeline routes enforce permissions workspace and nested resource isolation', function () {
    $user = User::factory()->create();
    $own = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $user->workspaces()->attach($own);
    $this->get('/pipelines')->assertRedirect('/login');
    $this->actingAs($user)->get('/pipelines')->assertForbidden();
    $user->permissions()->createMany([['permission' => Permissions::Pipelines], ['permission' => Permissions::Contacts]]);
    $otherPipeline = DB::table('pipelines')->insertGetId(['workspace_id' => $other->id, 'name' => 'Private']);
    $ownPipeline = DB::table('pipelines')->insertGetId(['workspace_id' => $own->id, 'name' => 'Own']);
    $otherStage = DB::table('pipeline_stages')->insertGetId(['pipeline_id' => $otherPipeline, 'name' => 'Private']);
    $ownStage = DB::table('pipeline_stages')->insertGetId(['pipeline_id' => $ownPipeline, 'name' => 'Own']);
    $otherContact = Contact::factory()->create(['workspace_id' => $other->id]);
    $otherDeal = DB::table('deals')->insertGetId(['pipeline_id' => $otherPipeline, 'stage_id' => $otherStage, 'title' => 'Private', 'value' => 1, 'currency' => 'SAR']);
    $ownDeal = DB::table('deals')->insertGetId(['pipeline_id' => $ownPipeline, 'stage_id' => $ownStage, 'title' => 'Own', 'value' => 1, 'currency' => 'SAR']);
    $base = "/workspaces/{$own->id}/pipelines/$ownPipeline";
    $data = ['title' => 'Deal', 'stage_id' => $ownStage, 'value' => '1', 'currency' => 'SAR', 'contact_id' => $otherContact->id];

    $this->get("/workspaces/{$other->id}/pipelines")->assertNotFound();
    $this->get("/workspaces/{$own->id}/pipelines?pipeline=$otherPipeline")->assertNotFound();
    $this->put("/workspaces/{$own->id}/pipelines/$otherPipeline", ['name' => 'Stolen'])->assertNotFound();
    $this->put("$base/stages/$otherStage", ['name' => 'Stolen', 'position' => 1, 'outcome' => 'open'])->assertNotFound();
    $this->delete("$base/deals/$otherDeal")->assertNotFound();
    $this->post("$base/deals", $data)->assertSessionHasErrors('contact_id');
    $this->post("$base/deals", [...$data, 'contact_id' => null, 'stage_id' => $otherStage])->assertSessionHasErrors('stage_id');
    $this->patch("$base/deals/$otherDeal/stage", ['stage_id' => $ownStage])->assertNotFound();
    $this->patch("$base/deals/$ownDeal/stage", ['stage_id' => $otherStage])->assertSessionHasErrors('stage_id');
    $this->assertDatabaseHas('deals', ['id' => $ownDeal, 'stage_id' => $ownStage]);
    $this->post("$base/deals", [...$data, 'contact_id' => null, 'value' => '-1', 'currency' => 'BAD'])->assertSessionHasErrors(['value', 'currency']);
    $this->assertDatabaseHas('deals', ['id' => $otherDeal, 'title' => 'Private']);
});

test('contact and inbox details are shown only with their respective permissions', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->workspaces()->attach($workspace);
    $user->permissions()->create(['permission' => Permissions::Pipelines]);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'phone' => '+123456789', 'name' => 'Private contact']);
    $conversation = DB::table('inbox_conversations')->insertGetId(['business_account_id' => '1', 'phone_number_id' => '2', 'customer_phone' => '123456789']);
    $pipeline = DB::table('pipelines')->insertGetId(['workspace_id' => $workspace->id, 'name' => 'Sales']);
    $stage = DB::table('pipeline_stages')->insertGetId(['pipeline_id' => $pipeline, 'name' => 'Lead']);
    $deal = DB::table('deals')->insertGetId(['pipeline_id' => $pipeline, 'stage_id' => $stage, 'contact_id' => $contact->id, 'title' => 'Deal', 'value' => 10, 'currency' => 'SAR']);
    $base = "/workspaces/{$workspace->id}/pipelines";
    $url = "$base/$pipeline/deals/$deal";
    $data = ['title' => 'Updated', 'stage_id' => $stage, 'value' => '10', 'currency' => 'SAR', 'description' => ''];
    $this->actingAs($user)->get($base)->assertInertia(fn (Assert $page) => $page
        ->has('contacts', 0)->where('deals.0.contact', null)->missing('deals.0.contact_id')->has('deals.0.conversations', 0));
    $this->put($url, [...$data, 'contact_id' => null])->assertForbidden();
    $this->put($url, $data)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('deals', ['id' => $deal, 'contact_id' => $contact->id]);
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $this->get($base)->assertInertia(fn (Assert $page) => $page->where('deals.0.contact.name', 'Private contact')->has('deals.0.conversations', 0));
    $user->permissions()->create(['permission' => Permissions::Inbox]);
    $this->get($base)->assertInertia(fn (Assert $page) => $page->where('deals.0.conversations.0.id', $conversation));
});

test('deals retain their currency when it is removed from available currencies', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->workspaces()->attach($workspace);
    $user->permissions()->create(['permission' => Permissions::Pipelines]);
    $pipeline = DB::table('pipelines')->insertGetId(['workspace_id' => $workspace->id, 'name' => 'Sales']);
    $stage = DB::table('pipeline_stages')->insertGetId(['pipeline_id' => $pipeline, 'name' => 'Lead']);
    $deal = DB::table('deals')->insertGetId(['pipeline_id' => $pipeline, 'stage_id' => $stage, 'title' => 'Deal', 'value' => 10, 'currency' => 'USD']);
    $base = "/workspaces/{$workspace->id}/pipelines/$pipeline/deals";
    $data = ['title' => 'Updated', 'stage_id' => $stage, 'value' => '10', 'currency' => 'USD'];

    $this->actingAs($user)->put("$base/$deal", $data)->assertSessionHasNoErrors();
    $this->post($base, $data)->assertSessionHasErrors('currency');
    $this->assertDatabaseHas('deals', ['id' => $deal, 'currency' => 'USD', 'title' => 'Updated']);
});
