<?php

use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\AuthenticatedSessionController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BroadcastActivityController;
use App\Http\Controllers\BroadcastController;
use App\Http\Controllers\ContactClassificationController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ContactProfileController;
use App\Http\Controllers\ContactTransferController;
use App\Http\Controllers\ConversationFlowController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\InboxPreferenceController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PayPalWebhookController;
use App\Http\Controllers\PipelineController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QuickReplyController;
use App\Http\Controllers\TranslationController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WhatsAppSettingsController;
use App\Http\Controllers\WhatsAppTemplateController;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Support\Permissions;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::redirect('/', '/dashboard');
Route::post('/locale/{locale}', [LocaleController::class, 'update'])->name('locale.update');
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->name('whatsapp.webhook');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])->name('whatsapp.webhook.receive');
Route::post('/webhooks/paypal', [PayPalWebhookController::class, 'receive'])->name('paypal.webhook');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('permission:'.Permissions::Dashboard)->name('dashboard');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'password'])->name('profile.password');
    Route::get('/settings', fn () => Inertia::render('Settings'))->middleware('permission:'.Permissions::Settings)->name('settings');
    Route::get('/settings/currency', [CurrencyController::class, 'index'])->middleware('permission:'.Permissions::Settings)->name('settings.currency');
    Route::middleware('permission:'.Permissions::Inbox)->group(function (): void {
        Route::get('/settings/inbox', [InboxPreferenceController::class, 'edit'])->name('settings.inbox');
        Route::put('/settings/inbox', [InboxPreferenceController::class, 'update'])->name('settings.inbox.update');
        Route::get('/settings/quick-replies', [QuickReplyController::class, 'index'])->name('settings.quick-replies');
        Route::post('/settings/quick-replies', [QuickReplyController::class, 'store'])->name('settings.quick-replies.store');
        Route::put('/settings/quick-replies/{quickReply}', [QuickReplyController::class, 'update'])->whereNumber('quickReply')->name('settings.quick-replies.update');
        Route::delete('/settings/quick-replies/{quickReply}', [QuickReplyController::class, 'destroy'])->whereNumber('quickReply')->name('settings.quick-replies.destroy');
    });
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::get('/contacts', [ContactController::class, 'index'])->middleware('permission:'.Permissions::Contacts)->name('contacts.index');
    Route::get('/pipelines', [PipelineController::class, 'index'])->middleware('permission:'.Permissions::Pipelines)->name('pipelines.index');
    Route::get('/broadcasts', [BroadcastController::class, 'index'])->middleware('permission:'.Permissions::Broadcasts)->name('broadcasts.index');
    Route::middleware('permission:'.Permissions::Flows)->group(function (): void {
        Route::get('/flows', [ConversationFlowController::class, 'index'])->name('flows.index');
        Route::post('/flows', [ConversationFlowController::class, 'store'])->name('flows.store');
        Route::get('/flows/{flow}', [ConversationFlowController::class, 'show'])->whereNumber('flow')->name('flows.show');
        Route::put('/flows/{flow}', [ConversationFlowController::class, 'update'])->whereNumber('flow')->name('flows.update');
        Route::patch('/flows/{flow}', [ConversationFlowController::class, 'toggle'])->whereNumber('flow')->name('flows.toggle');
        Route::delete('/flows/{flow}', [ConversationFlowController::class, 'destroy'])->whereNumber('flow')->name('flows.destroy');
    });
    Route::prefix('/notifications')->middleware('permission:'.Permissions::Inbox)->group(function (): void {
        Route::get('/', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::post('/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
    });
    Route::middleware('permission:'.Permissions::BroadcastActivity)->group(function (): void {
        Route::get('/activity', [BroadcastActivityController::class, 'index'])->name('activity.index');
        Route::post('/activity/notifications/{notification}/read', [BroadcastActivityController::class, 'read'])->name('activity.notifications.read');
    });
    Route::prefix('/inbox')->middleware('permission:'.Permissions::Inbox)->group(function (): void {
        Route::get('/contacts', [InboxController::class, 'contacts'])->name('inbox.contacts');
        Route::post('/conversations', [InboxController::class, 'start'])->name('inbox.start');
        Route::get('/{conversation?}', [InboxController::class, 'index'])->whereNumber('conversation')->name('inbox.index');
        Route::patch('/{conversation}', [InboxController::class, 'update'])->whereNumber('conversation')->name('inbox.update');
        Route::post('/{conversation}/read', [InboxController::class, 'markRead'])->whereNumber('conversation')->name('inbox.read');
        Route::get('/{conversation}/media/{message}', [InboxController::class, 'media'])->whereNumber(['conversation', 'message'])->name('inbox.media');
        Route::post('/{conversation}/notes', [InboxController::class, 'note'])->whereNumber('conversation')->name('inbox.notes');
        Route::post('/{conversation}/messages', [InboxController::class, 'send'])->whereNumber('conversation')->name('inbox.send');
        Route::post('/{conversation}/media', [InboxController::class, 'sendMedia'])->whereNumber('conversation')->name('inbox.send-media');
        Route::post('/{conversation}/templates', [InboxController::class, 'sendTemplate'])->whereNumber('conversation')->name('inbox.send-template');
    });
    Route::prefix('/broadcasts')->middleware('permission:'.Permissions::Broadcasts)->group(function (): void {
        Route::post('/', [BroadcastController::class, 'store'])->name('broadcasts.store');
        Route::post('/drafts', [BroadcastController::class, 'saveDraft'])->name('broadcasts.drafts.store');
        Route::post('/audience/import', [BroadcastController::class, 'importAudience'])->name('broadcasts.audience.import');
        Route::post('/audience/preview', [BroadcastController::class, 'previewAudience'])->name('broadcasts.audience.preview');
        Route::post('/media', [BroadcastController::class, 'uploadMedia'])->name('broadcasts.media.upload');
        Route::get('/media/{media}', [BroadcastController::class, 'previewMedia'])->whereNumber('media')->name('broadcasts.media.preview');
        Route::get('/{broadcast}', [BroadcastController::class, 'show'])->whereNumber('broadcast')->name('broadcasts.show');
        Route::post('/{broadcast}/recipients/{recipient}/retry', [BroadcastController::class, 'retry'])->whereNumber(['broadcast', 'recipient'])->name('broadcasts.retry');
        Route::post('/{broadcast}/recipients/{recipient}/resolve', [BroadcastController::class, 'resolve'])->whereNumber(['broadcast', 'recipient'])->name('broadcasts.resolve');
    });

    Route::prefix('/contacts')->middleware('permission:'.Permissions::Contacts)->group(function (): void {
        Route::post('/', [ContactController::class, 'store'])->name('contacts.store');
        Route::post('/import', [ContactTransferController::class, 'import'])->name('contacts.import');
        Route::get('/export/{format}', [ContactTransferController::class, 'export'])->name('contacts.export');
        Route::post('/bulk-delete', [ContactController::class, 'bulkDestroy'])->name('contacts.bulk-delete');
        Route::post('/fields', [ContactProfileController::class, 'storeField'])->name('contacts.fields.store');
        Route::put('/fields/{field}', [ContactProfileController::class, 'updateField'])->whereNumber('field')->name('contacts.fields.update');
        Route::delete('/fields/{field}', [ContactProfileController::class, 'destroyField'])->whereNumber('field')->name('contacts.fields.destroy');
        Route::get('/{contact}/profile', [ContactProfileController::class, 'show'])->whereNumber('contact')->name('contacts.profile');
        Route::put('/{contact}/fields/{field}', [ContactProfileController::class, 'saveValue'])->whereNumber(['contact', 'field'])->name('contacts.values.update');
        Route::post('/{contact}/notes', [ContactProfileController::class, 'storeNote'])->whereNumber('contact')->name('contacts.notes.store');
        Route::delete('/{contact}/notes/{note}', [ContactProfileController::class, 'destroyNote'])->whereNumber(['contact', 'note'])->name('contacts.notes.destroy');
        Route::post('/classifications/{kind}', [ContactClassificationController::class, 'store'])->name('contacts.classifications.store');
        Route::put('/classifications/{kind}/{classification}', [ContactClassificationController::class, 'update'])->name('contacts.classifications.update');
        Route::delete('/classifications/{kind}/{classification}', [ContactClassificationController::class, 'destroy'])->name('contacts.classifications.destroy');
        Route::put('/{contact}', [ContactController::class, 'update'])->whereNumber('contact')->name('contacts.update');
        Route::delete('/{contact}', [ContactController::class, 'destroy'])->whereNumber('contact')->name('contacts.destroy');
    });

    Route::prefix('/pipelines')->middleware('permission:'.Permissions::Pipelines)->group(function (): void {
        Route::post('/', [PipelineController::class, 'store'])->name('pipelines.store');
        Route::put('/{pipeline}', [PipelineController::class, 'update'])->whereNumber('pipeline')->name('pipelines.update');
        Route::delete('/{pipeline}', [PipelineController::class, 'destroy'])->whereNumber('pipeline')->name('pipelines.destroy');
        Route::post('/{pipeline}/stages', [PipelineController::class, 'storeStage'])->whereNumber('pipeline')->name('pipelines.stages.store');
        Route::put('/{pipeline}/stages/{stage}', [PipelineController::class, 'updateStage'])->whereNumber(['pipeline', 'stage'])->name('pipelines.stages.update');
        Route::delete('/{pipeline}/stages/{stage}', [PipelineController::class, 'destroyStage'])->whereNumber(['pipeline', 'stage'])->name('pipelines.stages.destroy');
        Route::post('/{pipeline}/deals', [PipelineController::class, 'storeDeal'])->whereNumber('pipeline')->name('pipelines.deals.store');
        Route::put('/{pipeline}/deals/{deal}', [PipelineController::class, 'updateDeal'])->whereNumber(['pipeline', 'deal'])->name('pipelines.deals.update');
        Route::patch('/{pipeline}/deals/{deal}/stage', [PipelineController::class, 'moveDeal'])->whereNumber(['pipeline', 'deal'])->name('pipelines.deals.move');
        Route::delete('/{pipeline}/deals/{deal}', [PipelineController::class, 'destroyDeal'])->whereNumber(['pipeline', 'deal'])->name('pipelines.deals.destroy');
    });

    Route::middleware('admin')->group(function (): void {
        Route::get('/settings/api-tokens', [ApiTokenController::class, 'index'])->name('api-tokens.index');
        Route::post('/settings/api-tokens', [ApiTokenController::class, 'store'])->name('api-tokens.store');
        Route::delete('/settings/api-tokens/{token}', [ApiTokenController::class, 'destroy'])->whereNumber('token')->name('api-tokens.destroy');
        Route::get('/dashboard/recipients.csv', [DashboardController::class, 'export'])->name('dashboard.export');
        Route::get('/settings/billing', [BillingController::class, 'index'])->name('billing.index');
        Route::post('/settings/billing/plans', [BillingController::class, 'storePlan'])->name('billing.plans.store');
        Route::put('/settings/billing/plans/{plan}', [BillingController::class, 'updatePlan'])->whereNumber('plan')->name('billing.plans.update');
        Route::post('/settings/billing/purchases', [BillingController::class, 'purchase'])->name('billing.purchase');
        Route::post('/settings/billing/purchases/{purchase}/checkout', [BillingController::class, 'checkout'])->whereNumber('purchase')->name('billing.checkout');
        Route::post('/settings/billing/purchases/{purchase}/capture', [BillingController::class, 'capture'])->whereNumber('purchase')->name('billing.capture');
        Route::post('/settings/billing/purchases/{purchase}/refund', [BillingController::class, 'refund'])->whereNumber('purchase')->name('billing.refund');

        Route::get('/templates', [WhatsAppTemplateController::class, 'index'])->name('templates.index');
        Route::post('/templates', [WhatsAppTemplateController::class, 'store'])->name('templates.store');
        Route::post('/templates/sync', [WhatsAppTemplateController::class, 'sync'])->name('templates.sync');
        Route::put('/templates/{template}', [WhatsAppTemplateController::class, 'update'])->name('templates.update');
        Route::delete('/templates/{template}', [WhatsAppTemplateController::class, 'destroy'])->name('templates.destroy');
        Route::post('/templates/{template}/submit', [WhatsAppTemplateController::class, 'submit'])->name('templates.submit');
        Route::post('/templates/{template}/recover', [WhatsAppTemplateController::class, 'recover'])->name('templates.recover');

        Route::get('/settings/whatsapp', [WhatsAppSettingsController::class, 'edit'])->name('settings.whatsapp');
        Route::put('/settings/whatsapp', [WhatsAppSettingsController::class, 'update'])->name('settings.whatsapp.update');
        Route::post('/settings/whatsapp/test', [WhatsAppSettingsController::class, 'test'])->name('settings.whatsapp.test');

        Route::patch('/settings/currency/preference', [CurrencyController::class, 'updatePreference'])->name('settings.currency.preference');
        Route::post('/settings/currency', [CurrencyController::class, 'store'])->name('settings.currency.store');
        Route::delete('/settings/currency/{currency}', [CurrencyController::class, 'destroy'])->name('settings.currency.destroy');

        Route::get('/translations', [TranslationController::class, 'index'])->name('translations.index');
        Route::post('/translations', [TranslationController::class, 'store'])->name('translations.store');
        Route::put('/translations/{key}', [TranslationController::class, 'update'])
            ->where('key', '[a-z0-9._-]+')
            ->name('translations.update');
        Route::get('/translations/export', [TranslationController::class, 'export'])->name('translations.export');
    });
});
