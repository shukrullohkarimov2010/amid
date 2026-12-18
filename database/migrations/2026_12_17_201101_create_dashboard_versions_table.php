<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Версии дашборда: каждое изменение состава виджетов — новая строка, старые не правятся.
     *
     * В `widgets` лежит не картинка и не числа, а спецификация каждого виджета (инструмент, аргументы, период
     * в относительном виде, заголовок, тип диаграммы). Числа при открытии считаются заново под правами смотрящего.
     */
    public function up(): void
    {
        Schema::create('dashboard_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dashboard_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->json('widgets');
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['dashboard_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_versions');
    }
};
