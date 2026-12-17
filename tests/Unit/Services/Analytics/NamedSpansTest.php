<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\Services\Analytics\PeriodResolver;
use DateTimeImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Половины месяца и относительные дни разбираются в одном месте (P-NLP-03).
 *
 * Планировщик получает от резольвера готовые отрезки и не держит собственных копий разбора: «первая половина
 * октября и вторая» прежде склеивалась в весь октябрь, «вчера и позавчера» — в один день. Класс ошибки: число
 * настоящее, период чужой.
 */
class NamedSpansTest extends TestCase
{
    private PeriodResolver $periods;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Carbon::setTestNow('2026-12-14 12:00:00');
        $this->periods = new PeriodResolver;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Витрина загружена по заданную дату, последний день полный.
     */
    private function loadedThrough(string $last): PeriodResolver
    {
        $days = [];

        for ($offset = 41; $offset >= 0; $offset--) {
            $date = (new DateTimeImmutable($last))->modify('-'.$offset.' days');
            $days[] = ['day' => $date->format('Y-m-d'), 'lines' => 1000 + 100 * (int) $date->format('N'), 'stores' => 20];
        }

        Http::fake(function (Request $request) use ($days, $last) {
            $sql = $request->body();

            return match (true) {
                str_contains($sql, 'AS first_date') => Http::response(json_encode(['first_date' => '2026-01-01', 'last_date' => $last, 'rows' => 420000])),
                str_contains($sql, 'AS day, count() AS lines') => Http::response(implode("\n", array_map(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $days))),
                default => Http::response(''),
            };
        });

        return app(PeriodResolver::class);
    }

    /**
     * @param  list<array<string, mixed>>  $spans
     * @return list<array{string, string}>
     */
    private function windows(array $spans): array
    {
        return array_map(static fn (array $span): array => [$span['start'], $span['end']], $spans);
    }

    /**
     * @return array<string, array{string, list<array{string, string}>}>
     */
    public static function halves(): array
    {
        return [
            'первая' => ['выручка за первую половину октября', [['2026-10-01', '2026-10-15']]],
            'вторая' => ['выручка за вторую половину октября', [['2026-10-16', '2026-10-31']]],
            'в предложном падеже' => ['что продавали во второй половине октября', [['2026-10-16', '2026-10-31']]],
            'обе, месяц у второй не повторён' => ['выручка за первую половину октября и за вторую', [['2026-10-01', '2026-10-15'], ['2026-10-16', '2026-10-31']]],
            'обе с повтором слова' => ['выручка за первую половину октября и вторую половину октября', [['2026-10-01', '2026-10-15'], ['2026-10-16', '2026-10-31']]],
            'обе одним оборотом' => ['выручка за первую и вторую половину октября', [['2026-10-01', '2026-10-15'], ['2026-10-16', '2026-10-31']]],
            'сравни' => ['сравни первую половину ноября со второй', [['2026-11-01', '2026-11-15'], ['2026-11-16', '2026-11-30']]],
            'цифрой' => ['продажи за 1-ю половину октября', [['2026-10-01', '2026-10-15']]],
            'цифрой без окончания' => ['продажи за 2 половину октября', [['2026-10-16', '2026-10-31']]],
            'с годом' => ['выручка за вторую половину октября 2025', [['2025-10-16', '2025-10-31']]],
            'февраль високосного года' => ['выручка за вторую половину февраля 2024', [['2024-02-16', '2024-02-29']]],
            'февраль' => ['выручка за вторую половину февраля 2025', [['2025-02-16', '2025-02-28']]],
            'месяц не называется — год берётся последний' => ['первая половина марта', [['2026-03-01', '2026-03-15']]],
            'половины разных месяцев' => ['первая половина октября и вторая половина ноября', [['2026-10-01', '2026-10-15'], ['2026-11-16', '2026-11-30']]],
            'прописными' => ['Выручка за Первую Половину Октября', [['2026-10-01', '2026-10-15']]],
        ];
    }

    /**
     * @param  list<array{string, string}>  $expected
     */
    #[DataProvider('halves')]
    public function test_halves_of_a_month_are_named_spans(string $question, array $expected): void
    {
        $halves = $this->periods->monthHalvesIn($question);

        $this->assertSame($expected, $this->windows($halves), $question);
        $this->assertSame(['half'], array_values(array_unique(array_column($halves, 'kind'))));
        foreach ($halves as $half) {
            $length = (int) (new DateTimeImmutable($half['start']))->diff(new DateTimeImmutable($half['end']))->days + 1;

            $this->assertSame($length, $half['days'], 'число дней совпадает с границами');

            if (str_ends_with($half['start'], '-01')) {
                $this->assertSame(15, $half['days'], 'первая половина — ровно 15 дней');
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notHalves(): array
    {
        return [
            'квартал' => ['выручка за первый квартал'],
            'второй квартал' => ['выручка за второй квартал 2026'],
            'неделя' => ['выручка за вторую неделю октября'],
            'вторник' => ['выручка во вторник и в октябре'],
            'дата, а не половина' => ['выручка за первого октября'],
            'половина без месяца' => ['выручка за первую половину'],
            'месяц без половины' => ['выручка за октябрь'],
            'полугодие' => ['выручка за первое полугодие 2026'],
            'квартал после половины' => ['первая половина года и второй квартал'],
        ];
    }

    #[DataProvider('notHalves')]
    public function test_an_ordinal_word_without_a_half_is_not_a_half(string $question): void
    {
        $this->assertSame([], $this->periods->monthHalvesIn($question), $question);
    }

    public function test_a_second_ordinal_after_a_half_is_not_taken_for_a_half_when_it_names_something_else(): void
    {
        $halves = $this->periods->monthHalvesIn('первая половина октября и второй квартал');

        $this->assertSame([['2026-10-01', '2026-10-15']], $this->windows($halves));
    }

    public function test_a_half_of_a_month_takes_its_month_with_it(): void
    {
        $spans = $this->periods->namedSpansIn('выручка за первую половину октября и вторую');

        $this->assertSame([['2026-10-01', '2026-10-15'], ['2026-10-16', '2026-10-31']], $this->windows($spans), 'два отрезка, а не октябрь целиком');
        $this->assertSame(['half', 'half'], array_column($spans, 'kind'));
    }

    public function test_other_months_stay_next_to_the_half(): void
    {
        $spans = $this->periods->namedSpansIn('сравни первую половину октября с ноябрём');

        $this->assertSame([['2026-10-01', '2026-10-15'], ['2026-11-01', '2026-11-30']], $this->windows($spans));
        $this->assertSame(['half', 'month'], array_column($spans, 'kind'));
    }

    public function test_the_other_named_spans_are_unchanged(): void
    {
        $this->assertSame(
            [['2026-10-01', '2026-10-10'], ['2026-10-20', '2026-10-25']],
            $this->windows($this->periods->namedSpansIn('выручка с 1 по 10 октября и с 20 по 25 октября')),
        );
        $this->assertSame(
            [['2026-01-01', '2026-01-31'], ['2026-03-01', '2026-03-31']],
            $this->windows($this->periods->namedSpansIn('выручка за январь и март')),
        );
        $this->assertSame(
            [['2025-10-01', '2025-10-31'], ['2026-10-01', '2026-10-31']],
            $this->windows($this->periods->namedSpansIn('выручка за октябрь 2025 и октябрь 2026')),
        );
        $this->assertSame([], $this->periods->namedSpansIn('выручка по магазинам'));
    }

    public function test_explicit_spans_and_months_keep_their_old_meaning_for_the_period_is_named_checks(): void
    {
        $this->assertSame([], $this->periods->explicitSpansIn('выручка за вчера и позавчера'));
        $this->assertSame([], $this->periods->explicitSpansIn('выручка за последние 3 дня без сегодня'));
    }

    public function test_a_half_entirely_beyond_the_loaded_data_is_returned_as_asked_not_dropped(): void
    {
        $periods = $this->loadedThrough('2026-12-10');
        $halves = $periods->monthHalvesIn('сравни первую и вторую половину декабря');

        $this->assertCount(2, $halves);
        $this->assertSame('2026-12-01', $halves[0]['start']);
        $this->assertSame('2026-12-10', $halves[0]['end'], 'первая половина урезана по последнюю загруженную дату');
        $this->assertStringContainsString('урезано', $halves[0]['label']);
        $this->assertSame(['2026-12-16', '2026-12-31'], [$halves[1]['start'], $halves[1]['end']], 'второй половины в данных нет: пустота и есть ответ');
    }

    public function test_two_relative_days_are_two_windows_of_one_day(): void
    {
        foreach (['выручка за вчера и позавчера', 'выручка за позавчера и вчера', 'покажи выручку вчера и позавчера'] as $question) {
            $days = $this->periods->relativeDaysIn($question);

            $this->assertSame([['2026-12-12', '2026-12-12'], ['2026-12-13', '2026-12-13']], $this->windows($days), $question);
            $this->assertSame(['позавчера', 'вчера'], array_column($days, 'label'), $question);
            $this->assertSame([1, 1], array_column($days, 'days'));
        }
    }

    public function test_today_and_yesterday_and_the_day_before_are_three_windows(): void
    {
        $days = $this->periods->relativeDaysIn('сколько чеков было сегодня, вчера и позавчера');

        $this->assertSame([['2026-12-12', '2026-12-12'], ['2026-12-13', '2026-12-13'], ['2026-12-14', '2026-12-14']], $this->windows($days));
    }

    public function test_one_relative_day_is_not_a_set_of_days(): void
    {
        foreach (['выручка за вчера', 'что было сегодня', 'выручка за позавчера'] as $question) {
            $this->assertSame([], $this->periods->relativeDaysIn($question), $question);
        }
    }

    public function test_a_day_word_inside_another_word_is_not_a_day(): void
    {
        $this->assertSame([], $this->periods->relativeDaysIn('позавчерашний итог'), 'одно слово — один день');
        $this->assertCount(2, $this->periods->relativeDaysIn('сегодняшний и вчерашний итог'));
    }

    /**
     * @return array<string, array{string, string, string, int}>
     */
    public static function windowsWithoutToday(): array
    {
        return [
            'цифрой' => ['выручка за последние 3 дня без сегодня', '2026-12-11', '2026-12-13', 3],
            'словом' => ['выручка за последние три дня кроме сегодняшнего дня', '2026-12-11', '2026-12-13', 3],
            'не считая' => ['последние 7 дней, не считая сегодня', '2026-12-07', '2026-12-13', 7],
            'неделя' => ['продажи за последнюю неделю без сегодня', '2026-12-07', '2026-12-13', 7],
            'две недели' => ['продажи за последние 2 недели без сегодня', '2026-11-30', '2026-12-13', 14],
            'исключая' => ['последние 5 дней исключая сегодня', '2026-12-09', '2026-12-13', 5],
        ];
    }

    #[DataProvider('windowsWithoutToday')]
    public function test_the_last_days_without_today_end_yesterday(string $question, string $start, string $end, int $days): void
    {
        $spans = $this->periods->relativeDaysIn($question);

        $this->assertCount(1, $spans, $question);
        $this->assertSame([$start, $end, $days, 'range'], [$spans[0]['start'], $spans[0]['end'], $spans[0]['days'], $spans[0]['kind']], $question);
        $this->assertStringContainsString('без сегодня', $spans[0]['label']);
    }

    public function test_the_last_days_without_today_need_a_length_and_a_clear_exclusion(): void
    {
        $this->assertSame([], $this->periods->relativeDaysIn('последние дни без сегодня'), 'длина не названа');
        $this->assertSame([], $this->periods->relativeDaysIn('последние 3 дня'), 'исключения нет — это обычное окно планировщика');
        $this->assertSame([], $this->periods->relativeDaysIn('выручка без сегодня'));
    }

    public function test_with_a_lagging_mart_the_days_stay_distinct_and_the_shift_is_named(): void
    {
        $periods = $this->loadedThrough('2026-12-10');

        $days = $periods->relativeDaysIn('сколько чеков было сегодня и вчера');

        $this->assertSame([['2026-12-09', '2026-12-09'], ['2026-12-10', '2026-12-10']], $this->windows($days), 'два разных дня, а не один и тот же');
        $this->assertTrue($days[1]['shifted'], 'сдвиг к данным назван');
        $this->assertStringContainsString('по загруженным данным', $days[1]['label']);

        $pair = $periods->relativeDaysIn('вчера и позавчера');

        $this->assertSame([['2026-12-09', '2026-12-09'], ['2026-12-10', '2026-12-10']], $this->windows($pair));
    }

    public function test_a_window_without_today_moves_to_the_loaded_days_keeping_its_length(): void
    {
        $periods = $this->loadedThrough('2026-12-10');

        $spans = $periods->relativeDaysIn('последние 3 дня без сегодня');

        $this->assertCount(1, $spans);
        $this->assertSame(3, $spans[0]['days']);
        $this->assertSame('2026-12-10', $spans[0]['end'], 'по последний полный день');
        $this->assertTrue($spans[0]['shifted']);
    }

    public function test_relative_days_come_through_the_one_list_of_named_spans(): void
    {
        $spans = $this->periods->namedSpansIn('выручка за вчера и позавчера');

        $this->assertSame([['2026-12-12', '2026-12-12'], ['2026-12-13', '2026-12-13']], $this->windows($spans));
        $this->assertSame(['day', 'day'], array_column($spans, 'kind'));
    }
}
