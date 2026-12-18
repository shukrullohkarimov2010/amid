<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Запуски отчётов: что получилось, сколько строк, ушло ли письмо.
     *
     * Статус: ok (строки есть), empty (за период строк нет — это ответ, а не сбой), forbidden (данные владельцу не открыты),
     * unverified (проверить не удалось: источник недоступен). `result` хранит таблицу для показа в приложении
     * (колонки и не больше сотни строк), чтобы канал «в приложении» было что открыть.
     */
    public function up(): void
    {
        Schema::create('scheduled_report_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('scheduled_reports')->cascadeOnDelete();
            $table->timestamp('ran_at');
            $table->string('status', 16);
            $table->unsignedInteger('rows_count')->nullable();
            $table->json('result')->nullable();
            $table->timestamp('mail_sent_at')->nullable();
            $table->string('mail_error', 500)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->index(['report_id', 'ran_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_report_runs');
    }
};
