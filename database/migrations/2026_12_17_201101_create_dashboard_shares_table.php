<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Кому открыт дашборд: конкретному пользователю ИЛИ всей роли (одно из двух полей, не оба).
     *
     * `can_edit` — право менять состав виджетов; без него дашборд только просматривается. Поделиться, переименовать
     * и удалить может один владелец. Видимость данных от записи не зависит: виджеты считаются по правам смотрящего.
     */
    public function up(): void
    {
        Schema::create('dashboard_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dashboard_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('role_name', 64)->nullable();
            $table->boolean('can_edit')->default(false);
            $table->timestamps();

            $table->unique(['dashboard_id', 'user_id']);
            $table->unique(['dashboard_id', 'role_name']);
            $table->index('user_id');
            $table->index('role_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_shares');
    }
};
