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
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default('Namaa');
            $table->string('login_logo_light')->nullable();
            $table->string('login_logo_dark')->nullable();
            $table->string('system_logo_light')->nullable();
            $table->string('system_logo_dark')->nullable();
            $table->string('favicon')->nullable();
            $table->timestamps();
        });

        $translations = [
            'system.title' => ['System', 'النظام'],
            'system.description' => ['Manage system branding and currency settings.', 'إدارة هوية النظام وإعدادات العملة.'],
            'system.branding' => ['Branding', 'الهوية'],
            'system.name' => ['System name', 'اسم النظام'],
            'system.login_logo_light' => ['Login logo (light mode)', 'شعار تسجيل الدخول (الوضع الفاتح)'],
            'system.login_logo_dark' => ['Login logo (dark mode)', 'شعار تسجيل الدخول (الوضع الداكن)'],
            'system.system_logo_light' => ['System logo (light mode)', 'شعار النظام (الوضع الفاتح)'],
            'system.system_logo_dark' => ['System logo (dark mode)', 'شعار النظام (الوضع الداكن)'],
            'system.favicon' => ['Browser tab icon', 'أيقونة علامة تبويب المتصفح'],
            'system.image_help' => ['PNG, JPEG, GIF or WebP, up to 2 MB. Leave empty to keep the current image.', 'PNG أو JPEG أو GIF أو WebP، بحد أقصى ٢ ميجابايت. اترك الحقل فارغًا للاحتفاظ بالصورة الحالية.'],
            'system.remove_image' => ['Remove current image', 'إزالة الصورة الحالية'],
            'system.save' => ['Save system settings', 'حفظ إعدادات النظام'],
            'flash.system_saved' => ['System settings saved.', 'تم حفظ إعدادات النظام.'],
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
        Schema::dropIfExists('system_settings');
    }
};
