<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            // Nullable so rows written before conversations existed stay valid.
            $table->foreignId('conversation_id')->nullable()->after('id')
                ->constrained()->cascadeOnDelete();
            $table->index(['conversation_id', 'id']);
        });

        Schema::table('chat_jobs', function (Blueprint $table) {
            $table->foreignId('conversation_id')->nullable()->after('user_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chat_jobs', function (Blueprint $table) {
            $table->dropForeign(['conversation_id']);
            $table->dropColumn('conversation_id');
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropForeign(['conversation_id']);
            $table->dropIndex(['conversation_id', 'id']);
            $table->dropColumn('conversation_id');
        });
    }
};
