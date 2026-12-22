<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $translations = [
            'inbox.pending' => ['Pending', 'قيد الانتظار'],
            'inbox.download_media' => ['Download', 'تنزيل'],
            'inbox.new_message' => ['New message', 'رسالة جديدة'],
            'inbox.new_message_help' => ['Choose a contact to open an existing conversation or start one with an approved template. New contacts must be opted in.', 'اختر جهة اتصال لفتح محادثة موجودة أو بدء محادثة بقالب معتمد. يجب موافقة جهات الاتصال الجديدة على الرسائل.'],
            'inbox.load_contacts_failed' => ['Could not load contacts. Try searching again.', 'تعذر تحميل جهات الاتصال. حاول البحث مرة أخرى.'],
            'inbox.loading' => ['Loading...', 'جارٍ التحميل...'],
            'inbox.no_contacts' => ['No contacts found.', 'لم يتم العثور على جهات اتصال.'],
            'inbox.select_template' => ['Choose a template', 'اختر قالباً'],
            'inbox.template' => ['Template', 'قالب'],
            'inbox.no_templates' => ['No approved templates are available for this account.', 'لا توجد قوالب معتمدة لهذا الحساب.'],
            'inbox.template_header' => ['Header variable', 'متغير الترويسة'],
            'inbox.template_body' => ['Body variable', 'متغير نص الرسالة'],
            'inbox.template_button' => ['Button URL variable', 'متغير رابط الزر'],
            'inbox.template_header_file' => ['Template header attachment', 'مرفق ترويسة القالب'],
            'inbox.template_unsupported' => ['This template contains unsupported components or variables.', 'يحتوي هذا القالب على مكونات أو متغيرات غير مدعومة.'],
            'inbox.template_unavailable' => ['Select an approved template for this account.', 'اختر قالباً معتمداً لهذا الحساب.'],
            'inbox.template_values_required' => ['Enter every template variable.', 'أدخل جميع متغيرات القالب.'],
            'inbox.template_media_required' => ['Choose a file matching the template header format.', 'اختر ملفاً يطابق نوع ترويسة القالب.'],
            'inbox.attach_file' => ['Attach a file or image', 'إرفاق ملف أو صورة'],
            'inbox.attach_image' => ['Attach an image', 'إرفاق صورة'],
            'inbox.remove_attachment' => ['Remove attachment', 'إزالة المرفق'],
            'inbox.invalid_media' => ['This file type or size is not supported.', 'نوع الملف أو حجمه غير مدعوم.'],
            'inbox.upload_failed' => ['The attachment could not be uploaded to WhatsApp.', 'تعذر رفع المرفق إلى واتساب.'],
            'inbox.contact_opted_out' => ['This contact has not opted in or has opted out of messages.', 'لم توافق جهة الاتصال على الرسائل أو ألغت موافقتها.'],
            'inbox.window_closed_templates' => ['The 24-hour reply window is closed. Choose an approved template to send a message.', 'نافذة الرد لمدة ٢٤ ساعة مغلقة. اختر قالباً معتمداً لإرسال رسالة.'],
            'inbox.update_failed' => ['Could not update the conversation.', 'تعذر تحديث المحادثة.'],
            'inbox.back' => ['Back to conversations', 'العودة إلى المحادثات'],
            'inbox.more_filters' => ['Filters', 'عوامل التصفية'],
            'inbox.conversation_filter' => ['Conversation filter', 'تصفية المحادثات'],
            'inbox.all' => ['All', 'الكل'],
            'inbox.waiting_reply' => ['Waiting for reply', 'بانتظار الرد'],
            'inbox.window_closing' => ['Reply window closing', 'نافذة الرد توشك على الإغلاق'],
        ];
        foreach ($translations as $key => [$english, $arabic]) {
            foreach (['en' => $english, 'ar' => $arabic] as $locale => $value) {
                DB::table('translations')->insertOrIgnore([
                    'locale' => $locale, 'key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Keep translations, including any edits made after this migration.
    }
};
