<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('broadcast_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_id')->unique();
            $table->json('data');
            $table->foreignId('broadcast_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('broadcast_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_id')->index();
            $table->string('type', 16);
            $table->string('path');
            $table->string('mime', 100);
            $table->string('filename');
            $table->string('meta_id')->nullable();
            $table->string('phone_number_id', 32)->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->uuid('upload_token')->nullable();
            $table->timestamp('uploading_at')->nullable();
            $table->timestamps();
        });
        $translations = [
            'broadcasts.new' => ['New broadcast', 'حملة جديدة'],
            'broadcasts.drafts' => ['Saved drafts', 'المسودات المحفوظة'],
            'broadcasts.save_draft' => ['Save draft', 'حفظ المسودة'],
            'broadcasts.resume' => ['Resume', 'متابعة'],
            'broadcasts.personalize' => ['Personalize', 'تخصيص'],
            'broadcasts.review_send' => ['Review and send', 'مراجعة وإرسال'],
            'broadcasts.static_value' => ['Fixed value', 'قيمة ثابتة'],
            'broadcasts.custom_fields' => ['Custom fields', 'الحقول المخصصة'],
            'broadcasts.no_variables' => ['This template has no text variables.', 'لا يحتوي هذا القالب على متغيرات نصية.'],
            'broadcasts.confirm_send' => ['Reserve credits and send this broadcast to :count contacts?', 'هل تريد حجز الرصيد وإرسال هذه الحملة إلى :count من جهات الاتصال؟'],
            'broadcasts.rate_limit' => ['Maximum 10,000 recipients. Up to 60 messages per minute are shared with the inbox; 10,000 may take at least 2 hours 47 minutes.', 'الحد الأقصى ١٠٬٠٠٠ مستلم. تتم مشاركة حد ٦٠ رسالة في الدقيقة مع صندوق الوارد؛ قد يستغرق إرسال ١٠٬٠٠٠ رسالة ساعتين و٤٧ دقيقة على الأقل.'],
            'broadcasts.draft_untitled' => ['Untitled draft', 'مسودة بدون عنوان'],
            'broadcasts.saved' => ['Draft saved.', 'تم حفظ المسودة.'],
            'broadcasts.preview' => ['Message preview', 'معاينة الرسالة'],
            'broadcasts.progress' => ['Preparing broadcast...', 'جارٍ إعداد الحملة...'],
            'broadcasts.csv' => ['Upload CSV', 'رفع ملف CSV'],
            'broadcasts.csv_help' => ['CSV columns: phone, optional name, email, company, and opted_in (1 or 0). New contacts are added only with opted_in=1; existing contacts are not changed.', 'أعمدة CSV: رقم الهاتف، والاسم والبريد الإلكتروني والشركة اختيارياً، وopted_in (١ أو ٠). تضاف جهات الاتصال الجديدة فقط عند الموافقة ولا تتغير جهات الاتصال الموجودة.'],
            'broadcasts.csv_result' => ['New contacts: :imported. Skipped: :skipped.', 'جهات الاتصال الجديدة: :imported. تم تخطي: :skipped.'],
            'broadcasts.csv_error' => ['Unable to import the CSV. Please try again.', 'تعذر استيراد ملف CSV. يرجى المحاولة مرة أخرى.'],
            'broadcasts.csv_tags_unsupported' => ['Remove the tags column before importing a broadcast audience.', 'أزل عمود العلامات قبل استيراد جمهور الحملة.'],
            'broadcasts.preview_error' => ['Unable to calculate the audience. Please try again.', 'تعذر حساب الجمهور. يرجى المحاولة مرة أخرى.'],
            'broadcasts.all_statuses' => ['All statuses', 'جميع الحالات'],
            'broadcasts.processed' => ['Processed', 'تمت المعالجة'],
            'broadcasts.result_failures' => ['Some recipients failed. Review their errors below.', 'فشل الإرسال إلى بعض المستلمين. راجع الأخطاء أدناه.'],
            'broadcasts.result_complete' => ['All recipients have been processed.', 'تمت معالجة جميع المستلمين.'],
            'broadcasts.custom_value' => ['Matching value', 'القيمة المطابقة'],
            'broadcasts.preview_audience' => ['Calculate audience', 'حساب الجمهور'],
            'broadcasts.media' => ['Template media', 'وسائط القالب'],
            'broadcasts.media_header' => ['Header', 'الترويسة'],
            'broadcasts.media_card' => ['Card :number', 'البطاقة :number'],
            'broadcasts.media_url' => ['Public HTTPS media URL', 'رابط الوسائط العام HTTPS'],
            'broadcasts.media_upload' => ['Upload file', 'رفع ملف'],
            'broadcasts.media_uploaded' => ['File uploaded and saved with this draft.', 'تم رفع الملف وحفظه مع المسودة.'],
            'broadcasts.media_help' => ['Carousel cards require uploaded image or video files. Header media can use a public HTTPS URL or an uploaded file.', 'تتطلب بطاقات العرض ملفات صور أو فيديو مرفوعة. يمكن استخدام رابط HTTPS عام أو ملف مرفوع للترويسة.'],
            'broadcasts.template_help' => ['Create and submit marketing templates from Templates; only approved templates can be sent.', 'أنشئ قوالب التسويق وأرسلها للاعتماد من صفحة القوالب؛ يمكن إرسال القوالب المعتمدة فقط.'],
            'broadcasts.open_templates' => ['Open Templates', 'فتح القوالب'],
            'broadcasts.unsaved' => ['Discard unsaved changes? Save a draft to keep them.', 'هل تريد ترك التغييرات غير المحفوظة؟ احفظ مسودة للاحتفاظ بها.'],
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
        Schema::dropIfExists('broadcast_media');
        Schema::dropIfExists('broadcast_drafts');
    }
};
