<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Уведомления об отчётах на колокольчике.
     *
     * `notify` — этот запуск прошёл по расписанию и сообщается владельцу в приложении (запуск кнопкой «выполнить сейчас» не
     * сообщается: человек сам смотрит на результат). `read_at` — когда владелец увидел уведомление. Прежние запуски остаются
     * без уведомления (`notify` = false): старые отчёты не завалят колокольчик задним числом.
     */
    public function up(): void
    {
        Schema::table('scheduled_report_runs', function (Blueprint $table): void {
            $table->boolean('notify')->default(false)->after('error');
            $table->timestamp('read_at')->nullable()->after('notify');

            $table->index(['notify', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_report_runs', function (Blueprint $table): void {
            $table->dropIndex(['notify', 'read_at']);
            $table->dropColumn(['notify', 'read_at']);
        });
    }
};
