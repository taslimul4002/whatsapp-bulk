<?php

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function templateAccount(): WhatsAppAccount
{
    $account = new WhatsAppAccount;
    $account->id = 1;
    $account->forceFill([
        'business_account_id' => '123', 'phone_number_id' => '456', 'api_version' => 'v22.0',
        'access_token' => 'secret', 'app_secret' => 'app-secret', 'verify_token' => 'verify',
    ])->save();

    return $account;
}

function templateInput(): array
{
    return [
        'name' => 'order_update', 'language' => 'en_US', 'category' => 'UTILITY',
        'header_format' => 'IMAGE', 'header_text' => '', 'header_example' => 'uploaded-handle',
        'body' => 'Hello {{1}}, order {{2}}', 'body_examples' => ['Jane', '123'],
        'footer' => 'Thank you', 'buttons' => [
            ['type' => 'URL', 'text' => 'View order', 'value' => 'https://example.com/order'],
            ['type' => 'PHONE_NUMBER', 'text' => 'Call', 'value' => '+12345678901'],
            ['type' => 'QUICK_REPLY', 'text' => 'Thanks', 'value' => ''],
        ],
    ];
}

function remoteTemplate(array $changes = []): array
{
    return array_replace([
        'id' => '987', 'name' => 'order_update', 'language' => 'en_US',
        'category' => 'UTILITY', 'status' => 'APPROVED',
        'components' => [['type' => 'BODY', 'text' => 'Approved']],
    ], $changes);
}

test('only administrators can upload template images', function () {
    $file = UploadedFile::fake()->image('thobe.jpg');
    $this->postJson('/templates/image', ['file' => $file])->assertUnauthorized();
    $this->actingAs(User::factory()->create())->postJson('/templates/image', ['file' => $file])->assertForbidden();
});

test('template images are uploaded to Meta and return a handle', function () {
    templateAccount();
    $image = UploadedFile::fake()->image('thobe.jpg');
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/v22.0/app/uploads*' => Http::response(['id' => 'upload:abc123?sig=xyz']),
        'graph.facebook.com/v22.0/upload:*' => Http::response(['h' => '4:example-handle']),
    ]);

    $this->actingAs(User::factory()->create(['type' => 'admin']));
    $response = $this->postJson('/templates/image', ['file' => $image])
        ->assertOk()->assertExactJson(['handle' => '4:example-handle']);
    $this->post('/templates', [...templateInput(), 'header_example' => $response->json('handle')])->assertSessionHasNoErrors();
    expect(WhatsAppTemplate::firstOrFail()->components[0]['example']['header_handle'])->toBe(['4:example-handle']);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/app/uploads')
        && $request->hasHeader('Authorization', 'OAuth secret')
        && str_contains($request->url(), 'file_type=image%2Fjpeg')
        && str_contains($request->url(), 'file_length='.$image->getSize()));
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/upload:abc123?sig=xyz')
        && $request->hasHeader('file_offset', '0')
        && $request->hasHeader('Authorization', 'OAuth secret')
        && $request->body() === file_get_contents($image->getRealPath()));
    Http::assertSentCount(2);
});

test('template image uploads reject invalid files and Meta failures', function () {
    templateAccount();
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['type' => 'admin']));
    $this->postJson('/templates/image', ['file' => UploadedFile::fake()->create('file.pdf', 10, 'application/pdf')])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->postJson('/templates/image', ['file' => UploadedFile::fake()->image('large.jpg')->size(5121)])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    Http::assertNothingSent();

    Http::fake(['graph.facebook.com/v22.0/app/uploads*' => Http::response(['error' => ['code' => 100]], 400)]);
    $this->postJson('/templates/image', ['file' => UploadedFile::fake()->image('thobe.jpg')])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    Http::assertSentCount(1);
});

test('an invalid Meta upload session is never followed', function () {
    templateAccount();
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/v22.0/app/uploads*' => Http::response(['id' => 'https://example.test/'])]);

    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->postJson('/templates/image', ['file' => UploadedFile::fake()->image('thobe.png')])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    Http::assertSentCount(1);
});

test('template image upload reports a failed file transfer', function () {
    templateAccount();
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/v22.0/app/uploads*' => Http::response(['id' => 'upload:abc123']),
        'graph.facebook.com/v22.0/upload:*' => Http::response(['error' => ['code' => 100]], 400),
    ]);

    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->postJson('/templates/image', ['file' => UploadedFile::fake()->image('thobe.jpg')])
        ->assertUnprocessable()->assertJsonValidationErrors(['file' => 'templates.image_upload_failed']);
    Http::assertSentCount(2);
});

test('template image upload rejects an empty Meta handle', function () {
    templateAccount();
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/v22.0/app/uploads*' => Http::response(['id' => 'upload:abc123']),
        'graph.facebook.com/v22.0/upload:*' => Http::response(['h' => '']),
    ]);

    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->postJson('/templates/image', ['file' => UploadedFile::fake()->image('thobe.png')])
        ->assertUnprocessable()->assertJsonValidationErrors(['file' => 'templates.image_upload_failed']);
    Http::assertSentCount(2);
});

test('template image upload reports a connection failure', function () {
    templateAccount();
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/v22.0/app/uploads*' => Http::failedConnection()]);

    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->postJson('/templates/image', ['file' => UploadedFile::fake()->image('thobe.jpg')])
        ->assertUnprocessable()->assertJsonValidationErrors(['file' => 'templates.image_upload_failed']);
    Http::assertSentCount(1);
});

test('template endpoints require administrators', function () {
    $template = WhatsAppTemplate::factory()->create();
    $this->get('/templates')->assertRedirect('/login');
    $this->actingAs(User::factory()->create());
    $this->get('/templates')->assertForbidden();
    $this->post('/templates', templateInput())->assertForbidden();
    $this->post('/templates/sync')->assertForbidden();
    $this->post("/templates/{$template->id}/submit")->assertForbidden();
    $this->post("/templates/{$template->id}/recover")->assertForbidden();
    $this->put("/templates/{$template->id}", templateInput())->assertForbidden();
    $this->delete("/templates/{$template->id}")->assertForbidden();
});

test('administrators can create edit preview and delete rich drafts', function () {
    templateAccount();
    $this->actingAs(User::factory()->create(['type' => 'admin']));
    $this->post('/templates', templateInput())->assertSessionHasNoErrors();
    $template = WhatsAppTemplate::firstOrFail();
    expect($template->components)->toBe([
        ['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['uploaded-handle']]],
        ['type' => 'BODY', 'text' => 'Hello {{1}}, order {{2}}', 'example' => ['body_text' => [['Jane', '123']]]],
        ['type' => 'FOOTER', 'text' => 'Thank you'],
        ['type' => 'BUTTONS', 'buttons' => [
            ['type' => 'URL', 'text' => 'View order', 'url' => 'https://example.com/order'],
            ['type' => 'PHONE_NUMBER', 'text' => 'Call', 'phone_number' => '+12345678901'],
            ['type' => 'QUICK_REPLY', 'text' => 'Thanks'],
        ]],
    ]);
    $this->get('/templates')->assertInertia(fn (Assert $page) => $page->component('Templates')->where('templates.0.components.1.text', 'Hello {{1}}, order {{2}}'));
    $this->put("/templates/{$template->id}", [...templateInput(), 'body' => 'Updated', 'body_examples' => []])->assertSessionHasNoErrors();
    expect($template->fresh()->components[1]['text'])->toBe('Updated');
    $this->delete("/templates/{$template->id}")->assertSessionHasNoErrors();
    $this->assertModelMissing($template);
});

test('draft validation rejects invalid examples media and buttons', function () {
    templateAccount();
    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->post('/templates', [...templateInput(), 'header_example' => '', 'body_examples' => ['one'], 'buttons' => [['type' => 'URL', 'text' => 'Link', 'value' => 'javascript:alert(1)']]])
        ->assertSessionHasErrors(['header_example', 'body_examples', 'buttons.0.value']);
    $this->assertDatabaseCount('whats_app_templates', 0);
});

test('text headers include a variable example', function () {
    templateAccount();
    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->post('/templates', [...templateInput(), 'header_format' => 'TEXT', 'header_text' => 'Hi {{1}}', 'header_example' => 'Jane'])
        ->assertSessionHasNoErrors();
    expect(WhatsAppTemplate::firstOrFail()->components[0])->toBe([
        'type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hi {{1}}', 'example' => ['header_text' => ['Jane']],
    ]);
});

test('arabic template content is preserved in drafts and Meta submission', function () {
    templateAccount();
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/v22.0/123/message_templates' => Http::response(['id' => '987', 'status' => 'PENDING'])]);
    $this->actingAs(User::factory()->create(['type' => 'admin']));
    $this->post('/templates', [
        ...templateInput(),
        'name' => 'thobe_offer', 'language' => 'ar', 'category' => 'MARKETING',
        'header_format' => 'TEXT', 'header_text' => 'أهلاً {{1}}', 'header_example' => 'أحمد',
        'body' => 'مرحباً {{1}}، اكتشف مجموعتنا الجديدة.', 'body_examples' => ['أحمد'],
        'footer' => 'شكراً لزيارتك', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'عرض المزيد', 'value' => '']],
    ])->assertSessionHasNoErrors();
    $template = WhatsAppTemplate::firstOrFail();
    $components = [
        ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'أهلاً {{1}}', 'example' => ['header_text' => ['أحمد']]],
        ['type' => 'BODY', 'text' => 'مرحباً {{1}}، اكتشف مجموعتنا الجديدة.', 'example' => ['body_text' => [['أحمد']]]],
        ['type' => 'FOOTER', 'text' => 'شكراً لزيارتك'],
        ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'عرض المزيد']]],
    ];
    expect($template->components)->toBe($components);

    $this->post("/templates/{$template->id}/submit")->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $request) => $request['language'] === 'ar' && $request['components'] === $components);
});

test('whatsapp body formatting is preserved in the draft and Meta submission', function () {
    templateAccount();
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/v22.0/123/message_templates' => Http::response(['id' => '987', 'status' => 'PENDING'])]);
    $body = '*Hello {{1}}* _offer_ ~old~ ```code```';
    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->post('/templates', [...templateInput(), 'body' => $body, 'body_examples' => ['Jane']])
        ->assertSessionHasNoErrors();
    $template = WhatsAppTemplate::firstOrFail();
    expect($template->components[1]['text'])->toBe($body);

    $this->post("/templates/{$template->id}/submit")->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => $request['components'][1]['text'] === $body);
});

test('dynamic url buttons save their example for Meta submission', function () {
    templateAccount();
    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->post('/templates', [...templateInput(), 'buttons' => [
            ['type' => 'URL', 'text' => 'Shop now', 'value' => 'https://example.com/offers/{{1}}', 'example' => 'thobe'],
        ]])->assertSessionHasNoErrors();

    expect(WhatsAppTemplate::firstOrFail()->components[3]['buttons'][0])->toBe([
        'type' => 'URL', 'text' => 'Shop now', 'url' => 'https://example.com/offers/{{1}}', 'example' => ['thobe'],
    ]);
});

test('dynamic url buttons require a sample and only allow a final variable', function () {
    templateAccount();
    $this->actingAs(User::factory()->create(['type' => 'admin']));
    $this->post('/templates', [...templateInput(), 'buttons' => [
        ['type' => 'URL', 'text' => 'Shop', 'value' => 'https://example.com/{{1}}'],
    ]])->assertSessionHasErrors(['buttons.0.example' => 'templates.url_example_required']);
    $this->post('/templates', [...templateInput(), 'buttons' => [
        ['type' => 'URL', 'text' => 'Shop', 'value' => 'https://example.com/{{1}}/more', 'example' => 'sale'],
    ]])->assertSessionHasErrors(['buttons.0.value' => 'templates.invalid_button_url']);

    $this->assertDatabaseCount('whats_app_templates', 0);
});

test('submission sends rich components and locks submitted records', function () {
    templateAccount();
    $template = WhatsAppTemplate::factory()->create(['components' => [['type' => 'BODY', 'text' => 'Hello']]]);
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/v22.0/123/message_templates' => Http::response(['id' => '987', 'status' => 'PENDING'])]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/templates/{$template->id}/submit")->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['components'][0]['text'] === 'Hello' && $request['name'] === $template->name);
    $this->assertDatabaseHas('whats_app_templates', ['id' => $template->id, 'meta_id' => '987', 'status' => 'PENDING']);
    $this->delete("/templates/{$template->id}")->assertConflict();
    $this->put("/templates/{$template->id}", templateInput())->assertConflict();
    $this->post("/templates/{$template->id}/submit")->assertConflict();
});

test('uncertain submission is not retried as a draft', function () {
    templateAccount();
    $template = WhatsAppTemplate::factory()->create();
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/v22.0/123/message_templates' => Http::failedConnection()]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/templates/{$template->id}/submit")
        ->assertSessionHasErrors(['meta' => 'templates.submit_unknown']);
    $this->assertDatabaseHas('whats_app_templates', ['id' => $template->id, 'status' => 'SUBMISSION_UNKNOWN']);
    $this->post("/templates/{$template->id}/submit")->assertConflict();
    Http::assertSentCount(1);
});

test('a rejected submission leaves the draft editable', function () {
    templateAccount();
    $template = WhatsAppTemplate::factory()->create();
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/v22.0/123/message_templates' => Http::response(['error' => ['code' => 100]], 400)]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post("/templates/{$template->id}/submit")
        ->assertSessionHasErrors(['meta' => 'templates.submit_failed']);
    $this->assertDatabaseHas('whats_app_templates', ['id' => $template->id, 'status' => 'DRAFT']);
    Http::assertSentCount(1);
});

test('recovery requires an uncertain or old in-flight submission', function () {
    templateAccount();
    $template = WhatsAppTemplate::factory()->create(['status' => 'SUBMITTING']);
    $this->actingAs(User::factory()->create(['type' => 'admin']))
        ->post("/templates/{$template->id}/recover")->assertSessionHasErrors(['meta' => 'templates.recover_unavailable']);
    $template->forceFill(['status' => 'SUBMISSION_UNKNOWN'])->save();
    $this->post("/templates/{$template->id}/recover")->assertSessionHasNoErrors();
    $this->assertDatabaseHas('whats_app_templates', ['id' => $template->id, 'status' => 'DRAFT']);
});

test('sync fetches all pages and reconciles uncertain drafts', function () {
    templateAccount();
    $template = WhatsAppTemplate::factory()->create(['name' => 'order_update', 'status' => 'SUBMISSION_UNKNOWN']);
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/v22.0/123/message_templates*' => Http::sequence()
        ->push(['data' => [remoteTemplate()], 'paging' => ['next' => 'https://example.invalid/', 'cursors' => ['after' => 'cursor']]])
        ->push(['data' => [remoteTemplate(['id' => '988', 'name' => 'other'])]])]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post('/templates/sync')->assertSessionHasNoErrors();
    $this->assertDatabaseHas('whats_app_templates', ['id' => $template->id, 'meta_id' => '987', 'status' => 'APPROVED']);
    $this->assertDatabaseHas('whats_app_templates', ['meta_id' => '988', 'name' => 'other']);
    Http::assertSentCount(2);
});

test('sync failure imports no partial pages', function () {
    templateAccount();
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/v22.0/123/message_templates*' => Http::sequence()
        ->push(['data' => [remoteTemplate()], 'paging' => ['next' => 'next', 'cursors' => ['after' => 'cursor']]])
        ->push(['error' => 'failure'], 500)]);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->post('/templates/sync')->assertSessionHasErrors(['meta' => 'templates.sync_failed']);
    $this->assertDatabaseCount('whats_app_templates', 0);
    Http::assertSentCount(2);
});

test('signed status webhooks update only matching accounts and ignore older events', function () {
    templateAccount();
    $template = WhatsAppTemplate::factory()->create(['meta_id' => '987', 'status' => 'PENDING']);
    Queue::fake();
    $payload = ['object' => 'whatsapp_business_account', 'entry' => [[
        'id' => '123', 'time' => 100, 'changes' => [[
            'field' => 'message_template_status_update',
            'value' => ['message_template_id' => 987, 'event' => 'REJECTED', 'reason' => 'INVALID_FORMAT'],
        ]],
    ]]];
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $this->call('POST', '/webhooks/whatsapp', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'),
    ], $body)->assertOk();
    Queue::assertPushed(ProcessWhatsAppWebhook::class, fn ($job) => $job->payload === $payload);
    (new ProcessWhatsAppWebhook($payload, '123', '456'))->handle();
    $this->assertDatabaseHas('whats_app_templates', ['id' => $template->id, 'status' => 'REJECTED', 'reason' => 'INVALID_FORMAT']);
    $payload['entry'][0]['time'] = 99;
    $payload['entry'][0]['changes'][0]['value']['event'] = 'APPROVED';
    (new ProcessWhatsAppWebhook($payload, '123', '456'))->handle();
    $this->assertDatabaseHas('whats_app_templates', ['id' => $template->id, 'status' => 'REJECTED']);
    $payload['entry'][0]['id'] = '999';
    $payload['entry'][0]['time'] = 101;
    (new ProcessWhatsAppWebhook($payload, '123', '456'))->handle();
    $this->assertDatabaseHas('whats_app_templates', ['id' => $template->id, 'status' => 'REJECTED']);
});

test('invalid template status webhooks are rejected without queuing', function () {
    templateAccount();
    Queue::fake();
    $payload = ['object' => 'whatsapp_business_account', 'entry' => [[
        'id' => '123', 'changes' => [[
            'field' => 'message_template_status_update',
            'value' => ['message_template_id' => 987, 'event' => 'APPROVED'],
        ]],
    ]]];
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $this->call('POST', '/webhooks/whatsapp', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'),
    ], $body)->assertBadRequest();
    Queue::assertNothingPushed();
});

test('records belonging to a previous account cannot be modified', function () {
    templateAccount();
    $template = WhatsAppTemplate::factory()->create(['business_account_id' => '999']);
    $this->actingAs(User::factory()->create(['type' => 'admin']))->delete("/templates/{$template->id}")->assertNotFound();
    $this->post("/templates/{$template->id}/submit")->assertNotFound();
    $this->assertModelExists($template);
});
