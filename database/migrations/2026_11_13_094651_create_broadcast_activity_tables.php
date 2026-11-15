<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table): void {
            $table->timestamp('completion_notified_at')->nullable()->index();
        });
        Schema::create('broadcast_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('broadcast_id')->constrained()->restrictOnDelete();
            $table->foreignId('recipient_id')->nullable()->constrained('broadcast_recipients')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 32);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->timestamp('created_at');
            $table->index(['broadcast_id', 'id']);
        });
        DB::table('broadcasts')->whereExists(function ($query): void {
            $query->selectRaw('1')->from('broadcast_recipients')
                ->whereColumn('broadcast_recipients.broadcast_id', 'broadcasts.id');
        })->whereNotExists(function ($query): void {
            $query->selectRaw('1')->from('broadcast_recipients')
                ->whereColumn('broadcast_recipients.broadcast_id', 'broadcasts.id')
                ->whereNotIn('status', ['sent', 'delivered', 'read', 'failed']);
        })->update(['completion_notified_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_activities');
        Schema::table('broadcasts', function (Blueprint $table): void {
            $table->dropColumn('completion_notified_at');
        });
    }
};
