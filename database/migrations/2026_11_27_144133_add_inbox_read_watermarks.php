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
        Schema::table('inbox_conversations', function (Blueprint $table): void {
            $table->unsignedBigInteger('last_incoming_message_id')->nullable();
            $table->unsignedBigInteger('last_read_message_id')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inbox_conversations', function (Blueprint $table): void {
            $table->dropColumn(['last_incoming_message_id', 'last_read_message_id']);
        });
    }
};
