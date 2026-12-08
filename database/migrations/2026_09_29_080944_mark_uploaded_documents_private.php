<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Уже загруженные личные файлы получают закрытую область.
     *
     * До этого их документы индексировались в общую область базы знаний
     * и находились поиском у любого пользователя. Признак личного файла —
     * категория «upload:<id>», которой пользуется только загрузка.
     */
    public function up(): void
    {
        DB::table('documents')
            ->where('category', 'like', 'upload:%')
            ->update(['access_scope' => 'private']);
    }

    /**
     * Обратно не возвращается: открыть личные файлы всем — не откат,
     * а повторение утечки.
     */
    public function down(): void
    {
        //
    }
};
