<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\AgentService;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Имена полей в шапке таблицы — утечка внутренностей.
 *
 * Модель видит результат инструмента как JSON и, когда строит таблицу,
 * переносит ключи в заголовок дословно. Живой прогон дал шапки
 * «| product_name | markup_percent |» и «| sku | price_before |
 * change_percent |»: читателю такие слова не говорят ничего, а ответ
 * выглядит недоделанным.
 *
 * Снимать их нельзя — таблица без заголовка нечитаема, — а перевести
 * есть чем: подписи полей лежат одним списком на всё приложение.
 */
class TableHeaderTranslationTest extends TestCase
{
    private function translate(string $content): string
    {
        $method = new ReflectionMethod(AgentService::class, 'translateTableHeaders');
        $method->setAccessible(true);

        return $method->invoke(app(AgentService::class), $content);
    }

    public function test_field_names_in_a_header_become_russian_titles(): void
    {
        $result = $this->translate(
            "Вот данные:\n\n| product_name | markup_percent |\n|---|---|\n| Молоко «Северянка» 180 г | 41.56 |"
        );

        $this->assertStringContainsString('| Наименование товара | Наценка |', $result);
        $this->assertStringNotContainsString('product_name', $result);
        $this->assertStringNotContainsString('markup_percent', $result);
    }

    /**
     * Строки таблицы не трогаются: там названия товаров и числа.
     */
    public function test_the_rows_are_left_alone(): void
    {
        $result = $this->translate(
            "| sku | price_before | price_now |\n|---|---|---|\n| DRNK-00208 | 87.73 | 101.06 |"
        );

        $this->assertStringContainsString('| DRNK-00208 | 87.73 | 101.06 |', $result);
        $this->assertStringContainsString('Артикул', $result);
    }

    /**
     * Незнакомое поле остаётся как есть: выдумывать ему название хуже,
     * чем показать ключ.
     */
    public function test_an_unknown_field_is_left_as_it_is(): void
    {
        $result = $this->translate("| some_unknown_field |\n|---|\n| 1 |");

        $this->assertStringContainsString('some_unknown_field', $result);
    }

    /**
     * Текст без таблицы не меняется вовсе.
     */
    public function test_plain_text_is_untouched(): void
    {
        $answer = 'Выручка за прошлый месяц составила 45 381 100,85 ₽.';

        $this->assertSame($answer, $this->translate($answer));
    }
}
