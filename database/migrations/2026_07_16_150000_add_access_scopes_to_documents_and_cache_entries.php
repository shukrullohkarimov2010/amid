<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('telegram_id')->nullable()->unique()->after('email');
            $table->unsignedBigInteger('department_id')->nullable()->index()->after('telegram_id');
            $table->unsignedBigInteger('warehouse_id')->nullable()->index()->after('department_id');
        });

        Schema::table('cache_entries', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->index(['user_id', 'type', 'expires_at']);
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->string('access_scope')->default('knowledge_base')->after('category')->index();
            $table->foreignId('created_by')->nullable()->after('access_scope')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['telegram_id']);
            $table->dropColumn(['telegram_id', 'department_id', 'warehouse_id']);
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by');
            $table->dropIndex(['access_scope']);
            $table->dropColumn('access_scope');
        });

        Schema::table('cache_entries', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'type', 'expires_at']);
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
