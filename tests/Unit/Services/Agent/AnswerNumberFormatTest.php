<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\AgentService;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Вид чисел в тексте ответа.
 *
 * Модель пишет числа так, как они лежат в результате инструмента:
 * «13861683.8 RUB». Рядом на панели то же число стоит как «13 861 683,8 ₽»,
 * и в одном ответе оказываются два разных вида одной величины.
 *
 * Значение при этом не меняется — расставляются разряды и запятая. Проверять
 * здесь нужно в первую очередь обратное: что под правило не попало то,
 * что числом не является, и что знаков после запятой не прибавилось.
 */
class AnswerNumberFormatTest extends TestCase
{
    private function format(string $text): string
    {
        $agent = app(AgentService::class);
        $method = new ReflectionMethod($agent, 'formatNumbersForReading');

        return $method->invoke($agent, $text);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function numbers(): array
    {
        return [
            'сумма и код валюты' => [
                'Выручка 13861683.8 RUB.',
                'Выручка 13 861 683,8 ₽.',
            ],
            'процент' => ['Доля 12.77%.', 'Доля 12,77%.'],
            'целое число' => ['Остаток 171507 единиц.', 'Остаток 171 507 единиц.'],
            'дробное после «по» с валютой' => ['Продавали по 12.05 TJS.', 'Продавали по 12,05 сомони.'],
            'дробное с нулём целых' => ['Доля 0.5%.', 'Доля 0,5%.'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_are_written_the_russian_way(string $raw, string $expected): void
    {
        // Пробел разрядов неразрывный: «13 861» не должно разрываться
        // переносом строки посередине числа.
        $this->assertSame(
            str_replace(' ', "\u{00A0}", $expected),
            str_replace(' ', "\u{00A0}", $this->format($raw)),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function untouched(): array
    {
        return [
            'артикул' => ['Товар ALCO-00699 закончился.'],
            // Живой прогон: «Покажи последние 5 продаж» вывел номер чека как «R-S01-20 261 115-0001».
            'номер документа' => ['Документ R-S01-20261115-0001 найден.'],
            'артикул с большим числом' => ['Товар XXXX-99999 не найден.'],
            // Живой ответ: «1С · 127.0.0.1» выходило как «1С · 127,0.0.1» — адрес без схемы разбирался как число.
            'адрес без схемы' => ['Загрузка базы «1С · 127.0.0.1» завершилась.'],
            'дата ISO' => ['Данные загружены по 2026-08-13.'],
            // Живой прогон: «05.07.2026» разбиралось как дробное число,
            // ответ выходил с «5,07.2026», и проверка блокировала его.
            'дата точками' => ['Период с 05.07.2026 по 31.07.2026.'],
            'время' => ['Выгрузка в 03:15 завершена.'],
            'год' => ['Сравнение с 2025 годом.'],
            'номер в перечне' => ['Топ 5 товаров, из них 3 закончились.'],
            'уже отформатировано' => ['Итог 108 552 644,56 ₽.'],
            // Живой прогон: оговорка об источнике называет адрес 1С,
            // и «127.0.0.1» разбиралось как дробное число — в ответе
            // оказывалось «127,0.0.1». Изменённый адрес — это уже неверные
            // сведения: по нему не подключиться и с настройками не сверить.
            'адрес с портом' => ['Подключена база http://127.0.0.1:8180/storeai/hs.'],
            'адрес с именем' => ['Выгружено из http://old-server/1c/hs сегодня.'],
            // Живой прогон 2026-12-08: «с 02.11» выходило как «с 2,11», «30.11–04.12.2026» — как «30,11–…».
            'дата без года с нулём' => ['Полная неделя с 02.11 и неделя с 09.11.'],
            'диапазон дат без года' => ['Прошлая неделя (30.11–04.12.2026).'],
            'дата без года после предлога' => ['С 23.11 по 29.11 выручка росла.'],
            'дата в начале строки перечня' => ['- 16.11: мало
- 23.11 — много'],
            // Товар без названия в 1С: вместо названия записан код, разряды делали из него «7 683».
            'вторая дата перечня' => ['Недели с 26.10 и 30.11 неполные.'],
            'разряды из одних нулей' => ['Итог 1 000 000 ₽.'],
            'код с нулями впереди' => ['1. 00000007683 — 1 ед.'],
        ];
    }

    #[DataProvider('untouched')]
    public function test_what_is_not_a_measurement_is_left_alone(string $text): void
    {
        // Пробел разрядов приводится к неразрывному — это тот же текст,
        // и сравнивать нужно после приведения.
        $this->assertSame($this->nbsp($text), $this->nbsp($this->format($text)));
    }

    /** Обычный пробел и неразрывный различать здесь незачем. */
    private function nbsp(string $text): string
    {
        return str_replace(' ', ' ', $text);
    }

    /**
     * Знаков после запятой не прибавляется: дописанный ноль обещал бы
     * точность, которой в данных нет.
     */
    public function test_precision_is_never_padded(): void
    {
        $this->assertSame($this->nbsp('Цена 10 368,5 ₽.'), $this->nbsp($this->format('Цена 10368.5 RUB.')));
        $this->assertSame($this->nbsp('Цена 10 368,57 ₽.'), $this->nbsp($this->format('Цена 10368.57 RUB.')));
    }

    /**
     * @param  array<string, mixed>  $toolResult
     */
    private function formatAfter(array $toolResult, string $text): string
    {
        $agent = app(AgentService::class);
        (new ReflectionMethod($agent, 'rememberNamesWithNumbers'))->invoke($agent, $toolResult);

        return $this->format($text);
    }

    /**
     * «Конфеты Спартак 5058» выходили как «Спартак 5 058», «Морковь кг 2793» — как «2 793»: разряды внутри названия
     * меняли артикул, и по названию из ответа товар уже не находился в базе.
     */
    public function test_a_number_inside_a_name_from_the_tool_result_keeps_its_digits(): void
    {
        $result = $this->formatAfter(
            ['rows' => [['product' => 'Конфеты шоколадные Спартак 5058', 'revenue' => 125000.5], ['product' => 'Морковь кг 2793 новая', 'revenue' => 98000]]],
            'Конфеты шоколадные Спартак 5058 принесли 125000.5 RUB, Морковь кг 2793 новая — 98000 RUB.',
        );

        $this->assertStringContainsString('Спартак 5058 принесли', $result);
        $this->assertStringContainsString('Морковь кг 2793 новая', $result);
        $this->assertStringContainsString($this->nbsp('125 000,5'), $this->nbsp($result));
        $this->assertStringContainsString($this->nbsp('98 000'), $this->nbsp($result));
    }

    public function test_the_same_number_outside_a_name_is_still_grouped(): void
    {
        $result = $this->formatAfter(
            ['rows' => [['product' => 'Конфеты шоколадные Спартак 5058']]],
            'Конфеты шоколадные Спартак 5058 — 5058 штук.',
        );

        $this->assertStringContainsString('Спартак 5058 —', $result);
        $this->assertStringContainsString($this->nbsp('5 058 штук'), $this->nbsp($result));
    }

    public function test_numbers_and_notes_in_a_tool_result_are_not_taken_for_names(): void
    {
        $result = $this->formatAfter(
            ['rows' => [['revenue' => '13861683.8', 'note' => 'Данные за период с 5 сентября по 4 декабря включительно, всего чеков 125000 и ещё немало пояснений, которые никому не нужны.']]],
            'Выручка 13861683.8 RUB.',
        );

        $this->assertSame($this->nbsp('Выручка 13 861 683,8 ₽.'), $this->nbsp($result));
    }

    public function test_masks_do_not_leak_when_many_names_are_protected(): void
    {
        $names = [];
        $text = '';

        foreach (range(1000, 1060) as $number) {
            $names[] = ['product' => "Товар {$number}"];
            $text .= "Товар {$number}; ";
        }

        $result = $this->formatAfter(['rows' => $names], $text.'итого 5000 руб.');

        $this->assertStringNotContainsString("\x00", $result);
        $this->assertStringContainsString('Товар 1000;', $result);
        $this->assertStringContainsString('Товар 1060;', $result);
        $this->assertStringContainsString($this->nbsp('5 000 руб'), $this->nbsp($result));
    }
}
