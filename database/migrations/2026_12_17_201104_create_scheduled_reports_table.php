<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Отчёты по расписанию: запрос выполняется под правами владельца, результат уходит ему в приложение и/или на почту.
     */
    public function up(): void
    {
        Schema::create('scheduled_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->json('spec');
            // daily | weekly | monthly
            $table->string('frequency', 16);
            $table->string('run_time', 5);
            // Для еженедельного: день недели 1 (понедельник) .. 7 (воскресенье); для ежемесячного — день месяца 1..28.
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->unsignedTinyInteger('month_day')->nullable();
            $table->json('channels');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_reports');
    }
};
