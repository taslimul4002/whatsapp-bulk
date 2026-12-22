<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->string('request_hash', 64)->nullable();
            $table->string('media_path')->nullable();
            $table->string('media_name')->nullable();
            $table->string('media_mime', 100)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->dropColumn(['request_hash', 'media_path', 'media_name', 'media_mime']);
        });
    }
};
