<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Область доступа пользователя по магазинам (D-005, контракт C2).
     *
     * Строка — один уровень иерархии магазинов: вся сеть, регион, город, группа или отдельный магазин. Состав уровня
     * раскрывается при чтении из справочника магазинов витрины, поэтому новый магазин в городе расширяет доступ без правок.
     * Нет ни одной строки у пользователя — ограничения по магазинам нет (как до появления таблицы).
     */
    public function up(): void
    {
        Schema::create('user_store_scopes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // network | region | city | group | store
            $table->string('scope_type', 16);
            // Название региона, города, группы или магазина, как в справочнике; для network — пусто.
            $table->string('scope_ref', 255)->default('');
            $table->timestamps();

            $table->unique(['user_id', 'scope_type', 'scope_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_store_scopes');
    }
};
