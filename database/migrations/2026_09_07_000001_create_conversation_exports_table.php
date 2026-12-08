<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Переданный диалог: снимок переписки вместе с графиками и виджетами.
 *
 * Снимок, а не ссылка на живой тред, — решение осознанное. Витрина
 * обновляется каждую выгрузку, и пересчёт при открытии показал бы
 * получателю ДРУГИЕ числа под теми же словами: ответ выглядел бы прежним,
 * а цифры в нём были бы уже не те, которые видел и обсуждал отправитель.
 * Диалог о данных без момента времени смысла не имеет.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_exports', function (Blueprint $table): void {
            $table->id();

            // Исходный тред может быть удалён — снимок это переживает.
            // Ссылка нужна только для того, чтобы отправитель видел,
            // из какого диалога передача сделана.
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();

            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();

            $table->string('title');

            // Роли обеих сторон на момент передачи.
            //
            // Содержимое передаётся как есть: отвечает за это отправитель.
            // Раз проверка прав не ограничивает передачу, она обязана
            // оставлять след — иначе разобраться, кто и кому открыл числа
            // вне своей роли, будет уже не по чему. Роль пишется значением,
            // а не ссылкой: она могла смениться после передачи, а вопрос
            // всегда о том, какой она была тогда.
            $table->string('sender_role')->nullable();
            $table->string('recipient_role')->nullable();

            // Сообщения вместе с meta каждого ответа: там лежат chart
            // и widgets, собранные из результатов инструментов.
            $table->json('payload');

            // Отзыв передачи не удаляет снимок: журнал обязан помнить,
            // что передача была.
            $table->timestamp('revoked_at')->nullable();

            $table->timestamps();

            $table->index(['recipient_id', 'created_at']);
            $table->index(['sender_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_exports');
    }
};
