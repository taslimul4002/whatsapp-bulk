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
        Schema::table('contacts', function (Blueprint $table): void {
            $table->string('company')->nullable();
        });
        Schema::create('contact_custom_fields', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->timestamps();
            $table->unique(['workspace_id', 'name']);
        });
        Schema::create('contact_custom_values', function (Blueprint $table): void {
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('field_id')->constrained('contact_custom_fields')->cascadeOnDelete();
            $table->text('value');
            $table->primary(['contact_id', 'field_id']);
        });
        Schema::create('contact_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contact_notes');
        Schema::dropIfExists('contact_custom_values');
        Schema::dropIfExists('contact_custom_fields');
        Schema::table('contacts', function (Blueprint $table): void {
            $table->dropColumn('company');
        });
    }
};
