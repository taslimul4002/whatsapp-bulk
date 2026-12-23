<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcast_recipients', function (Blueprint $table): void {
            $table->foreignId('purchase_id')->nullable()->change();
        });

        $translations = [
            'broadcasts.confirm_send' => [
                'en' => ['Reserve credits and send this broadcast to :count contacts?', 'Send this broadcast to :count contacts?'],
                'ar' => ['هل تريد حجز الرصيد وإرسال هذه الحملة إلى :count من جهات الاتصال؟', 'هل تريد إرسال هذه الحملة إلى :count من جهات الاتصال؟'],
            ],
            'broadcasts.submit' => [
                'en' => ['Reserve credits and schedule', 'Schedule broadcast'],
                'ar' => ['حجز الرصيد وجدولة الحملة', 'جدولة الحملة'],
            ],
            'broadcasts.reserve_help' => [
                'en' => ['One credit is reserved per opted-in recipient. Confirmed failures are refunded; uncertain sends require review.', 'Meta may charge for messages according to your WhatsApp account. Uncertain sends require review.'],
                'ar' => ['يُحجز رصيد واحد لكل مستلم موافق. تُعاد أرصدة حالات الفشل المؤكدة؛ وتتطلب الحالات غير المؤكدة مراجعة.', 'قد تفرض ميتا رسومًا على الرسائل وفقًا لحساب واتساب الخاص بك. تتطلب الإرسالات غير المؤكدة مراجعة.'],
            ],
            'broadcasts.estimate' => [
                'en' => ['Estimated recipients and credits: :count. The final count is calculated when you submit.', 'Estimated recipients: :count. The final count is calculated when you submit.'],
                'ar' => ['عدد المستلمين والرصيد المتوقع: :count. يُحسب العدد النهائي عند الإرسال.', 'عدد المستلمين المتوقع: :count. يُحسب العدد النهائي عند الإرسال.'],
            ],
            'users.manage_broadcasts' => [
                'en' => ['Manage broadcasts and spend credits', 'Manage broadcasts'],
                'ar' => ['إدارة الحملات واستخدام الرصيد', 'إدارة الحملات'],
            ],
        ];

        foreach ($translations as $key => $locales) {
            foreach ($locales as $locale => [$old, $new]) {
                DB::table('translations')->where('key', $key)->where('locale', $locale)
                    ->where('value', $old)->update(['value' => $new, 'updated_at' => now()]);
                DB::table('translations')->insertOrIgnore([
                    'key' => $key, 'locale' => $locale, 'value' => $new, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Broadcast credit requirements cannot be restored automatically.');
    }
};
