<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Какая СУБД стоит за прямым подключением.
 *
 * Прежде подключение было только к MySQL — DSN собирался строкой
 * «mysql:host=…» прямо в коде. Между тем 1С официально работает
 * на MS SQL Server и PostgreSQL, а обменную базу вообще может держать
 * что угодно. Приложению всё равно, какая это СУБД: оно только читает
 * и только через information_schema, которая есть во всех трёх.
 *
 * Умолчание — mysql: так работали все существующие подключения,
 * и менять их поведение миграция не должна.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->string('sql_driver', 16)->default('mysql')->after('employees_endpoint')
                ->comment('СУБД прямого подключения: mysql, pgsql, sqlsrv');
        });
    }

    public function down(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->dropColumn('sql_driver');
        });
    }
};
