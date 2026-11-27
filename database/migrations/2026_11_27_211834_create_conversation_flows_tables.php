<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_flows', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('trigger_type', 16);
            $table->string('trigger_keyword', 64)->nullable();
            $table->json('nodes');
            $table->boolean('active')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['active', 'trigger_type']);
        });

        Schema::create('conversation_flow_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('flow_id')->constrained('conversation_flows')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('inbox_conversations')->cascadeOnDelete();
            $table->string('started_message_id', 255);
            $table->json('definition');
            $table->string('current_node', 32)->nullable();
            $table->string('last_message_id', 255)->nullable();
            $table->uuid('pending_request_id')->nullable();
            $table->string('status', 16);
            $table->string('error_code', 64)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['flow_id', 'started_message_id']);
            $table->index(['conversation_id', 'status']);
            $table->index(['flow_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_flow_runs');
        Schema::dropIfExists('conversation_flows');
    }
};
