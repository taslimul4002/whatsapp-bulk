<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'en' => ['Review uncertain sends in Meta before taking action. They are not retried or refunded automatically.', 'Review uncertain sends in Meta before taking action. They are not retried automatically.'],
            'ar' => ['راجع الإرسالات غير المؤكدة لدى ميتا قبل اتخاذ إجراء. لا تتم إعادة إرسالها أو رد رصيدها تلقائياً.', 'راجع الإرسالات غير المؤكدة لدى ميتا قبل اتخاذ إجراء. لا تتم إعادة إرسالها تلقائياً.'],
        ] as $locale => [$old, $new]) {
            DB::table('translations')->where('key', 'broadcasts.review_help')->where('locale', $locale)
                ->where('value', $old)->update(['value' => $new, 'updated_at' => now()]);
            DB::table('translations')->insertOrIgnore([
                'key' => 'broadcasts.review_help', 'locale' => $locale, 'value' => $new, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void {}
};
