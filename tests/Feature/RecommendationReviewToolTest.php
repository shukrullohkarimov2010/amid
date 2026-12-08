<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Recommendation;
use App\Models\User;
use App\Services\Recommendations\EffectReport;
use App\Services\Tools\RecommendationReviewTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Замер того, что агент уже посоветовал.
 *
 * Главное здесь — не арифметика разности, а честность сравнения. Недобор
 * за девяносто дней и за три недели отличаются втрое просто потому, что
 * дней разное количество: сравни агент своё окно с любым другим — и каждая
 * рекомендация выглядела бы блестяще сработавшей. Поэтому проверяются
 * границы окон, отказ мерить рано и то, что вывод говорит об изменении,
 * а не о причине.
 */
class RecommendationReviewToolTest extends TestCase
{
    use RefreshDatabase;

    /** Последняя дата в витрине: всё меряется относительно неё. */
    private const LAST_DATA_DATE = '2026-09-10';

    /** @var list<string> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->queries = [];
    }

    /**
     * Витрина, отвечающая разными числами на окно «до» и окно «после».
     *
     * @param  array{shortfall: float, fact: float}|null  $before
     * @param  array{shortfall: float, fact: float}|null  $after
     */
    private function warehouse(?array $before, ?array $after): void
    {
        Http::fake(function (Request $request) use ($before, $after) {
            $sql = $request->body();
            $this->queries[] = $sql;

            $answer = match (true) {
                str_contains($sql, 'min(date) AS first_date') => [
                    ['first_date' => '2023-08-14', 'last_date' => self::LAST_DATA_DATE, 'rows' => 500000],
                ],
                str_contains($sql, 'max(updated_at)') => [['updated_at' => '2026-09-10 03:15:00']],
                // Окна различаются датой начала: «после» стартует на
                // следующий день после границы знания рекомендации.
                str_contains($sql, "date >= '2026-08-14'") => $this->pairRow($after),
                str_contains($sql, "date >= '2026-07-17'") => $this->pairRow($before),
                default => [],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $answer,
            )));
        });
    }

    /**
     * @param  array{shortfall: float, fact: float}|null  $values
     * @return array<int, array<string, mixed>>
     */
    private function pairRow(?array $values): array
    {
        // Отсутствие строки — это отсутствие продаж за окно, а не ноль:
        // так витрина и отвечает, и подменять это нулём нельзя.
        if ($values === null) {
            return [];
        }

        return [[
            'product_name' => 'Виски «Купаж» 0,5 л',
            'warehouse' => 'Гипермаркет Север',
            'fact_total' => $values['fact'],
            'expected_total' => $values['fact'] + $values['shortfall'],
            'shortfall' => $values['shortfall'],
            'quantity_total' => 90.0,
            'months_with_sales' => 2,
        ]];
    }

    private function user(): User
    {
        return User::factory()->create();
    }

    private function recommend(User $user, string $periodEnd = '2026-08-13'): Recommendation
    {
        return Recommendation::create([
            'user_id' => $user->id,
            'product_name' => 'Виски «Купаж» 0,5 л',
            'sku' => 'ALCO-00001',
            'category' => 'Алкогольная продукция',
            'warehouse' => 'Гипермаркет Север',
            'cause' => 'нет на полке',
            'action' => 'довезти',
            'shortfall' => 97000.0,
            'fact' => 15000.0,
            'expected' => 112000.0,
            'period_start' => '2026-05-16',
            'period_end' => $periodEnd,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function review(User $user): array
    {
        return app(RecommendationReviewTool::class)->execute([], $user);
    }

    /**
     * Окна сравнения одинаковы по длине и не пересекаются.
     *
     * Это условие, без которого замер бессмыслен: разное число дней даёт
     * разный недобор само по себе, а общий день считался бы дважды.
     */
    public function test_the_two_windows_are_equal_in_length_and_do_not_overlap(): void
    {
        $user = $this->user();
        $this->recommend($user);
        $this->warehouse(before: ['shortfall' => 97000.0, 'fact' => 15000.0], after: ['shortfall' => 12000.0, 'fact' => 88000.0]);

        $this->review($user);

        $windows = [];

        foreach ($this->queries as $sql) {
            if (preg_match("/date >= '(\d{4}-\d{2}-\d{2})' AND date <= '(\d{4}-\d{2}-\d{2})'/", $sql, $match) === 1) {
                $windows[$match[1].'..'.$match[2]] = true;
            }
        }

        $windows = array_keys($windows);

        sort($windows);

        // Граница знания — 13 августа, витрина доехала до 10 сентября:
        // двадцать восемь дней после и ровно столько же до.
        $this->assertSame(['2026-07-17..2026-08-13', '2026-08-14..2026-09-10'], $windows);
    }

    /**
     * Сократившийся недобор назван сокращением — с обоими числами.
     */
    public function test_a_shrinking_shortfall_is_reported_with_both_numbers(): void
    {
        $user = $this->user();
        $this->recommend($user);
        $this->warehouse(before: ['shortfall' => 97000.0, 'fact' => 15000.0], after: ['shortfall' => 12000.0, 'fact' => 88000.0]);

        $row = $this->review($user)['data']['rows'][0];

        $this->assertTrue($row['measured']);
        $this->assertSame('недобор сократился', $row['verdict']);
        $this->assertSame(97000.0, $row['before']['shortfall']);
        $this->assertSame(12000.0, $row['after']['shortfall']);
        $this->assertSame(-85000.0, $row['change']);
        $this->assertSame(28, $row['window_days']);
    }

    /**
     * Выросший недобор называется ростом. Журнал, показывающий только удачи,
     * бесполезен — по нему нельзя понять, какие советы не работают.
     */
    public function test_a_growing_shortfall_is_not_hidden(): void
    {
        $user = $this->user();
        $this->recommend($user);
        $this->warehouse(before: ['shortfall' => 40000.0, 'fact' => 60000.0], after: ['shortfall' => 90000.0, 'fact' => 10000.0]);

        $data = $this->review($user)['data'];

        $this->assertSame('недобор вырос', $data['rows'][0]['verdict']);
        $this->assertSame(1, $data['totals']['worsened']);
        $this->assertSame(0, $data['totals']['improved']);
    }

    /**
     * Мелкое колебание результатом не объявляется.
     */
    public function test_a_small_wobble_is_not_called_a_result(): void
    {
        $user = $this->user();
        $this->recommend($user);
        $this->warehouse(before: ['shortfall' => 97000.0, 'fact' => 15000.0], after: ['shortfall' => 92000.0, 'fact' => 20000.0]);

        $this->assertSame('без заметных изменений', $this->review($user)['data']['rows'][0]['verdict']);
    }

    /**
     * Продаж после совета не было вовсе — и размер недобора при этом
     * не называется: строки в витрине нет, а придумывать число нельзя.
     */
    public function test_no_sales_after_the_advice_is_stated_without_inventing_a_number(): void
    {
        $user = $this->user();
        $this->recommend($user);
        $this->warehouse(before: ['shortfall' => 97000.0, 'fact' => 15000.0], after: null);

        $row = $this->review($user)['data']['rows'][0];

        $this->assertSame('продаж по этой паре после рекомендации не было', $row['verdict']);
        $this->assertNull($row['after']['shortfall']);
        $this->assertNull($row['change']);
    }

    /**
     * Недобор ниже нуля недобором не называется.
     *
     * Разность «ожидание минус факт» уходит в минус, когда пара продала
     * больше ожидаемого, и на живой витрине это попало в ответ как
     * «недобор −77 196 ₽» — фраза, которую нельзя понять правильно.
     * Ниже нуля недобора нет, а превышение ожидания — отдельная величина.
     */
    public function test_selling_above_expectation_is_not_a_negative_shortfall(): void
    {
        $user = $this->user();
        $this->recommend($user);
        // До совета пара перекрывала ожидание, после — недобрала.
        $this->warehouse(before: ['shortfall' => -77000.0, 'fact' => 200000.0], after: ['shortfall' => 21000.0, 'fact' => 90000.0]);

        $row = $this->review($user)['data']['rows'][0];

        $this->assertSame(0.0, $row['before']['shortfall']);
        $this->assertSame(77000.0, $row['before']['above_expectation']);
        $this->assertSame('недобор появился', $row['verdict']);
        // Роста с нуля в процентах не бывает: недобора до совета не было.
        $this->assertNull($row['change_percent']);
    }

    /**
     * Рано — значит рано. Замер на коротком окне показал бы расписание
     * выходных, а не результат совета.
     */
    public function test_a_fresh_recommendation_is_not_measured(): void
    {
        $user = $this->user();
        // Граница знания — 5 сентября: в данных прошло пять дней.
        $this->recommend($user, periodEnd: '2026-09-05');
        $this->warehouse(before: ['shortfall' => 97000.0, 'fact' => 15000.0], after: ['shortfall' => 12000.0, 'fact' => 88000.0]);

        $data = $this->review($user)['data'];

        $this->assertFalse($data['found']);
        $this->assertSame(1, $data['recorded_total']);
        $this->assertStringContainsString('не готова к замеру', $data['conclusion']);
    }

    /**
     * Пустой журнал и незрелые рекомендации — разные ответы.
     */
    public function test_an_empty_journal_says_so_plainly(): void
    {
        $user = $this->user();
        $this->warehouse(before: null, after: null);

        $data = $this->review($user)['data'];

        $this->assertFalse($data['found']);
        $this->assertSame(0, $data['recorded_total']);
        $this->assertStringContainsString('Журнал рекомендаций пуст', $data['conclusion']);
    }

    /**
     * Вывод всегда говорит об изменении, а не о доказанной причине.
     *
     * Это не украшение формулировки: недобор мог сократиться и сам по себе,
     * и без оговорки замер превращается в присвоение чужой заслуги.
     */
    public function test_the_verdict_never_claims_a_cause(): void
    {
        $user = $this->user();
        $this->recommend($user);
        $this->warehouse(before: ['shortfall' => 97000.0, 'fact' => 15000.0], after: ['shortfall' => 12000.0, 'fact' => 88000.0]);

        $data = $this->review($user)['data'];

        $this->assertSame(EffectReport::CAUSALITY_CAVEAT, $data['causality_note']);
        $this->assertStringContainsString('не доказанная причина', $data['conclusion']);
    }

    /**
     * Витрина лежит — замер не выдаёт это за «рекомендации не сработали».
     */
    public function test_a_dead_warehouse_is_not_a_verdict(): void
    {
        $user = $this->user();
        $this->recommend($user);

        Http::fake(fn () => Http::response('', 503));

        $result = $this->review($user);

        $this->assertFalse($result['success']);
        $this->assertSame('data_source_unavailable', $result['code']);
    }
}
