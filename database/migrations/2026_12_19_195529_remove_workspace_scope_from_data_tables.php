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
        if (Schema::hasColumn('contacts', 'workspace_id')) {
            Schema::table('contacts', function (Blueprint $table): void {
                $table->dropForeign(['workspace_id']);
                $table->dropUnique('contacts_workspace_id_phone_unique');
                $table->dropColumn('workspace_id');
                $table->unique('phone');
            });
        }
        foreach (['contact_groups', 'contact_tags'] as $tableName) {
            if (Schema::hasColumn($tableName, 'workspace_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                    $table->dropForeign(['workspace_id']);
                    $table->dropUnique($tableName.'_workspace_id_name_unique');
                    $table->dropColumn('workspace_id');
                    $table->unique('name');
                });
            }
        }
        if (Schema::hasColumn('billing_purchases', 'workspace_id')) {
            Schema::table('billing_purchases', function (Blueprint $table): void {
                $table->dropForeign(['workspace_id']);
                $table->dropColumn('workspace_id');
            });
        }
        if (Schema::hasColumn('credit_ledger', 'workspace_id')) {
            Schema::table('credit_ledger', function (Blueprint $table): void {
                $table->dropForeign(['workspace_id']);
                $table->dropColumn('workspace_id');
            });
        }
        if (Schema::hasColumn('broadcasts', 'workspace_id')) {
            Schema::table('broadcasts', function (Blueprint $table): void {
                $table->dropForeign(['workspace_id']);
                $table->dropColumn('workspace_id');
            });
        }
        if (Schema::hasColumn('contact_custom_fields', 'workspace_id')) {
            Schema::table('contact_custom_fields', function (Blueprint $table): void {
                $table->dropForeign(['workspace_id']);
                $table->dropUnique('contact_custom_fields_workspace_id_name_unique');
                $table->dropColumn('workspace_id');
                $table->unique('name');
            });
        }
        if (Schema::hasColumn('pipelines', 'workspace_id')) {
            Schema::table('pipelines', function (Blueprint $table): void {
                $table->dropForeign(['workspace_id']);
                $table->dropIndex('pipelines_workspace_id_name_index');
                $table->dropColumn('workspace_id');
            });
        }
        if (Schema::hasTable('user_permissions')) {
            DB::table('user_permissions')->where('permission', 'workspaces.view')->delete();
        }
        Schema::dropIfExists('user_workspace');
        Schema::dropIfExists('workspaces');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Workspace data cannot be restored by rolling back this migration.');
    }
};
