<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * У базы может не быть валюты — и пока её не выбрали, её нет.
 *
 * Прежняя миграция ставила рубль по умолчанию. Но рубль никто не выбирал: это
 * было допущение кода, и числа базы в сомони или без названной валюты выходили
 * с чужим знаком. Теперь пусто означает «без валюты», а валюту задаёт сам
 * администратор на странице 1С. Уже сохранённым подключениям рубль тоже
 * не выбирался, поэтому они возвращаются к «без валюты».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->string('currency', 3)->nullable()->default(null)
                ->comment('Код валюты базы по ISO 4217; пусто — без валюты')->change();
        });

        DB::table('one_c_settings')->update(['currency' => null]);
    }

    public function down(): void
    {
        DB::table('one_c_settings')->whereNull('currency')->update(['currency' => 'RUB']);

        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->string('currency', 3)->nullable(false)->default('RUB')
                ->comment('Код валюты базы по ISO 4217: RUB, USD, TJS…')->change();
        });
    }
};
