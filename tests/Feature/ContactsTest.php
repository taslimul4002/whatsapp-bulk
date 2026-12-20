<?php

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\ContactTag;
use App\Models\User;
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

test('users with contacts permission manage global contacts and their consent and classifications', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $group = ContactGroup::factory()->create();
    $tag = ContactTag::factory()->create();
    $base = '/contacts';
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
    $base = '/contacts';

    $this->actingAs($user)->get('/contacts')->assertForbidden();
    $contact = Contact::factory()->create();
    $this->get("$base/{$contact->id}/profile")->assertForbidden();
    $this->post("$base/fields", ['name' => 'Private'])->assertForbidden();
    $this->put("$base/fields/1", ['name' => 'Private'])->assertForbidden();
    $this->delete("$base/fields/1")->assertForbidden();
    $this->put("$base/{$contact->id}/fields/1", ['value' => 'Private'])->assertForbidden();
    $this->post("$base/{$contact->id}/notes", ['body' => 'Private'])->assertForbidden();
    $this->delete("$base/{$contact->id}/notes/1")->assertForbidden();
    $this->post("$base/bulk-delete", ['contacts' => [$contact->id]])->assertForbidden();
});

test('contact profiles and custom fields are shared globally', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $contact = Contact::factory()->create(['company' => 'Acme']);
    $otherContact = Contact::factory()->create();
    $base = '/contacts';
    $this->actingAs($user);
    $this->post("$base/fields", ['name' => 'Region'])->assertSessionHasNoErrors();
    $field = DB::table('contact_custom_fields')->where('name', 'Region')->value('id');
    $otherField = DB::table('contact_custom_fields')->insertGetId(['name' => 'Secret']);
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
        ->has('fields', 2)->where('fields.0.name', 'Area')->where('fields.0.value', 'West')
        ->has('notes.data', 1)->where('notes.data.0.body', 'Follow up'));
    $this->get("$base/{$otherContact->id}/profile")->assertOk();
    $this->put("$base/fields/$otherField", ['name' => 'Stolen'])->assertSessionHasNoErrors();
    $this->delete("$base/fields/$otherField")->assertSessionHasNoErrors();
    $this->put("$base/{$contact->id}/fields/$otherField", ['value' => 'Stolen'])->assertNotFound();
    $this->put("$base/{$otherContact->id}/fields/$field", ['value' => 'Stolen'])->assertSessionHasNoErrors();
    $this->post("$base/{$otherContact->id}/notes", ['body' => 'Shared contact note'])->assertSessionHasNoErrors();
    $this->delete("$base/{$contact->id}/notes/$otherNote")->assertNotFound();
    $this->delete("$base/{$contact->id}/notes/$note")->assertSessionHasNoErrors();
    $this->put("$base/{$contact->id}/fields/$field", ['value' => ''])->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('contact_custom_values', ['contact_id' => $contact->id, 'field_id' => $field]);
    $this->put("$base/{$contact->id}/fields/$field", ['value' => 'West'])->assertSessionHasNoErrors();
    $this->delete("$base/fields/$field")->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('contact_custom_values', ['contact_id' => $contact->id, 'field_id' => $field]);
    $this->assertDatabaseHas('contact_notes', ['id' => $otherNote, 'body' => 'Secret']);
});

test('contact search, tag filtering and bulk deletion work globally and preserve consent', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $tag = ContactTag::factory()->create();
    $otherTag = ContactTag::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Searchable', 'company' => 'Unique Company', 'phone' => '+966501234567', 'opted_in' => false]);
    $contact->tags()->attach($tag);
    $field = DB::table('contact_custom_fields')->insertGetId(['name' => 'Region']);
    DB::table('contact_custom_values')->insert(['contact_id' => $contact->id, 'field_id' => $field, 'value' => 'West']);
    DB::table('contact_notes')->insert(['contact_id' => $contact->id, 'body' => 'A note']);
    Contact::factory()->count(26)->create();
    $otherContact = Contact::factory()->create();
    app(ContactOptOutService::class)->applyIncoming([
        'type' => 'text', 'from' => '966501234567', 'timestamp' => (string) now()->timestamp,
        'text' => ['body' => 'STOP'],
    ]);
    $base = '/contacts';
    $this->actingAs($user)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 25)->where('contacts.total', 28));
    $this->get("$base?page=2")->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 3)->where('contacts.current_page', 2));
    $this->get("$base?search=Unique&tag={$tag->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 1)->where('contacts.data.0.id', $contact->id));
    $this->get("$base?search=%25")->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 0));
    $this->get("$base?tag={$otherTag->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 0));
    $this->post("$base/bulk-delete", ['contacts' => [$contact->id, 99999]])->assertSessionHasErrors('contacts.1');
    $this->post("$base/bulk-delete", ['contacts' => [$contact->id, $contact->id]])->assertSessionHasErrors('contacts.0');
    $this->assertDatabaseHas('contacts', ['id' => $contact->id]);
    $this->post("$base/bulk-delete", ['contacts' => [$contact->id]])->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('contacts', ['id' => $contact->id]);
    $this->assertDatabaseMissing('contact_custom_values', ['contact_id' => $contact->id]);
    $this->assertDatabaseMissing('contact_notes', ['contact_id' => $contact->id]);
    $this->assertDatabaseHas('contacts', ['id' => $otherContact->id]);
    $this->assertDatabaseHas('contact_opt_outs', ['phone' => '+966501234567', 'opted_in_at' => null]);
});

test('contacts created by another permitted user are available across the CRM', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $contact = Contact::factory()->create();
    $group = ContactGroup::factory()->create();
    $tag = ContactTag::factory()->create();
    $base = '/contacts';
    $data = ['name' => 'Attempt', 'phone' => '+966501234567', 'email' => '', 'opted_in' => false, 'groups' => [], 'tags' => []];
    $this->actingAs($user)->get('/workspaces/1/contacts')->assertNotFound();
    $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 1)->where('contacts.data.0.id', $contact->id));
    $data['groups'] = [$group->id];
    $data['tags'] = [$tag->id];
    $this->post($base, $data)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('contacts', ['phone' => '+966501234567', 'name' => 'Attempt']);
    $this->put("$base/classifications/tags/{$tag->id}", ['name' => 'Changed'])->assertSessionHasNoErrors();
    $this->delete("$base/classifications/groups/{$group->id}")->assertSessionHasNoErrors();
    $this->assertDatabaseHas('contacts', ['id' => $contact->id, 'name' => $contact->name]);
});

test('administrators can manage global contacts', function () {
    $admin = User::factory()->create(['type' => 'admin']);
    $this->actingAs($admin)->get('/contacts')->assertOk();
    $this->post('/contacts', [
        'name' => 'Admin contact', 'phone' => '+966501234567', 'email' => null,
        'opted_in' => false, 'groups' => [], 'tags' => [],
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('contacts', ['name' => 'Admin contact']);
});

test('groups and tags support global creation update and deletion', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $base = '/contacts/classifications';
    $this->actingAs($user);
    foreach (['groups' => ContactGroup::class, 'tags' => ContactTag::class] as $kind => $model) {
        $this->post("$base/$kind", ['name' => 'First'])->assertSessionHasNoErrors();
        $item = $model::where('name', 'First')->firstOrFail();
        $this->post("$base/$kind", ['name' => 'First'])->assertSessionHasErrors('name');
        $this->put("$base/$kind/{$item->id}", ['name' => 'Changed'])->assertSessionHasNoErrors();
        expect($item->fresh()->name)->toBe('Changed');
        $this->delete("$base/$kind/{$item->id}")->assertSessionHasNoErrors();
        expect($model::find($item->id))->toBeNull();
    }
});

test('csv import updates matching contacts but preserves consent and rejects invalid files atomically', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $contact = Contact::factory()->create(['phone' => '+966501234567', 'opted_in' => false, 'company' => 'Preserved company']);
    $field = DB::table('contact_custom_fields')->insertGetId(['name' => 'Region']);
    DB::table('contact_custom_values')->insert(['contact_id' => $contact->id, 'field_id' => $field, 'value' => 'West']);
    DB::table('contact_notes')->insert(['contact_id' => $contact->id, 'body' => 'Preserved note']);
    $group = ContactGroup::factory()->create();
    $tag = ContactTag::factory()->create();
    $contact->groups()->attach($group);
    $contact->tags()->attach($tag);
    $base = '/contacts';
    $csv = "name,phone,email,opted_in\nUpdated,+966501234567,new@example.com,1\nNew,+966501234568,,1\n";
    $this->actingAs($user)->post("$base/import", ['file' => UploadedFile::fake()->createWithContent('contacts.csv', $csv)])->assertSessionHasNoErrors();
    expect($contact->fresh()->name)->toBe('Updated');
    expect($contact->fresh()->opted_in)->toBeFalse();
    expect($contact->fresh()->company)->toBe('Preserved company');
    $this->assertDatabaseHas('contact_custom_values', ['contact_id' => $contact->id, 'value' => 'West']);
    $this->assertDatabaseHas('contact_notes', ['contact_id' => $contact->id, 'body' => 'Preserved note']);
    expect($contact->groups()->count())->toBe(1);
    expect($contact->tags()->count())->toBe(1);
    expect(Contact::query()->where('phone', '+966501234568')->firstOrFail()->opted_in)->toBeTrue();
    $invalid = "name,phone,email,opted_in\nChanged,+966501234567,,1\nBad,abc,,1\n";
    $this->post("$base/import", ['file' => UploadedFile::fake()->createWithContent('contacts.csv', $invalid)])->assertSessionHasErrors('file');
    expect($contact->fresh()->name)->toBe('Updated');
    Contact::factory()->create(['name' => '=SUM(1,1)', 'phone' => '+966501234569']);
    Contact::factory()->create(['name' => 'Other contact']);
    $output = $this->get("$base/export/csv")->assertOk()->streamedContent();
    expect($output)->toContain('Updated')->toContain("'+966501234567")->toContain("'=SUM(1,1)")->toContain('Other contact')->not->toContain('Bad');
});

test('csv imports support optional contact columns and existing tags without changing consent', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $contact = Contact::factory()->create([
        'name' => 'Original',
        'phone' => '+966501234567',
        'email' => 'old@example.com',
        'company' => 'Old company',
        'opted_in' => false,
    ]);
    $vip = ContactTag::factory()->create(['name' => 'VIP']);
    $priority = ContactTag::factory()->create(['name' => 'Priority']);
    $contact->tags()->attach($vip);
    $csv = "phone,name,email,company,tags\n+966501234567,Updated,new@example.com,New company,\"VIP, Priority\"\n+966501234568,,,,\n";
    $base = '/contacts/import';

    $this->actingAs($user)->post($base, [
        'file' => UploadedFile::fake()->createWithContent('contacts.csv', $csv),
    ])->assertSessionHasNoErrors();

    expect($contact->fresh()->name)->toBe('Updated');
    expect($contact->fresh()->email)->toBe('new@example.com');
    expect($contact->fresh()->company)->toBe('New company');
    expect($contact->fresh()->opted_in)->toBeFalse();
    expect($contact->tags()->pluck('contact_tags.id')->sort()->values()->all())->toBe([$vip->id, $priority->id]);
    $created = Contact::query()->where('phone', '+966501234568')->firstOrFail();
    expect($created->name)->toBe('+966501234568');
    expect($created->email)->toBeNull();
    expect($created->opted_in)->toBeFalse();

    $invalidTags = "phone,name,company,tags\n+966501234567,Changed,Changed,VIP\n+966501234569,Invalid,,Missing\n";
    $this->post($base, [
        'file' => UploadedFile::fake()->createWithContent('contacts.csv', $invalidTags),
    ])->assertSessionHasErrors(['file' => 'contacts.unknown_tags']);

    expect($contact->fresh()->name)->toBe('Updated');
    $this->assertDatabaseMissing('contacts', ['phone' => '+966501234569']);

    $missingPhone = "name,email\nJane,jane@example.com\n";
    $this->post($base, [
        'file' => UploadedFile::fake()->createWithContent('contacts.csv', $missingPhone),
    ])->assertSessionHasErrors(['file' => 'contacts.invalid_csv_headers']);
});

test('xlsx import and export use real spreadsheets and reject formulas', function () {
    $user = User::factory()->create();
    $user->permissions()->create(['permission' => Permissions::Contacts]);
    $sheet = new Spreadsheet;
    $sheet->getActiveSheet()->fromArray([['name', 'phone', 'email', 'opted_in'], ['Excel', '+966501234567', '', '0']]);
    $sheet->getActiveSheet()->setCellValueExplicit('B2', '+966501234567', DataType::TYPE_STRING);
    $path = tempnam(sys_get_temp_dir(), 'contacts');
    try {
        (new Xlsx($sheet))->save($path);
        $this->actingAs($user)->post('/contacts/import', ['file' => new UploadedFile($path, 'contacts.xlsx', null, null, true)])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('contacts', ['name' => 'Excel']);
        $response = $this->get('/contacts/export/xlsx')->assertOk()->streamedContent();
        expect(substr($response, 0, 2))->toBe('PK');
        file_put_contents($path, $response);
        $export = IOFactory::load($path);
        expect($export->getActiveSheet()->getCell('B2')->getValue())->toBe('+966501234567');
        expect($export->getActiveSheet()->getCell('B2')->getDataType())->toBe(DataType::TYPE_STRING);
        $export->disconnectWorksheets();
        $sheet->getActiveSheet()->setCellValue('A2', '=1+1');
        (new Xlsx($sheet))->save($path);
        $this->post('/contacts/import', ['file' => new UploadedFile($path, 'contacts.xlsx', null, null, true)])->assertSessionHasErrors('file');
    } finally {
        $sheet->disconnectWorksheets();
        unlink($path);
    }
});

test('only an administrator can re-consent an opted-out number', function () {
    $contact = Contact::factory()->create([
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
    $member->permissions()->create(['permission' => Permissions::Contacts]);
    $base = '/contacts';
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
    app(ContactOptOutService::class)->applyIncoming([
        'type' => 'text',
        'from' => '966501234567',
        'timestamp' => (string) now()->timestamp,
        'text' => ['body' => 'STOP'],
    ]);
    $member = User::factory()->create();
    $member->permissions()->create(['permission' => Permissions::Contacts]);
    $csv = "name,phone,email,opted_in\nJane,+966501234567,,1\n";

    $this->actingAs($member)->post('/contacts/import', [
        'file' => UploadedFile::fake()->createWithContent('contacts.csv', $csv),
    ])->assertSessionHasErrors('file');

    $this->assertDatabaseMissing('contacts', ['phone' => '+966501234567']);
    $this->assertDatabaseHas('contact_opt_outs', ['phone' => '+966501234567', 'opted_in_at' => null]);
});

test('replaying an older opt-out message does not undo administrator re-consent', function () {
    $contact = Contact::factory()->create([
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
        ->put("/contacts/{$contact->id}", $data)
        ->assertSessionHasNoErrors();
    $optOuts->applyIncoming($stopMessage);

    expect($contact->fresh()->opted_in)->toBeTrue();
});
test('guests cannot access contacts', function () {
    $this->get('/contacts')->assertRedirect('/login');
    $this->get('/workspaces/1/contacts')->assertNotFound();
});
