<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * События правил: «сработало» и «не удалось проверить».
     *
     * Событие «сработало» несёт значение; «не проверено» значения не имеет вовсе (не ноль). `data_stale` — витрина
     * отстаёт, значение могло не учесть последние дни; дата последних данных — в `data_last_date`.
     * Письмо — отдельный след: `mail_sent_at` или `mail_error`; сбой почты событие в приложении не отменяет.
     */
    public function up(): void
    {
        Schema::create('alert_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rule_id')->constrained('alert_rules')->cascadeOnDelete();
            // triggered | unverified
            $table->string('state', 16)->default('triggered');
            $table->double('value')->nullable();
            $table->text('message');
            $table->boolean('data_stale')->default(false);
            $table->date('data_last_date')->nullable();
            $table->timestamp('triggered_at');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('mail_sent_at')->nullable();
            $table->string('mail_error', 500)->nullable();
            $table->timestamps();

            $table->index(['rule_id', 'triggered_at']);
            $table->index('read_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_events');
    }
};
