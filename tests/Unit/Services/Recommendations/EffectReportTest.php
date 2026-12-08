<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Recommendations;

use App\Services\Recommendations\EffectReport;
use PHPUnit\Framework\TestCase;

/**
 * Как замер выглядит в ответе.
 *
 * Числа тут парные, и порядок их в предложении — это и есть смысл: «97 000
 * → 12 000» и «12 000 → 97 000» противоположны, а выглядят одинаково
 * убедительно. Поэтому блок собирает приложение, и поэтому проверяется он
 * посимвольно.
 */
class EffectReportTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function measured(float $before, float $after, string $verdict, int $daysSince = 21): array
    {
        return [
            'product_name' => 'Виски «Купаж» 0,5 л',
            'warehouse' => 'Гипермаркет Север',
            'cause' => 'нет на полке',
            'action' => 'довезти',
            'days_since' => $daysSince,
            'window_days' => $daysSince,
            'measured' => true,
            'before' => ['shortfall' => $before],
            'after' => ['shortfall' => $after],
            'change' => $after - $before,
            'change_percent' => $before > 0 ? round(100 * ($after - $before) / $before, 2) : null,
            'verdict' => $verdict,
        ];
    }

    /**
     * Строка называет пару, срок, совет и оба числа.
     */
    public function test_a_line_carries_the_pair_the_advice_and_both_numbers(): void
    {
        $line = (new EffectReport)->line($this->measured(97000.0, 12000.0, 'недобор сократился'));

        $this->assertStringContainsString('Виски «Купаж» 0,5 л · Гипермаркет Север', $line);
        $this->assertStringContainsString('21 день назад: довезти (нет на полке)', $line);
        $this->assertStringContainsString('→', $line);
        $this->assertStringContainsString('Итог: недобор сократился.', $line);
    }

    /**
     * Знак изменения ставится явно.
     *
     * «88%» и «−88%» читаются противоположно, а различает их один символ,
     * который теряется при любом небрежном форматировании.
     */
    public function test_the_direction_of_the_change_is_spelled_out(): void
    {
        $report = new EffectReport;

        $this->assertStringContainsString('(−87,63%)', $report->line($this->measured(97000.0, 12000.0, 'недобор сократился')));
        $this->assertStringContainsString('(+125%)', $report->line($this->measured(40000.0, 90000.0, 'недобор вырос')));
    }

    /**
     * Дни склоняются: «21 дней» выдаёт машину и подрывает доверие
     * к остальному тексту не меньше, чем ошибка в числе.
     */
    public function test_days_are_declined(): void
    {
        $report = new EffectReport;

        $this->assertStringContainsString('21 день назад', $report->line($this->measured(1.0, 1.0, 'без заметных изменений', 21)));
        $this->assertStringContainsString('22 дня назад', $report->line($this->measured(1.0, 1.0, 'без заметных изменений', 22)));
        $this->assertStringContainsString('25 дней назад', $report->line($this->measured(1.0, 1.0, 'без заметных изменений', 25)));
        $this->assertStringContainsString('11 дней назад', $report->line($this->measured(1.0, 1.0, 'без заметных изменений', 11)));
    }

    /**
     * Закрытый недобор пишется словом, а не нулём.
     *
     * «Недобор 0 ₽» читается как отсутствие данных, а не как результат;
     * при этом важно, насколько пара ожидание перекрыла.
     */
    public function test_a_closed_shortfall_is_written_in_words(): void
    {
        $row = $this->measured(62810.20, 0.0, 'недобор закрылся');
        $row['after']['above_expectation'] = 11215.01;

        $line = (new EffectReport)->line($row);

        // Разряды разделены неразрывным пробелом — тем же, что и в
        // остальном ответе: иначе число ломается переносом строки.
        $this->assertStringContainsString("→ нет (продажи выше ожидания на 11\u{00A0}215,01 ₽)", $line);
        $this->assertStringNotContainsString('−0', $line);
    }

    /**
     * Появившийся недобор не подставляется в шаблон «X → Y».
     *
     * На живой витрине это выглядело как «Недобор нет → 21 036 ₽» —
     * фраза, которую читатель разбирает дольше, чем таблицу.
     */
    public function test_a_shortfall_that_appeared_is_written_as_a_sentence(): void
    {
        $row = $this->measured(0.0, 21036.48, 'недобор появился');
        $row['before']['above_expectation'] = 77196.87;

        $line = (new EffectReport)->line($row);

        $this->assertStringContainsString('Недобора до совета не было', $line);
        $this->assertStringNotContainsString('Недобор нет', $line);
        $this->assertStringContainsString('Итог: недобор появился.', $line);
    }

    /**
     * Недобора не было вовсе — так и сказано, без стрелки между двумя нулями.
     */
    public function test_a_pair_that_never_underperformed_is_stated_plainly(): void
    {
        $line = (new EffectReport)->line($this->measured(0.0, 0.0, 'недобора не было ни до, ни после'));

        $this->assertStringContainsString('Недобора не было ни до совета, ни после', $line);
        $this->assertStringNotContainsString('→', $line);
    }

    /**
     * Оговорка о причине стоит в блоке и не убирается.
     */
    public function test_the_block_always_says_it_measured_change_and_not_cause(): void
    {
        $block = (new EffectReport)->block([$this->measured(97000.0, 12000.0, 'недобор сократился')]);

        $this->assertNotNull($block);
        $this->assertStringContainsString('Что стало с прошлыми рекомендациями', $block);
        $this->assertStringContainsString(EffectReport::CAUSALITY_CAVEAT, $block);
    }

    /**
     * Мерить было нечего — блока нет.
     *
     * Строка «пока ничего не померено» в конце каждого ответа была бы шумом:
     * пользователь спрашивал про продажи, а не про состояние журнала.
     */
    public function test_nothing_ripe_means_no_block(): void
    {
        $tooEarly = $this->measured(0.0, 0.0, 'рано мерить: в данных прошло 5 дн. из 14 необходимых');
        $tooEarly['measured'] = false;

        $this->assertNull((new EffectReport)->block([$tooEarly]));
        $this->assertNull((new EffectReport)->block([]));
    }

    /**
     * Итог считает и удачи, и неудачи — журнал, показывающий только удачи,
     * бесполезен для решения.
     */
    public function test_the_conclusion_counts_both_directions(): void
    {
        $conclusion = (new EffectReport)->conclusion([
            $this->measured(97000.0, 12000.0, 'недобор сократился'),
            $this->measured(40000.0, 90000.0, 'недобор вырос'),
            $this->measured(50000.0, 49000.0, 'без заметных изменений'),
        ]);

        $this->assertStringContainsString('Померено рекомендаций: 3', $conclusion);
        $this->assertStringContainsString('сократился по 1', $conclusion);
        $this->assertStringContainsString('вырос или появился по 1', $conclusion);
        $this->assertStringContainsString('остался прежним по 1', $conclusion);
    }
}
