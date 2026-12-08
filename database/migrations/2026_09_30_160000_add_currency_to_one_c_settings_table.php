<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * В какой валюте деньги подключённой базы.
 *
 * До сих пор знак рубля стоял в коде, хотя база может вести учёт в сомони,
 * долларах или тенге. Валюта — свойство базы, поэтому лежит рядом с её
 * адресом и меняется вместе с подключением.
 *
 * Умолчание — RUB: так отвечали все существующие подключения, и менять
 * то, что пользователь уже видит на экране, миграция не должна.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->string('currency', 3)->default('RUB')->after('sql_driver')
                ->comment('Код валюты базы по ISO 4217: RUB, USD, TJS…');
        });
    }

    public function down(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->dropColumn('currency');
        });
    }
};
