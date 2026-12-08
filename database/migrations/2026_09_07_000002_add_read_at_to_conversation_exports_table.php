<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Когда получатель открыл переданный диалог.
 *
 * Отправителю нужно знать не только то, что передача состоялась, но и то,
 * дошла ли она до человека. Без этого «передал» и «прочитали» неразличимы,
 * и отправитель либо напоминает лишний раз, либо ждёт молча.
 *
 * Отметка ставится один раз — по первому открытию, — и хранит именно
 * первый просмотр, а не последний: вопрос «увидел ли» решается один раз.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_exports', function (Blueprint $table): void {
            $table->timestamp('read_at')->nullable()->after('revoked_at');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_exports', function (Blueprint $table): void {
            $table->dropColumn('read_at');
        });
    }
};
