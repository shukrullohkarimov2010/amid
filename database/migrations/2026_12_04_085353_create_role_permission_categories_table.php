<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Категории витрины, которыми администратор ограничил право роли (например, «Номенклатура» только для «Молочные продукты»).
     * Нет строк у пары «роль — право» — ограничения нет, право действует на все категории.
     */
    public function up(): void
    {
        Schema::create('role_permission_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('role_name', 64);
            $table->string('permission', 64);
            // Точное название категории, как оно записано в витрине.
            $table->string('category', 255);
            $table->timestamps();

            $table->unique(['role_name', 'permission', 'category'], 'role_permission_category_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permission_categories');
    }
};
