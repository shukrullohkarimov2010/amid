<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Срок жизни загруженной таблицы и отчёт о загрузке.
 *
 * Исходный файл теперь удаляется сразу после разбора, а таблица в витрине
 * живёт ограниченное время (expires_at) — потом её убирает команда
 * uploads:purge. В report лежит то, что человеку нужно знать о загрузке:
 * сколько строк прочитано и загружено, какие итоговые строки исключены,
 * сошлись ли контрольные суммы, какие столбцы пришлось загрузить текстом.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uploaded_datasets', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->after('is_active');
            $table->json('report')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('uploaded_datasets', function (Blueprint $table): void {
            $table->dropColumn(['expires_at', 'report']);
        });
    }
};
