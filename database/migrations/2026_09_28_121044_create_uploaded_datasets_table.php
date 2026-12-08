<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Файлы, загруженные пользователем как источник для чата.
 *
 * Ровно один источник активен за раз (см. ActiveSourceResolver): либо
 * подключённая 1С/витрина, либо один из файлов отсюда. Загруженный файл
 * хранится насовсем, а не только на время разговора, — как ещё одна
 * витрина, к которой можно вернуться.
 *
 * Два вида записей, и они устроены по-разному:
 *
 *  - tabular (xlsx/xls/xlsm/csv) — таблица переносится в ClickHouse под
 *    именем из clickhouse_table, а столбцы, которые действительно нашлись
 *    при разборе, фиксируются в columns. Это тот же приём, что и у прямого
 *    SQL-подключения: белый список берётся из данных, а не придумывается
 *    моделью, и после сохранения не меняется — даже если файл перезагрузят
 *    заново под тем же именем, старый набор столбцов чужому запросу
 *    не откроется.
 *
 *  - document (doc/docx) — текст уходит в существующую базу знаний
 *    (RAGService::indexDocument) под собственной категорией rag_category,
 *    и вопросы по нему отвечаются поиском по смыслу, а не счётом: числа
 *    из текстового документа посчитать нечем.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uploaded_datasets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('original_name');
            $table->string('extension', 8);
            $table->enum('kind', ['tabular', 'document']);
            $table->enum('status', ['processing', 'ready', 'failed'])->default('processing');
            $table->text('error_message')->nullable();

            $table->string('storage_path');
            $table->unsignedBigInteger('size_bytes');

            // Только для tabular.
            $table->string('clickhouse_table')->nullable();
            $table->string('sheet_name')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            // Столбцы, найденные при разборе: [{name, label, type}, ...].
            // Это и есть белый список — единственные имена, которые
            // DatasetQueryTool согласится подставить в запрос.
            $table->json('columns')->nullable();

            // Только для document.
            $table->string('rag_category')->nullable();

            // Один активный источник на пользователя — обеспечивается кодом
            // (ActiveSourceResolver::activate() в транзакции), не одной лишь
            // колонкой: переносимой частичной уникальности здесь не завести.
            $table->boolean('is_active')->default(false);

            $table->timestamps();

            $table->index(['user_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uploaded_datasets');
    }
};
