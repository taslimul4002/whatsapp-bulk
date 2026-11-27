<?php

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\ContactTag;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ContactOptOutService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class);

test('workspace members can manage contacts and their consent and classifications', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->workspaces()->attach($workspace);
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $group = ContactGroup::factory()->create(['workspace_id' => $workspace->id]);
    $tag = ContactTag::factory()->create(['workspace_id' => $workspace->id]);
    $base = "/workspaces/{$workspace->id}/contacts";
    $data = ['name' => 'Jane', 'phone' => '+966501234567', 'email' => 'jane@example.com', 'company' => 'Example Ltd', 'opted_in' => true, 'groups' => [$group->id], 'tags' => [$tag->id]];

    $this->actingAs($user)->post($base, $data)->assertSessionHasNoErrors();
    $contact = Contact::firstOrFail();
    expect($contact->company)->toBe('Example Ltd');
    expect($contact->opted_in)->toBeTrue();
    expect($contact->groups()->pluck('contact_groups.id')->all())->toBe([$group->id]);
    expect($contact->tags()->pluck('contact_tags.id')->all())->toBe([$tag->id]);
    $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contacts')->has('contacts.data', 1)->where('contacts.data.0.name', 'Jane'));

    $data['opted_in'] = false;
    $data['company'] = 'New Company';
    $data['groups'] = [];
    $this->put("$base/{$contact->id}", $data)->assertSessionHasNoErrors();
    expect($contact->fresh()->opted_in)->toBeFalse();
    expect($contact->fresh()->company)->toBe('New Company');
    expect($contact->groups()->count())->toBe(0);
    $this->delete("$base/{$contact->id}")->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('contacts', ['id' => $contact->id]);
});

test('contact routes require the contacts permission', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->workspaces()->attach($workspace);
    $base = "/workspaces/{$workspace->id}/contacts";

    $this->actingAs($user)->get('/contacts')->assertForbidden();
    $this->get($base)->assertForbidden();
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id]);
    $this->get("$base/{$contact->id}/profile")->assertForbidden();
    $this->post("$base/fields", ['name' => 'Private'])->assertForbidden();
    $this->put("$base/fields/1", ['name' => 'Private'])->assertForbidden();
    $this->delete("$base/fields/1")->assertForbidden();
    $this->put("$base/{$contact->id}/fields/1", ['value' => 'Private'])->assertForbidden();
    $this->post("$base/{$contact->id}/notes", ['body' => 'Private'])->assertForbidden();
    $this->delete("$base/{$contact->id}/notes/1")->assertForbidden();
    $this->post("$base/bulk-delete", ['contacts' => [$contact->id]])->assertForbidden();
});

test('contact profiles and custom fields remain workspace scoped', function () {
    $user = User::factory()->create();
    $own = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $user->workspaces()->attach($own);
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $contact = Contact::factory()->create(['workspace_id' => $own->id, 'company' => 'Acme']);
    $otherContact = Contact::factory()->create(['workspace_id' => $other->id]);
    $base = "/workspaces/{$own->id}/contacts";
    $otherBase = "/workspaces/{$other->id}/contacts";
    $this->actingAs($user);
    $this->post("$base/fields", ['name' => 'Region'])->assertSessionHasNoErrors();
    $field = DB::table('contact_custom_fields')->where('workspace_id', $own->id)->value('id');
    $otherField = DB::table('contact_custom_fields')->insertGetId(['workspace_id' => $other->id, 'name' => 'Secret']);
    $this->post("$base/fields", ['name' => 'Region'])->assertSessionHasErrors('name');
    $this->put("$base/fields/$field", ['name' => 'Area'])->assertSessionHasNoErrors();
    $this->put("$base/{$contact->id}/fields/$field", ['value' => 'West'])->assertSessionHasNoErrors();
    $this->post("$base/{$contact->id}/notes", ['body' => 'Follow up'])->assertSessionHasNoErrors();
    $this->post("$base/{$contact->id}/notes", ['body' => ''])->assertSessionHasErrors('body');
    $this->put("$base/{$contact->id}/fields/$field", ['value' => str_repeat('x', 4001)])->assertSessionHasErrors('value');
    $note = DB::table('contact_notes')->where('contact_id', $contact->id)->value('id');
    $otherNote = DB::table('contact_notes')->insertGetId(['contact_id' => $otherContact->id, 'body' => 'Secret']);
    $this->get("$base/{$contact->id}/profile")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('ContactProfile')->where('contact.company', 'Acme')
        ->has('fields', 1)->where('fields.0.name', 'Area')->where('fields.0.value', 'West')
        ->has('notes.data', 1)->where('notes.data.0.body', 'Follow up'));
    $this->get("$otherBase/{$otherContact->id}/profile")->assertNotFound();
    $this->get("$base/{$otherContact->id}/profile")->assertNotFound();
    $this->put("$base/fields/$otherField", ['name' => 'Stolen'])->assertNotFound();
    $this->delete("$base/fields/$otherField")->assertNotFound();
    $this->put("$base/{$contact->id}/fields/$otherField", ['value' => 'Stolen'])->assertNotFound();
    $this->put("$base/{$otherContact->id}/fields/$field", ['value' => 'Stolen'])->assertNotFound();
    $this->post("$base/{$otherContact->id}/notes", ['body' => 'Stolen'])->assertNotFound();
    $this->delete("$base/{$contact->id}/notes/$otherNote")->assertNotFound();
    $this->post("$otherBase/fields", ['name' => 'Stolen'])->assertNotFound();
    $this->delete("$base/{$contact->id}/notes/$note")->assertSessionHasNoErrors();
    $this->put("$base/{$contact->id}/fields/$field", ['value' => ''])->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('contact_custom_values', ['contact_id' => $contact->id, 'field_id' => $field]);
    $this->put("$base/{$contact->id}/fields/$field", ['value' => 'West'])->assertSessionHasNoErrors();
    $this->delete("$base/fields/$field")->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('contact_custom_values', ['contact_id' => $contact->id, 'field_id' => $field]);
    $this->assertDatabaseHas('contact_notes', ['id' => $otherNote, 'body' => 'Secret']);
});

test('contact search tag filtering and page scoped bulk deletion protect other workspaces and consent', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $user->workspaces()->attach($workspace);
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $tag = ContactTag::factory()->create(['workspace_id' => $workspace->id]);
    $otherTag = ContactTag::factory()->create(['workspace_id' => $other->id]);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'name' => 'Searchable', 'company' => 'Unique Company', 'phone' => '+966501234567', 'opted_in' => false]);
    $contact->tags()->attach($tag);
    $field = DB::table('contact_custom_fields')->insertGetId(['workspace_id' => $workspace->id, 'name' => 'Region']);
    DB::table('contact_custom_values')->insert(['contact_id' => $contact->id, 'field_id' => $field, 'value' => 'West']);
    DB::table('contact_notes')->insert(['contact_id' => $contact->id, 'body' => 'A note']);
    Contact::factory()->count(26)->create(['workspace_id' => $workspace->id]);
    $otherContact = Contact::factory()->create(['workspace_id' => $other->id]);
    app(ContactOptOutService::class)->applyIncoming([
        'type' => 'text', 'from' => '966501234567', 'timestamp' => (string) now()->timestamp,
        'text' => ['body' => 'STOP'],
    ]);
    $base = "/workspaces/{$workspace->id}/contacts";
    $this->actingAs($user)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 25)->where('contacts.total', 27));
    $this->get("$base?page=2")->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 2)->where('contacts.current_page', 2));
    $this->get("$base?search=Unique&tag={$tag->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 1)->where('contacts.data.0.id', $contact->id));
    $this->get("$base?search=%25")->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 0));
    $this->get("$base?tag={$otherTag->id}")->assertSessionHasErrors('tag');
    $this->post("$base/bulk-delete", ['contacts' => [$contact->id, $otherContact->id]])->assertSessionHasErrors('contacts.1');
    $this->post("$base/bulk-delete", ['contacts' => [$contact->id, $contact->id]])->assertSessionHasErrors('contacts.0');
    $this->assertDatabaseHas('contacts', ['id' => $contact->id]);
    $this->post("$base/bulk-delete", ['contacts' => [$contact->id]])->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('contacts', ['id' => $contact->id]);
    $this->assertDatabaseMissing('contact_custom_values', ['contact_id' => $contact->id]);
    $this->assertDatabaseMissing('contact_notes', ['contact_id' => $contact->id]);
    $this->assertDatabaseHas('contacts', ['id' => $otherContact->id]);
    $this->assertDatabaseHas('contact_opt_outs', ['phone' => '+966501234567', 'opted_in_at' => null]);
});

test('workspace isolation covers contact reads writes classifications and transfers', function () {
    $user = User::factory()->create();
    $own = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $user->workspaces()->attach($own);
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $contact = Contact::factory()->create(['workspace_id' => $other->id]);
    $group = ContactGroup::factory()->create(['workspace_id' => $other->id]);
    $tag = ContactTag::factory()->create(['workspace_id' => $other->id]);
    $ownBase = "/workspaces/{$own->id}/contacts";
    $otherBase = "/workspaces/{$other->id}/contacts";
    $data = ['name' => 'Attempt', 'phone' => '+966501234567', 'email' => '', 'opted_in' => false, 'groups' => [], 'tags' => []];
    $this->actingAs($user)->get($otherBase)->assertNotFound();
    $this->get('/contacts')->assertOk()->assertInertia(fn (Assert $page) => $page->has('workspaces', 1)->where('workspaces.0.id', $own->id));
    $this->post($otherBase, $data)->assertNotFound();
    $this->get("$otherBase/export/csv")->assertNotFound();
    $this->post("$otherBase/import", [])->assertNotFound();
    $this->post("$otherBase/classifications/groups", ['name' => 'x'])->assertNotFound();
    $this->delete("$ownBase/{$contact->id}")->assertNotFound();
    $this->put("$ownBase/{$contact->id}", $data)->assertNotFound();
    $this->delete("$ownBase/classifications/groups/{$group->id}")->assertNotFound();
    $this->put("$ownBase/classifications/tags/{$tag->id}", ['name' => 'Changed'])->assertNotFound();
    $data['groups'] = [$group->id];
    $data['tags'] = [$tag->id];
    $this->post($ownBase, $data)->assertSessionHasErrors(['groups.0', 'tags.0']);
    $this->assertDatabaseHas('contacts', ['id' => $contact->id, 'name' => $contact->name]);
});

test('administrators can manage contacts without workspace membership', function () {
    $admin = User::factory()->create(['type' => 'admin']);
    $workspace = Workspace::factory()->create();
    $this->actingAs($admin)->get("/workspaces/{$workspace->id}/contacts")->assertOk();
    $this->post("/workspaces/{$workspace->id}/contacts", [
        'name' => 'Admin contact', 'phone' => '+966501234567', 'email' => null,
        'opted_in' => false, 'groups' => [], 'tags' => [],
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('contacts', ['workspace_id' => $workspace->id, 'name' => 'Admin contact']);
});

test('groups and tags support scoped creation update and deletion', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->workspaces()->attach($workspace);
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $base = "/workspaces/{$workspace->id}/contacts/classifications";
    $this->actingAs($user);
    foreach (['groups' => ContactGroup::class, 'tags' => ContactTag::class] as $kind => $model) {
        $this->post("$base/$kind", ['name' => 'First'])->assertSessionHasNoErrors();
        $item = $model::where('workspace_id', $workspace->id)->firstOrFail();
        $this->post("$base/$kind", ['name' => 'First'])->assertSessionHasErrors('name');
        $this->put("$base/$kind/{$item->id}", ['name' => 'Changed'])->assertSessionHasNoErrors();
        expect($item->fresh()->name)->toBe('Changed');
        $this->delete("$base/$kind/{$item->id}")->assertSessionHasNoErrors();
        expect($model::find($item->id))->toBeNull();
    }
});

test('csv import updates matching contacts but preserves consent and rejects invalid files atomically', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->workspaces()->attach($workspace);
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'phone' => '+966501234567', 'opted_in' => false, 'company' => 'Preserved company']);
    $field = DB::table('contact_custom_fields')->insertGetId(['workspace_id' => $workspace->id, 'name' => 'Region']);
    DB::table('contact_custom_values')->insert(['contact_id' => $contact->id, 'field_id' => $field, 'value' => 'West']);
    DB::table('contact_notes')->insert(['contact_id' => $contact->id, 'body' => 'Preserved note']);
    $group = ContactGroup::factory()->create(['workspace_id' => $workspace->id]);
    $tag = ContactTag::factory()->create(['workspace_id' => $workspace->id]);
    $contact->groups()->attach($group);
    $contact->tags()->attach($tag);
    $base = "/workspaces/{$workspace->id}/contacts";
    $csv = "name,phone,email,opted_in\nUpdated,+966501234567,new@example.com,1\nNew,+966501234568,,1\n";
    $this->actingAs($user)->post("$base/import", ['file' => UploadedFile::fake()->createWithContent('contacts.csv', $csv)])->assertSessionHasNoErrors();
    expect($contact->fresh()->name)->toBe('Updated');
    expect($contact->fresh()->opted_in)->toBeFalse();
    expect($contact->fresh()->company)->toBe('Preserved company');
    $this->assertDatabaseHas('contact_custom_values', ['contact_id' => $contact->id, 'value' => 'West']);
    $this->assertDatabaseHas('contact_notes', ['contact_id' => $contact->id, 'body' => 'Preserved note']);
    expect($contact->groups()->count())->toBe(1);
    expect($contact->tags()->count())->toBe(1);
    expect($workspace->contacts()->where('phone', '+966501234568')->firstOrFail()->opted_in)->toBeTrue();
    $invalid = "name,phone,email,opted_in\nChanged,+966501234567,,1\nBad,abc,,1\n";
    $this->post("$base/import", ['file' => UploadedFile::fake()->createWithContent('contacts.csv', $invalid)])->assertSessionHasErrors('file');
    expect($contact->fresh()->name)->toBe('Updated');
    Contact::factory()->create(['workspace_id' => $workspace->id, 'name' => '=SUM(1,1)', 'phone' => '+966501234569']);
    Contact::factory()->create(['name' => 'Other workspace secret']);
    $output = $this->get("$base/export/csv")->assertOk()->streamedContent();
    expect($output)->toContain('Updated')->toContain("'+966501234567")->toContain("'=SUM(1,1)")->not->toContain('Other workspace secret')->not->toContain('Bad');
});

test('xlsx import and export use real spreadsheets and reject formulas', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->workspaces()->attach($workspace);
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $sheet = new Spreadsheet;
    $sheet->getActiveSheet()->fromArray([['name', 'phone', 'email', 'opted_in'], ['Excel', '+966501234567', '', '0']]);
    $sheet->getActiveSheet()->setCellValueExplicit('B2', '+966501234567', DataType::TYPE_STRING);
    $path = tempnam(sys_get_temp_dir(), 'contacts');
    try {
        (new Xlsx($sheet))->save($path);
        $this->actingAs($user)->post("/workspaces/{$workspace->id}/contacts/import", ['file' => new UploadedFile($path, 'contacts.xlsx', null, null, true)])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('contacts', ['workspace_id' => $workspace->id, 'name' => 'Excel']);
        $response = $this->get("/workspaces/{$workspace->id}/contacts/export/xlsx")->assertOk()->streamedContent();
        expect(substr($response, 0, 2))->toBe('PK');
        file_put_contents($path, $response);
        $export = IOFactory::load($path);
        expect($export->getActiveSheet()->getCell('B2')->getValue())->toBe('+966501234567');
        expect($export->getActiveSheet()->getCell('B2')->getDataType())->toBe(DataType::TYPE_STRING);
        $export->disconnectWorksheets();
        $sheet->getActiveSheet()->setCellValue('A2', '=1+1');
        (new Xlsx($sheet))->save($path);
        $this->post("/workspaces/{$workspace->id}/contacts/import", ['file' => new UploadedFile($path, 'contacts.xlsx', null, null, true)])->assertSessionHasErrors('file');
    } finally {
        $sheet->disconnectWorksheets();
        unlink($path);
    }
});

test('only an administrator can re-consent an opted-out number', function () {
    $workspace = Workspace::factory()->create();
    $contact = Contact::factory()->create([
        'workspace_id' => $workspace->id,
        'phone' => '+966501234567',
        'opted_in' => true,
    ]);
    app(ContactOptOutService::class)->applyIncoming([
        'type' => 'text',
        'from' => '966501234567',
        'timestamp' => (string) now()->timestamp,
        'text' => ['body' => 'STOP'],
    ]);
    $member = User::factory()->create();
    $member->workspaces()->attach($workspace);
    $member->permissions()->create(['permission' => Permissions::Contacts]);
    $base = "/workspaces/{$workspace->id}/contacts";
    $data = ['name' => $contact->name, 'phone' => $contact->phone, 'email' => $contact->email, 'opted_in' => true, 'groups' => [], 'tags' => []];

    $this->actingAs($member)->put("$base/{$contact->id}", $data)->assertSessionHasErrors('opted_in');
    expect($contact->fresh()->opted_in)->toBeFalse();

    $admin = User::factory()->create(['type' => 'admin']);
    $this->actingAs($admin)->put("$base/{$contact->id}", $data)->assertSessionHasNoErrors();

    expect($contact->fresh()->opted_in)->toBeTrue();
    $this->assertDatabaseHas('contact_opt_outs', ['phone' => $contact->phone]);
    expect(DB::table('contact_opt_outs')->where('phone', $contact->phone)->value('opted_in_at'))->not->toBeNull();
});

test('contact imports cannot restore an opted-out number without administrator consent', function () {
    $workspace = Workspace::factory()->create();
    app(ContactOptOutService::class)->applyIncoming([
        'type' => 'text',
        'from' => '966501234567',
        'timestamp' => (string) now()->timestamp,
        'text' => ['body' => 'STOP'],
    ]);
    $member = User::factory()->create();
    $member->workspaces()->attach($workspace);
    $member->permissions()->create(['permission' => Permissions::Contacts]);
    $csv = "name,phone,email,opted_in\nJane,+966501234567,,1\n";

    $this->actingAs($member)->post("/workspaces/{$workspace->id}/contacts/import", [
        'file' => UploadedFile::fake()->createWithContent('contacts.csv', $csv),
    ])->assertSessionHasErrors('file');

    $this->assertDatabaseMissing('contacts', ['workspace_id' => $workspace->id, 'phone' => '+966501234567']);
    $this->assertDatabaseHas('contact_opt_outs', ['phone' => '+966501234567', 'opted_in_at' => null]);
});

test('replaying an older opt-out message does not undo administrator re-consent', function () {
    $workspace = Workspace::factory()->create();
    $contact = Contact::factory()->create([
        'workspace_id' => $workspace->id,
        'phone' => '+966501234567',
        'opted_in' => true,
    ]);
    $stopMessage = [
        'type' => 'text',
        'from' => '966501234567',
        'timestamp' => (string) now()->subMinute()->timestamp,
        'text' => ['body' => 'STOP'],
    ];
    $optOuts = app(ContactOptOutService::class);
    $optOuts->applyIncoming($stopMessage);
    $data = ['name' => $contact->name, 'phone' => $contact->phone, 'email' => $contact->email, 'opted_in' => true, 'groups' => [], 'tags' => []];

    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->put("/workspaces/{$workspace->id}/contacts/{$contact->id}", $data)
        ->assertSessionHasNoErrors();
    $optOuts->applyIncoming($stopMessage);

    expect($contact->fresh()->opted_in)->toBeTrue();
});
test('guests cannot access contacts', function () {
    $this->get('/contacts')->assertRedirect('/login');
    $workspace = Workspace::factory()->create();
    $this->get("/workspaces/{$workspace->id}/contacts")->assertRedirect('/login');
});
