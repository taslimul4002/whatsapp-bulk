<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $translations = [
            'broadcasts.list_subtitle' => ['Send bulk messages to your contacts using approved templates.', 'أرسل رسائل جماعية إلى جهات اتصالك باستخدام القوالب المعتمدة.'],
            'broadcasts.create_subtitle' => ['Create and send a broadcast message to your contacts.', 'أنشئ رسالة حملة وأرسلها إلى جهات اتصالك.'],
            'broadcasts.column_name' => ['Name', 'الاسم'],
            'broadcasts.column_template' => ['Template', 'القالب'],
            'broadcasts.column_delivery' => ['Delivery', 'التسليم'],
            'broadcasts.column_read' => ['Read', 'القراءة'],
            'broadcasts.column_status' => ['Status', 'الحالة'],
            'broadcasts.column_date' => ['Date', 'التاريخ'],
            'broadcasts.step_send' => ['Send', 'الإرسال'],
            'broadcasts.status_draft' => ['Draft', 'مسودة'],
            'broadcasts.completed_with_failures' => ['Completed with failures', 'اكتملت مع حالات فشل'],
        ];
        foreach ($translations as $key => [$english, $arabic]) {
            foreach (['en' => $english, 'ar' => $arabic] as $locale => $value) {
                DB::table('translations')->insertOrIgnore([
                    'locale' => $locale, 'key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void {}
};
