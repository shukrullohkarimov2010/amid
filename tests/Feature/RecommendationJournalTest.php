<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Models\Recommendation;
use App\Models\User;
use App\Services\Recommendations\RecommendationJournal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Журнал рекомендаций.
 *
 * Проверяется не то, что строка сохранилась, — это Eloquent. Проверяется,
 * ЧТО именно попадает в журнал: замер эффекта через месяц будет опираться
 * ровно на эти строки, и лишняя запись превратится в отчёт о рекомендации,
 * которой не было, а потерянная граница окна сделает замер невозможным.
 */
class RecommendationJournalTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function toolCall(array $rows, bool $success = true, ?array $period = ['start' => '2026-05-16', 'end' => '2026-08-13']): ToolCall
    {
        $data = ['found' => true, 'rows' => $rows];

        if ($period !== null) {
            $data['period'] = $period + ['label' => 'последние 90 дней', 'days' => 90];
        }

        return new ToolCall(
            id: 'call_1',
            name: 'analyze_underperformance',
            arguments: [],
            result: ['success' => $success, 'data' => $data],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $cause = 'нет на полке', string $action = 'довезти'): array
    {
        return [
            'product_name' => 'Виски «Купаж» 0,5 л',
            'sku' => 'ALCO-00001',
            'category' => 'Алкогольная продукция',
            'warehouse' => 'Гипермаркет Север',
            'fact' => 15000.0,
            'expected' => 115000.0,
            'shortfall' => 100000.0,
            'cause' => $cause,
            'action' => $action,
        ];
    }

    /**
     * Совет сохраняется вместе с тем, по чему его можно перемерить:
     * парой, причиной, действием и границей окна.
     */
    public function test_a_recommendation_is_written_with_everything_needed_to_remeasure_it(): void
    {
        $user = $this->user();

        $written = (new RecommendationJournal)->record($user, [$this->toolCall([$this->row()])]);

        $this->assertSame(1, $written);

        $saved = Recommendation::query()->firstOrFail();

        $this->assertSame('Виски «Купаж» 0,5 л', $saved->product_name);
        $this->assertSame('Гипермаркет Север', $saved->warehouse);
        $this->assertSame('нет на полке', $saved->cause);
        $this->assertSame('довезти', $saved->action);
        $this->assertSame(100000.0, $saved->shortfall);
        // Граница знания — то, от чего отсчитывается «что было после».
        $this->assertSame('2026-08-13', $saved->period_end->format('Y-m-d'));
    }

    /**
     * Один и тот же вопрос задают по нескольку раз в неделю. Без защиты от
     * повтора журнал за месяц состоял бы из тридцати копий одной строки,
     * а замер считал бы одну рекомендацию тридцатью.
     */
    public function test_the_same_advice_is_not_written_twice(): void
    {
        $user = $this->user();
        $journal = new RecommendationJournal;

        $journal->record($user, [$this->toolCall([$this->row()])]);
        $journal->record($user, [$this->toolCall([$this->row()])]);

        $this->assertSame(1, Recommendation::query()->count());
    }

    /**
     * Сменилась причина — сменился и совет. «Сравнять цену» после «довезти»
     * это другая рекомендация, и мерить её надо отдельно.
     */
    public function test_a_changed_cause_is_a_new_recommendation(): void
    {
        $user = $this->user();
        $journal = new RecommendationJournal;

        $journal->record($user, [$this->toolCall([$this->row()])]);
        $journal->record($user, [$this->toolCall([$this->row('цена выше сетевой', 'сравнять цену с сетевой')])]);

        $this->assertSame(2, Recommendation::query()->count());
    }

    /**
     * «Новинка ещё разгоняется» — это совет ничего не делать. Мерить через
     * месяц, сработало ли бездействие, нечего: срабатывать было нечему.
     */
    public function test_advice_to_do_nothing_is_not_a_recommendation(): void
    {
        $user = $this->user();

        (new RecommendationJournal)->record($user, [
            $this->toolCall([$this->row('новинка', 'не трогать, вернуться к позиции через месяц')]),
        ]);

        $this->assertSame(0, Recommendation::query()->count());
    }

    /**
     * Неудачный вызов инструмента рекомендацией не является: там нет ни
     * чисел, ни пар — записывать в журнал нечего.
     */
    public function test_a_failed_tool_call_writes_nothing(): void
    {
        $user = $this->user();

        (new RecommendationJournal)->record($user, [$this->toolCall([$this->row()], success: false)]);

        $this->assertSame(0, Recommendation::query()->count());
    }

    /**
     * Без окна рекомендация неизмерима: неизвестно, от какой границы
     * отсчитывать «что было после». Такую строку лучше не заводить вовсе,
     * чем завести и никогда не померить.
     */
    public function test_a_recommendation_without_a_window_is_not_written(): void
    {
        $user = $this->user();

        (new RecommendationJournal)->record($user, [$this->toolCall([$this->row()], period: null)]);

        $this->assertSame(0, Recommendation::query()->count());
    }

    /**
     * Зрелость считается по данным, а не по календарю: витрина отстаёт от
     * календаря, и «прошло три недели» может означать «в данных прошло
     * четыре дня».
     */
    public function test_only_recommendations_the_data_has_outlived_are_ripe(): void
    {
        $user = $this->user();
        $journal = new RecommendationJournal;

        $journal->record($user, [$this->toolCall([$this->row()], period: ['start' => '2026-05-16', 'end' => '2026-08-13'])]);

        // Витрина доехала лишь до 20 августа — прошло семь дней.
        $this->assertSame([], $journal->ripe($user, '2026-08-20', 14, 10));

        // И до 10 сентября — прошло двадцать восемь.
        $this->assertCount(1, $journal->ripe($user, '2026-09-10', 14, 10));
    }

    /**
     * Журнал ведётся по пользователю: чужие советы в замер не попадают.
     */
    public function test_the_journal_is_scoped_to_its_user(): void
    {
        $mine = $this->user();
        $other = $this->user();
        $journal = new RecommendationJournal;

        $journal->record($other, [$this->toolCall([$this->row()])]);

        $this->assertSame([], $journal->ripe($mine, '2026-09-10', 14, 10));
        $this->assertSame(0, $journal->count($mine));
        $this->assertSame(1, $journal->count($other));
    }
}
