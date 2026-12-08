<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Закреплённые чаты: когда пользователь закрепил диалог.
 *
 * Хранится время, а не флаг: по нему закреплённые сортируются между собой
 * (последний закреплённый выше), а NULL означает «не закреплён».
 * Индекс по (user_id, pinned_at) нужен для подсчёта лимита и выборки закреплённых.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->timestamp('pinned_at')->nullable()->after('last_message_at');
            $table->index(['user_id', 'pinned_at']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'pinned_at']);
            $table->dropColumn('pinned_at');
        });
    }
};
