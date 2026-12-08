<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Журнал рекомендаций агента.
 *
 * Без него совет живёт ровно до конца диалога: агент называет, что довезти
 * и где сравнять цену, а через месяц никто — включая самого агента — не может
 * сказать, что из этого сделали и что из этого помогло. Таблица хранит не
 * текст ответа, а то, по чему рекомендацию можно перемерить: пару товар —
 * магазин, причину, действие и числа на момент совета вместе с окном, за
 * которое они посчитаны.
 *
 * Записи бессрочны намеренно: смысл журнала в том, чтобы вернуться к совету
 * через недели и месяцы.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recommendations', function (Blueprint $table) {
            $table->id();

            // Рекомендацию мог получить пользователь, которого потом удалили.
            // Сама рекомендация от этого не перестаёт быть выданной, поэтому
            // связь обнуляется, а строка остаётся.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('product_name');
            $table->string('sku')->nullable();
            $table->string('category')->nullable();
            $table->string('warehouse');

            // Причина и действие — то, что отличает «довезти» от «вывести».
            // Замер сравнивает недобор, а осмысленным его делает именно это.
            $table->string('cause');
            $table->string('action');

            // Числа на момент совета: перемерить их заново нельзя — витрина
            // к тому времени изменится.
            $table->decimal('shortfall', 18, 2);
            $table->decimal('fact', 18, 2);
            $table->decimal('expected', 18, 2);

            // Окно, по которому считался недобор. period_end — граница знания:
            // всё, что случилось после неё, рекомендация уже не видела, и
            // именно от неё отсчитывается замер эффекта.
            $table->date('period_start');
            $table->date('period_end');

            $table->timestamps();

            // Замер поднимает рекомендации одного пользователя от свежих
            // к старым; повтор по паре ищется тем же индексом.
            $table->index(['user_id', 'created_at']);
            $table->index(['product_name', 'warehouse']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recommendations');
    }
};
