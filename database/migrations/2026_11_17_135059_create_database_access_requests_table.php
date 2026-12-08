<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Запросы на подключение базы данных.
 *
 * Сотрудник описывает, к какой базе нужен доступ (СУБД, адрес, имя, цель), —
 * решает администратор. Логин и пароль учётной записи в этой таблице не
 * хранятся никогда: их вводит администратор в момент согласования, и они
 * сразу уходят в настройки 1С (one_c_settings) в зашифрованном виде.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_access_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();

            $table->string('db_driver', 16)->comment('СУБД: mysql, pgsql, sqlsrv');
            $table->string('host', 255);
            $table->unsignedInteger('port');
            $table->string('database', 255);
            $table->text('purpose')->nullable();

            $table->string('status', 16)->default('pending');

            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_comment')->nullable();

            // Когда запросивший увидел ответ: от этого зависит значок в шапке.
            $table->timestamp('requester_seen_at')->nullable();

            // Какая версия настроек 1С создана этим запросом. Нужна отзыву:
            // отозвать можно только подключение, которое всё ещё действует.
            $table->foreignId('one_c_setting_id')->nullable()->constrained('one_c_settings')->nullOnDelete();

            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index('status');
            $table->index('requester_id');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_access_requests');
    }
};
