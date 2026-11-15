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
        Schema::create('inbox_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('business_account_id', 32);
            $table->string('phone_number_id', 32);
            $table->string('customer_phone', 16);
            $table->string('customer_name')->nullable();
            $table->string('status', 16)->default('open');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_customer_at')->nullable();
            $table->timestamps();
            $table->unique(['business_account_id', 'phone_number_id', 'customer_phone'], 'inbox_conversation_identity');
            $table->index(['updated_at', 'id']);
        });

        Schema::create('inbox_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('inbox_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('direction', 8);
            $table->string('type', 32);
            $table->text('body')->nullable();
            $table->string('provider_id')->nullable();
            $table->uuid('request_id')->nullable()->unique();
            $table->string('status', 16);
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->unique(['conversation_id', 'provider_id']);
            $table->index(['conversation_id', 'occurred_at', 'id']);
        });

        Schema::create('inbox_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('inbox_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['conversation_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inbox_notes');
        Schema::dropIfExists('inbox_messages');
        Schema::dropIfExists('inbox_conversations');
    }
};
