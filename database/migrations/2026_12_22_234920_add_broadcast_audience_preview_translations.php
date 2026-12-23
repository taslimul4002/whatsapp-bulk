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
            'broadcasts.audience_help' => ['Choose who will receive this broadcast.', 'اختر من سيتلقى هذه الحملة.'],
            'broadcasts.audience_all_help' => ['Send to all opted-in contacts.', 'أرسل إلى جميع جهات الاتصال الموافقة.'],
            'broadcasts.audience_groups_help' => ['Send to contacts in selected groups.', 'أرسل إلى جهات الاتصال في المجموعات المحددة.'],
            'broadcasts.audience_tags_help' => ['Send to contacts matching selected tags.', 'أرسل إلى جهات الاتصال المطابقة للعلامات المحددة.'],
            'broadcasts.audience_custom_help' => ['Send to contacts matching a custom field value.', 'أرسل إلى جهات الاتصال المطابقة لقيمة حقل مخصص.'],
            'broadcasts.audience_csv_help' => ['Import an audience from a CSV file.', 'استورد الجمهور من ملف CSV.'],
            'broadcasts.media_preview_missing' => ['Add media to preview it here.', 'أضف الوسائط لمعاينتها هنا.'],
            'broadcasts.media_preview_error' => ['Unable to display this media.', 'تعذر عرض هذه الوسائط.'],
            'broadcasts.media_preview_document' => ['Open document', 'فتح المستند'],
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
        //
    }
};
