<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Подключение к базе 1С напрямую, а не через HTTP-сервис.
 *
 * У 1С две двери: опубликованный HTTP-сервис (он уже настраивается выше)
 * и собственная база СУБД. Вторая нужна там, где сервис не опубликован
 * или отдаёт не всё: справочники и регистры лежат в таблицах, и прочитать
 * их можно напрямую.
 *
 * Пароль шифруется тем же способом, что и пароль HTTP-сервиса: он лежит
 * в общей базе настроек, доступной с любого рабочего места.
 *
 * Права у этой учётной записи должны быть только на чтение — и приложение
 * на это не полагается: запросы проходят через тот же сторож, что и запросы
 * к витрине.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->string('mysql_host', 255)->nullable()->after('employees_endpoint');
            $table->unsignedSmallInteger('mysql_port')->default(3306)->after('mysql_host');
            $table->string('mysql_database', 255)->nullable()->after('mysql_port');
            $table->string('mysql_username', 255)->nullable()->after('mysql_database');
            $table->text('mysql_password')->nullable()->after('mysql_username')
                ->comment('Encrypted password');
        });
    }

    public function down(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'mysql_host',
                'mysql_port',
                'mysql_database',
                'mysql_username',
                'mysql_password',
            ]);
        });
    }
};
