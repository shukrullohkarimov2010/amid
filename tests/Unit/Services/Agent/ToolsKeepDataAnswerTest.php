<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Служебные фразы и заглушка «данные не найдены» в ответе пользователю.
 *
 * Фрагменты взяты из живого прогона 130 вопросов: Q106 («так и скажи»), Q109 и Q065 («Назови города все до одного»),
 * Q005, Q053, Q060 («По запросу данные не найдены» при непустом рейтинге), Q037 (честная пустая выдача).
 */
class ToolsKeepDataAnswerTest extends TestCase
{
    private const Q106_CONCLUSION = 'Остатки есть (позиций: 150), но ни одна не подходит под признак «скоро закончится». '
        .'Это достоверный результат, а не отсутствие данных: так и скажи.';

    private const Q109_CONCLUSION = 'Найдено: 1 (Гипермаркет — 1). Городов: 1 — Мытищи. Общая площадь 8 846 м², средняя 8 846,0 м². '
        .'Назови города все до одного. В справочнике всего 38 точек: 36 магазинов и 2 распределительных центров (РЦ), '
        .'РЦ в число магазинов не входят. На вопрос «сколько магазинов и сколько РЦ» назови оба числа.';

    private const FOOTER = "\n\n---\n*Источник данных:* MySQL / MariaDB · distributor_warehouse_test";

    /**
     * @param  array<int, mixed>  $args
     */
    private function invoke(string $method, array $args): mixed
    {
        $reflection = new ReflectionMethod(AgentService::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs(app(AgentService::class), $args);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $top
     */
    private function toolCall(string $name, array $data, array $top = []): ToolCall
    {
        return new ToolCall('call_'.$name, $name, [], ['success' => true, 'data' => $data] + $top);
    }

    private function inventoryCall(): ToolCall
    {
        return $this->toolCall('inventory_analytics', [
            'action' => 'stockout_risk',
            'items' => [],
            'totals' => ['positions' => 150],
            'conclusion' => self::Q106_CONCLUSION,
        ]);
    }

    private function storeCall(): ToolCall
    {
        return $this->toolCall('store_directory', [
            'found' => true,
            'count' => 1,
            'conclusion' => self::Q109_CONCLUSION,
        ], ['focus' => 'Ответь по полям ответа инструмента как есть. Распределительные центры в число магазинов не входят.']);
    }

    // ---- эхо служебных фраз -------------------------------------------------------------------------------------

    public function test_q106_the_phrase_so_say_it_is_removed_and_the_fact_stays(): void
    {
        $answer = self::Q106_CONCLUSION.self::FOOTER;

        $clean = $this->invoke('withoutEchoedInstructions', [$answer, [$this->inventoryCall()]]);

        $this->assertStringNotContainsString('так и скажи', $clean);
        $this->assertStringContainsString('Остатки есть (позиций: 150)', $clean);
        $this->assertStringContainsString('*Источник данных:*', $clean);
    }

    public function test_q106_the_sentence_that_is_a_fact_is_kept_even_though_it_comes_from_the_conclusion(): void
    {
        $clean = $this->invoke('withoutEchoedInstructions', [self::Q106_CONCLUSION, [$this->inventoryCall()]]);

        $this->assertSame('Остатки есть (позиций: 150), но ни одна не подходит под признак «скоро закончится».', $clean);
    }

    public function test_q109_both_imperative_sentences_are_removed(): void
    {
        $clean = $this->invoke('withoutEchoedInstructions', [self::Q109_CONCLUSION.self::FOOTER, [$this->storeCall()]]);

        $this->assertStringNotContainsString('Назови города', $clean);
        $this->assertStringNotContainsString('назови оба числа', $clean);
        $this->assertStringContainsString('Городов: 1 — Мытищи.', $clean);
        $this->assertStringContainsString('В справочнике всего 38 точек', $clean);
    }

    public function test_q065_the_same_directory_phrases_are_removed_from_a_model_retelling(): void
    {
        $answer = 'Сахара «Экономъ» 1 л хватит на 12 дней. Назови города все до одного. '
            .'На вопрос «сколько магазинов и сколько РЦ» назови оба числа.';

        $clean = $this->invoke('withoutEchoedInstructions', [$answer, [$this->storeCall()]]);

        $this->assertSame('Сахара «Экономъ» 1 л хватит на 12 дней.', $clean);
    }

    public function test_a_copy_with_other_case_quotes_and_spaces_is_still_caught(): void
    {
        $answer = "Города названы.\nНА ВОПРОС \"сколько магазинов и сколько РЦ\"   назови  оба числа";

        $clean = $this->invoke('withoutEchoedInstructions', [$answer, [$this->storeCall()]]);

        $this->assertSame('Города названы.', $clean);
    }

    public function test_numbers_written_with_other_separators_do_not_hide_the_echo(): void
    {
        $call = $this->toolCall('inventory_analytics', ['conclusion' => 'Остаток 896 185 единиц. Назови остаток 896 185,5 единицы.']);

        $clean = $this->invoke('withoutEchoedInstructions', [
            "Остаток 896185 единиц.\nНазови остаток 896185.5 единицы.",
            [$call],
        ]);

        $this->assertSame('Остаток 896185 единиц.', $clean);
    }

    public function test_an_instruction_from_the_focus_field_is_caught_too(): void
    {
        $answer = 'Магазинов 36. Распределительные центры в число магазинов не входят. Ответь по полям ответа инструмента как есть.';

        $clean = $this->invoke('withoutEchoedInstructions', [$answer, [$this->storeCall()]]);

        $this->assertStringNotContainsString('Ответь по полям', $clean);
        $this->assertStringContainsString('Магазинов 36.', $clean);
        $this->assertStringContainsString('Распределительные центры в число магазинов не входят.', $clean);
    }

    public function test_an_instruction_inside_a_list_of_instructions_is_caught(): void
    {
        $call = $this->toolCall('analyze_something', ['instructions' => ['Приведи оба периода словами.', 'Период один.']]);

        $clean = $this->invoke('withoutEchoedInstructions', ['Приведи оба периода словами. Выручка выросла.', [$call]]);

        $this->assertSame('Выручка выросла.', $clean);
    }

    public function test_the_same_imperative_written_by_the_model_without_a_tool_field_is_not_removed(): void
    {
        $answer = 'Назови города все до одного.';

        $this->assertSame($answer, $this->invoke('withoutEchoedInstructions', [$answer, [$this->inventoryCall()]]));
    }

    public function test_a_sentence_from_the_tool_that_is_not_an_instruction_is_not_removed(): void
    {
        $answer = 'Остатки есть (позиций: 150), но ни одна не подходит под признак «скоро закончится».';

        $this->assertSame($answer, $this->invoke('withoutEchoedInstructions', [$answer, [$this->inventoryCall()]]));
    }

    public function test_an_answer_without_instructions_is_returned_unchanged_byte_for_byte(): void
    {
        $answer = "Выручка за неделю — 34 007 117,50 ₽.\r\n\r\nРост к прошлой неделе — 2,93 %.".self::FOOTER;

        $this->assertSame($answer, $this->invoke('withoutEchoedInstructions', [$answer, [$this->inventoryCall(), $this->storeCall()]]));
    }

    public function test_without_tool_calls_nothing_is_touched(): void
    {
        $answer = 'Так и скажи.';

        $this->assertSame($answer, $this->invoke('withoutEchoedInstructions', [$answer, []]));
        $this->assertSame('', $this->invoke('withoutEchoedInstructions', ['', [$this->storeCall()]]));
    }

    public function test_a_removed_line_leaves_no_triple_blank_lines(): void
    {
        $answer = "Первая строка.\n\nТак и скажи.\n\nВторая строка.";
        $call = $this->toolCall('x', ['conclusion' => 'Так и скажи.']);

        $this->assertSame("Первая строка.\n\nВторая строка.", $this->invoke('withoutEchoedInstructions', [$answer, [$call]]));
    }

    public function test_verified_answer_removes_the_echo_before_the_source_footer_is_added(): void
    {
        $verified = $this->invoke('verifiedAnswer', [self::Q106_CONCLUSION, [$this->inventoryCall()], null, 'У каких молочных товаров заканчивается срок годности на этой неделе?', []]);

        $this->assertStringNotContainsString('так и скажи', $verified);
        $this->assertStringContainsString('150', $verified);
    }

    // ---- список слов ---------------------------------------------------------------------------------------------

    public function test_the_word_list_removes_the_new_imperatives_from_a_tool_conclusion(): void
    {
        $text = $this->invoke('withoutModelInstructions', [self::Q109_CONCLUSION]);

        $this->assertStringNotContainsString('Назови', $text);
        $this->assertStringNotContainsString('назови', $text);
        $this->assertStringContainsString('Городов: 1 — Мытищи.', $text);
    }

    public function test_the_word_list_removes_so_say_it_and_do_not_name(): void
    {
        $text = $this->invoke('withoutModelInstructions', [self::Q106_CONCLUSION.' Не называй ноль. Приведи числа. Упомяни период. Ответь кратко. Подчеркни разрыв.']);

        $this->assertSame('Остатки есть (позиций: 150), но ни одна не подходит под признак «скоро закончится».', $text);
    }

    public function test_the_word_list_keeps_polite_forms_and_product_names(): void
    {
        $text = 'Если нужна выручка — скажите. Проверьте написание или назовите часть наименования. Чай «Сказка» 100 г — 12 шт. Назовите город. Подчёркивание не нужно.';

        $this->assertSame($text, $this->invoke('withoutModelInstructions', [$text]));
    }

    public function test_the_old_phrases_are_still_removed(): void
    {
        $this->assertSame('Продаж нет.', $this->invoke('withoutModelInstructions', ['Продаж нет. Сообщи пользователю об этом. Не придумывай цифры.']));
    }

    // ---- заглушка рядом с данными -------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function rankingData(): array
    {
        return [
            'table' => 'sales',
            'dimensions' => ['warehouse'],
            'row_count' => 5,
            'rows' => [
                ['warehouse' => 'Гипермаркет Москва Северный', 'revenue' => 4327421.22, 'share_percent' => 5.98],
                ['warehouse' => 'Гипермаркет Санкт-Петербург Новый', 'revenue' => 3784144.3, 'share_percent' => 5.23],
            ],
            'totals' => ['revenue' => 72389443.85],
            'conclusion' => 'Итог по показателю «Выручка»: 72 389 443,85 RUB. Наибольшее значение — «Гипермаркет Москва Северный»: 4 327 421,22 RUB, это 5.98% итога.',
        ];
    }

    private function plain(string $text): string
    {
        return str_replace("\u{00A0}", ' ', $text);
    }

    private function stub(): string
    {
        return 'По запросу данные не найдены.'.self::FOOTER;
    }

    public function test_q053_the_stub_beside_a_ranking_is_replaced_by_the_tool_conclusion(): void
    {
        $call = $this->toolCall('run_pivot_query', $this->rankingData());

        $result = $this->invoke('withoutStubBesideData', [$this->stub(), [$call], null, 'Какой процент выручки приходится на пять лучших магазинов?']);

        $this->assertStringNotContainsString('данные не найдены', $result);
        $this->assertStringContainsString('72 389 443,85', $this->plain($result));
        $this->assertStringContainsString('Гипермаркет Москва Северный', $result);
    }

    public function test_q005_the_stub_beside_a_single_total_is_replaced(): void
    {
        $call = $this->toolCall('run_pivot_query', [
            'row_count' => 1,
            'rows' => [['revenue' => 72389443.85, 'margin' => 19379006.62]],
            'totals' => ['revenue' => 72389443.85, 'margin' => 19379006.62],
            'conclusion' => 'Итог по показателю «Выручка»: 72 389 443,85 RUB.',
        ]);

        $result = $this->invoke('withoutStubBesideData', ['По запросу данные не найдены.', [$call], null, 'а это сколько в процентах от выручки?']);

        $this->assertStringContainsString('72 389 443,85', $this->plain($result));
    }

    public function test_q060_the_stub_after_a_top_ten_is_replaced(): void
    {
        $data = $this->rankingData();
        $data['dimensions'] = ['product_name'];
        $data['conclusion'] = 'Итог по показателю «Выручка»: 266 435 639,07 RUB.';

        $result = $this->invoke('withoutStubBesideData', [$this->stub(), [$this->toolCall('run_pivot_query', $data)], null, 'Какую долю выручки дают 10 самых продаваемых товаров?']);

        $this->assertStringContainsString('266 435 639,07', $this->plain($result));
        $this->assertStringNotContainsString('данные не найдены', $result);
    }

    public function test_q037_an_honest_empty_result_keeps_its_answer(): void
    {
        $call = $this->toolCall('run_pivot_query', [
            'row_count' => 0,
            'rows' => [],
            'totals' => ['revenue' => 0],
            'conclusion' => 'По заданным условиям данных нет.',
        ]);

        $this->assertSame($this->stub(), $this->invoke('withoutStubBesideData', [$this->stub(), [$call], null, 'Сколько на РЦ Центральный вина белого?']));
    }

    public function test_a_period_outside_the_mart_keeps_its_answer(): void
    {
        $call = $this->toolCall('get_sales_analytics', [
            'no_data_for_period' => true,
            'requested_period' => 'прошлая неделя',
            'conclusion' => 'За прошлую неделю данных нет.',
            'latest_loaded_comparison' => ['changes' => ['revenue_pct' => 2.93]],
        ]);

        $this->assertSame($this->stub(), $this->invoke('withoutStubBesideData', [$this->stub(), [$call], null, 'на сколько процентов выручка этой недели выше?']));
    }

    public function test_a_real_answer_is_not_touched(): void
    {
        $call = $this->toolCall('run_pivot_query', $this->rankingData());
        $answer = 'Выручка за период — 72 389 443,85 ₽.'.self::FOOTER;

        $this->assertSame($answer, $this->invoke('withoutStubBesideData', [$answer, [$call], null, 'Какая выручка?']));
    }

    public function test_the_applications_own_refusal_is_not_replaced(): void
    {
        $call = $this->toolCall('run_pivot_query', $this->rankingData());
        $refusal = __('У меня нет данных по этому запросу.');

        $this->assertSame($refusal, $this->invoke('withoutStubBesideData', [$refusal, [$call], null, 'Какая выручка?']));
    }

    public function test_without_a_conclusion_the_stub_stays_because_there_is_nothing_better(): void
    {
        $data = $this->rankingData();
        unset($data['conclusion']);

        $this->assertSame($this->stub(), $this->invoke('withoutStubBesideData', [$this->stub(), [$this->toolCall('run_pivot_query', $data)], null, 'Какая выручка?']));
    }

    public function test_the_tool_conclusion_used_instead_of_the_stub_loses_its_instructions(): void
    {
        $data = $this->rankingData();
        $data['conclusion'] = 'Итог по показателю «Выручка»: 72 389 443,85 RUB. Назови итог первым.';

        $result = $this->invoke('withoutStubBesideData', [$this->stub(), [$this->toolCall('run_pivot_query', $data)], null, 'Какая выручка?']);

        $this->assertStringNotContainsString('Назови', $result);
        $this->assertStringContainsString('72 389 443,85', $this->plain($result));
    }

    public function test_carries_rows_tells_data_from_an_empty_selection(): void
    {
        $this->assertTrue($this->invoke('carriesRows', [$this->toolCall('run_pivot_query', $this->rankingData())]));
        $this->assertFalse($this->invoke('carriesRows', [$this->toolCall('run_pivot_query', ['row_count' => 0, 'rows' => [], 'table' => 'sales'])]));
        $this->assertFalse($this->invoke('carriesRows', [$this->toolCall('store_directory', ['found' => false, 'count' => 0])]));
        $this->assertFalse($this->invoke('carriesRows', [$this->toolCall('get_sales_analytics', ['no_data_for_period' => true, 'metric' => 'revenue'])]));
    }

    // ---- подпись периодов сравнения -----------------------------------------------------------------------------

    public function test_the_comparison_footer_names_the_last_loaded_periods_when_the_asked_ones_are_empty(): void
    {
        $call = $this->toolCall('get_sales_analytics', [
            'no_data_for_period' => true,
            'latest_loaded_comparison' => [
                'current_period' => ['start' => '2026-11-09', 'end' => '2026-11-15'],
                'comparison_period' => ['start' => '2026-11-02', 'end' => '2026-11-08'],
            ],
        ]);

        $footer = $this->invoke('comparedPeriods', [[$call]]);

        $this->assertStringContainsString('9 ноября 2026 — 15 ноября 2026 против 2 ноября 2026 — 8 ноября 2026', (string) $footer);
    }

    public function test_the_comparison_footer_is_unchanged_for_loaded_periods(): void
    {
        $call = $this->toolCall('get_sales_analytics', [
            'current_period' => ['start' => '2026-11-09', 'end' => '2026-11-15'],
            'comparison_period' => ['start' => '2026-11-02', 'end' => '2026-11-08'],
        ]);

        $this->assertStringContainsString('9 ноября 2026 — 15 ноября 2026 против 2 ноября 2026 — 8 ноября 2026', (string) $this->invoke('comparedPeriods', [[$call]]));
    }

    public function test_the_comparison_footer_is_empty_when_there_is_nothing_to_name(): void
    {
        $call = $this->toolCall('get_sales_analytics', ['no_data_for_period' => true, 'latest_loaded_comparison' => null]);

        $this->assertNull($this->invoke('comparedPeriods', [[$call]]));
    }
}
