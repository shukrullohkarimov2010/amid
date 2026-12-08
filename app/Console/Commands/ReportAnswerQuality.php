<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\QueryLog;
use Illuminate\Console\Command;

/**
 * Что чат отвечает живым людям.
 *
 * Приёмка `agent:evaluate` меряет качество на придуманных вопросах, и это
 * её предел: она проверяет то, о чём мы догадались спросить. Настоящую
 * оценку даёт только журнал — какие вопросы задают на самом деле и как
 * часто в ответ приходит отказ.
 *
 * Считаются три доли, и каждая означает свою беду:
 *
 *  - «не понял вопрос» — разбор не узнал формулировку. Лечится разбором;
 *  - «нет данных» и «источник недоступен» — сломан инструмент или лежит
 *    витрина. Лечится кодом или эксплуатацией, но не промптом;
 *  - «ответ отклонён проверкой» — модель выдумала цифру. Рубеж сработал,
 *    но пользователь ответа не получил.
 *
 * Ни один из трёх случаев не виден в тестах: там вопросы наши, а не людей.
 */
final class ReportAnswerQuality extends Command
{
    protected $signature = 'agent:quality
        {--days=30 : За сколько последних дней считать}
        {--show=10 : Сколько неудачных вопросов показать}
        {--json : Машиночитаемый отчёт}';

    protected $description = 'Доля отказов в живых ответах чата по журналу запросов';

    /**
     * Признаки исходов в тексте ответа.
     *
     * Список здесь уместен, в отличие от рубежей проверки: цена ошибки —
     * неточность в отчёте, а не пропущенная выдумка. Формулировки задаёт
     * само приложение, поэтому список полон ровно настолько, насколько
     * полон перечень его собственных отказов.
     *
     * @var array<string, list<string>>
     */
    private const OUTCOMES = [
        'не понял вопрос' => ['Я не понял, что именно посчитать'],
        'объекта нет в данных' => ['В данных нет ни товара, ни категории'],
        'нет данных' => ['нет данных по этому запросу', 'данные не найдены'],
        'источник недоступен' => ['источник данных временно недоступен', 'витрина данных временно недоступна'],
        'только чтение' => ['только в режиме чтения', 'только на чтение'],
    ];

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $since = now()->subDays($days);

        $logs = QueryLog::query()
            ->where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->get(['query', 'response', 'source', 'execution_time_ms', 'created_at']);

        if ($logs->isEmpty()) {
            $this->warn(sprintf('За последние %d дней в журнале пусто — мерить нечего.', $days));

            return self::SUCCESS;
        }

        $counts = ['ответ по данным' => 0];
        $failures = [];

        foreach ($logs as $log) {
            $outcome = $this->outcomeOf((string) $log->response);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;

            if ($outcome !== 'ответ по данным' && $outcome !== 'только чтение') {
                $failures[] = ['question' => (string) $log->query, 'outcome' => $outcome];
            }
        }

        $total = $logs->count();
        $answered = $counts['ответ по данным'];

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'days' => $days,
                'total' => $total,
                'answered_percent' => round(100 * $answered / $total, 1),
                'outcomes' => $counts,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info(sprintf('Вопросов за %d дней: %d', $days, $total));
        $this->newLine();

        arsort($counts);

        foreach ($counts as $outcome => $count) {
            $this->line(sprintf(
                '  %-24s %5d  %5.1f%%',
                $outcome,
                $count,
                100 * $count / $total,
            ));
        }

        $this->newLine();
        $this->line(sprintf(
            '  Отвечено по данным: <fg=%s>%.1f%%</>',
            100 * $answered / $total >= 80 ? 'green' : 'yellow',
            100 * $answered / $total,
        ));

        $show = max(0, (int) $this->option('show'));

        if ($failures !== [] && $show > 0) {
            $this->newLine();
            $this->line('Вопросы без ответа — с них и начинать:');

            foreach (array_slice($failures, 0, $show) as $failure) {
                $this->line(sprintf('  <fg=gray>%s</>  %s', $failure['outcome'], $failure['question']));
            }
        }

        return self::SUCCESS;
    }

    private function outcomeOf(string $response): string
    {
        $normalized = mb_strtolower($response);

        foreach (self::OUTCOMES as $outcome => $markers) {
            foreach ($markers as $marker) {
                if (str_contains($normalized, mb_strtolower($marker))) {
                    return $outcome;
                }
            }
        }

        return 'ответ по данным';
    }
}
