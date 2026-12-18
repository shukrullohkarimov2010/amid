<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Постоянные дашборды: личные, с версиями, их можно открыть другому человеку или роли.
     *
     * Сама таблица хранит только название и владельца. Состав виджетов лежит в `dashboard_versions`,
     * а текущая версия — это последняя по номеру: отдельной ссылки на неё нет, чтобы она не могла разойтись с историей.
     */
    public function up(): void
    {
        Schema::create('dashboards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboards');
    }
};
