<?php

namespace Tests\Feature;

use App\Services\Tools\PivotQueryTool;
use Tests\TestCase;

/**
 * Ноль и отсутствие данных — разные утверждения.
 *
 * Живой вопрос «сколько выручка за этот месяц» 01.09.2026: витрина
 * загружена по 13 августа, сентябрьское окно пусто, сумма выходила 0 —
 * и ответ звучал «выручка за этот месяц составляет 0 рублей». Оговорка
 * про пробел стояла рядом и была пересказана, но ноль модель назвала
 * тоже: он лежал в итогах как настоящее число, и отличить его от
 * настоящего нуля продаж читателю нечем.
 *
 * Правит это не указание модели, а состав данных: нуля в ответе нет.
 */
class EmptyPeriodAnswerTest extends TestCase
{
    /**
     * Период целиком за пределами данных не даёт ни строк, ни итогов.
     */
    public function test_a_period_beyond_the_data_returns_no_zero(): void
    {
        $data = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'],
            'period' => 'this_month',
        ])['data'] ?? [];

        // Витрина может быть загружена по сегодняшний день — тогда путь
        // обычный, и проверять здесь нечего.
        if (! ($data['no_data_for_period'] ?? false)) {
            $this->markTestSkipped('запрошенный период покрыт данными');
        }

        $this->assertArrayNotHasKey('totals', $data, 'итогов за пустой период быть не должно');
        $this->assertArrayNotHasKey('rows', $data, 'строк за пустой период быть не должно');
        $this->assertArrayHasKey('latest_loaded_period', $data);
        $this->assertNotSame(
            [],
            $data['latest_loaded_period']['rows'],
            'откат обязан приносить числа, иначе ответ остаётся пустым',
        );
    }

    /**
     * Окно отката соразмерно спрошенному: на вопрос о неделе месячный
     * итог был бы ответом не о том.
     */
    public function test_the_fallback_window_matches_what_was_asked(): void
    {
        $tool = app(PivotQueryTool::class);

        $week = $tool->execute(['measures' => ['revenue'], 'period' => 'this_week'])['data'] ?? [];
        $month = $tool->execute(['measures' => ['revenue'], 'period' => 'this_month'])['data'] ?? [];

        if (! ($week['no_data_for_period'] ?? false) || ! ($month['no_data_for_period'] ?? false)) {
            $this->markTestSkipped('запрошенные периоды покрыты данными');
        }

        $this->assertSame(7, $this->days($week), 'недельный откат — ровно семь дней');
        $this->assertGreaterThan(
            $this->days($week),
            $this->days($month),
            'месячное окно отката не может быть короче недельного',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function days(array $data): int
    {
        $period = $data['latest_loaded_period'];

        return (int) (new \DateTimeImmutable($period['start']))
            ->diff(new \DateTimeImmutable($period['end']))
            ->days + 1;
    }
}
