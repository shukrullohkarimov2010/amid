<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Правила оповещений: «выручка за вчера меньше порога».
     *
     * `spec` — спецификация запроса, та же по форме, что у виджета дашборда (инструмент и аргументы). Правило проверяется
     * тем же кодом и под правами ВЛАДЕЛЬЦА. `last_state` — то, что показано на странице (ок, сработало, не проверено);
     * `last_known_state` — последнее достоверное состояние (без «не проверено»): по нему решается, начался ли новый эпизод,
     * чтобы сбой источника посреди эпизода не плодил повторы.
     */
    public function up(): void
    {
        Schema::create('alert_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->json('spec');
            $table->string('measure', 64);
            // <, <=, >, >=, =, !=
            $table->string('operator', 2);
            $table->decimal('threshold', 20, 4);
            // hourly | daily | weekdays
            $table->string('schedule_kind', 16);
            $table->string('schedule_time', 5)->nullable();
            // ['in_app', 'mail']
            $table->json('channels');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('cooldown_minutes')->default(1440);
            $table->timestamp('last_checked_at')->nullable();
            // ok | triggered | unverified
            $table->string('last_state', 16)->nullable();
            $table->string('last_known_state', 16)->nullable();
            $table->double('last_value')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_rules');
    }
};
