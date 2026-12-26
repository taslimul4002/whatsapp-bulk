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
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_active')->default(true);
            $table->boolean('is_super_admin')->default(false);
            $table->unsignedInteger('session_version')->default(0);
            $table->softDeletes();
        });

        $firstUserId = DB::table('users')->min('id');
        if ($firstUserId !== null) {
            DB::table('users')->where('id', $firstUserId)->update(['type' => 'admin', 'is_super_admin' => true]);
        }

        $translations = [
            'users.status' => ['Status', 'الحالة'],
            'users.active' => ['Active', 'نشط'],
            'users.inactive' => ['Inactive', 'غير نشط'],
            'users.super_administrator' => ['Super administrator', 'المدير الأعلى'],
            'users.confirm_delete' => ['Delete :name? Their account will no longer be able to sign in.', 'هل تريد حذف :name؟ لن يتمكن هذا الحساب من تسجيل الدخول.'],
            'users.notifications_help' => ['Inbox permission also grants access to notifications.', 'يمنح إذن صندوق الوارد الوصول إلى الإشعارات أيضاً.'],
            'flash.user_deleted' => ['User deleted.', 'تم حذف المستخدم.'],
        ];
        foreach ($translations as $key => [$english, $arabic]) {
            foreach (['en' => $english, 'ar' => $arabic] as $locale => $value) {
                DB::table('translations')->insertOrIgnore([
                    'key' => $key, 'locale' => $locale, 'value' => $value,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['is_active', 'is_super_admin', 'session_version', 'deleted_at']);
        });
    }
};
