<?php

declare(strict_types=1);

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Agent\QueryPlanner;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\PivotQueryTool;
use App\Services\Tools\ToolRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::flush();
    $this->travelTo(now()->setDate(2026, 12, 10));

    $purchases = [
        'Таджеро' => 1_000_000,
        'Таджеро Амири' => 2_000_000,
        'Таджеро Бахрома' => 1_000_000,
        'Таджеро ЕЖК' => 2_000_000,
        'Таджеро Конти' => 2_000_000,
        'Таджеро Микс' => 2_000_000,
        'Таджеро МИКС 2' => 100_000,
        'Таджеро Нестле' => 2_000_000,
        'Таджеро Соф' => 2_000_000,
        'Таджеро Фито Косметикс' => -100_000,
        'Камолот Монделез' => 6_000_000,
        'Камолот Перфетти' => 5_000_000,
        'Туркуаз Арнест' => 5_000_000,
        'Туркуаз Рошен' => 3_000_000,
        'Импорт Китай' => 6_000_000,
        'Импорт Европа' => 6_000_000,
        'Азизи' => 10_000_000,
    ];

    Http::fake(function (Request $request) use ($purchases) {
        $sql = $request->body();

        $rows = match (true) {
            str_contains($sql, 'min(date)') => [['first_date' => '2026-09-07', 'last_date' => '2026-12-10', 'rows' => 1000]],
            str_contains($sql, 'max(updated_at)') => [['updated_at' => '2026-12-10 08:00:00']],
            str_contains($sql, 'SELECT DISTINCT supplier AS value') => array_map(static fn (string $name): array => ['value' => $name], array_keys($purchases)),
            str_contains($sql, 'm_purchase_amount') && str_contains($sql, 'GROUP BY d_supplier') => array_values(array_map(
                static fn (string $name, int $amount): array => ['d_supplier' => $name, 'm_purchase_amount' => $amount],
                array_keys($purchases),
                $purchases,
            )),
            default => [],
        };

        if (str_contains($sql, 'supplier IN (')) {
            $rows = array_filter($rows, static fn (array $row): bool => str_contains($sql, "'".$row['d_supplier']."'"));
        }

        return Http::response(implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $rows,
        )));
    });
});

it('складывает контрагентов до сортировки и показывает полный состав лидеров', function (): void {
    $question = 'Топ 2 поставщиков (период: 07.09.2026 – 10.12.2026)';
    $arguments = app(QueryPlanner::class)->planAll($question)[0]->arguments;
    $result = app(PivotQueryTool::class)->execute($arguments);

    expect($result['data']['rows'])
        ->toHaveCount(2)
        ->and(array_column($result['data']['rows'], 'supplier'))->toBe(['Таджеро (10 поставщиков)', 'Камолот (2 поставщика)'])
        ->and(array_column($result['data']['rows'], 'purchase_amount'))->toBe([14_000_000.0, 11_000_000.0])
        ->and($result['data']['totals']['purchase_amount'])->toBe(55_000_000.0)
        ->and($result['data']['supplier_groups'][0]['members'])->toHaveCount(10)
        ->and($result['data']['supplier_report'])->toContain('Таджеро Фито Косметикс', 'Камолот Перфетти');
});

it('показывает суммы и контрагентов каждой запрошенной группы в чате', function (string $question, array $names, array $expected): void {
    $arguments = app(QueryPlanner::class)->planAll($question)[0]->arguments;
    expect($arguments['filters'])->toBe([$names])
        ->and($arguments['period_start'])->toBe('2026-09-07')
        ->and($arguments['period_end'])->toBe('2026-12-10');

    $user = User::factory()->create();
    $user->assignRole('admin');
    $llm = Mockery::mock(LLMDriver::class);
    $llm->shouldReceive('chat')->andReturn(new LLMResponse(content: 'Данных по запросу нет.', toolCalls: []));
    $llm->shouldReceive('stream')->andReturn([]);
    $llm->shouldReceive('embed')->andReturn([]);
    $agent = new AgentService(llm: $llm, accessControl: app(AccessControlService::class), rag: app(RAGService::class));

    foreach (app(ToolRegistry::class)->all() as $tool) {
        $agent->registerTool($tool);
    }

    $answer = '';

    foreach ($agent->streamQuery($question, $user) as $event) {
        if (preg_match('/^event: (token|replace)\r?\ndata: (.*)\r?\n\r?\n$/', $event, $parts) !== 1) {
            continue;
        }

        $content = json_decode($parts[2], true, flags: JSON_THROW_ON_ERROR)[$parts[1]];
        $answer = $parts[1] === 'replace' ? $content : $answer.$content;
    }

    expect($answer)->toContain('07.09.2026–10.12.2026', '**Таджеро** — 14'."\u{00A0}".'000'."\u{00A0}".'000,00', 'Таджеро Амири', 'Таджеро Фито Косметикс', ...$expected)
        ->not->toContain('Данных по запросу нет');
})->with([
    'период из панели' => [
        'поставшик Таджеро (период: 07.09.2026 – 10.12.2026)',
        ['column' => 'supplier', 'operator' => 'eq', 'value' => 'таджеро'],
        ['Понял «поставшик» как «поставщик»'],
    ],
    'сравнение двух групп' => [
        'Сравни сумму закупок у поставщиков Таджеро и Туркуаз за 07.09.2026–10.12.2026.',
        ['column' => 'supplier', 'operator' => 'in', 'value' => ['таджеро', 'туркуаз']],
        ['**Туркуаз** — 8'."\u{00A0}".'000'."\u{00A0}".'000,00', 'Туркуаз Арнест', 'Больше всего закупок среди выбранных у «Таджеро»'],
    ],
    'нумерованный список' => [
        'покажи этот поставшик все 1)Камолот. 2)Таджеро (период: 07.09.2026 – 10.12.2026)',
        ['column' => 'supplier', 'operator' => 'in', 'value' => ['камолот', 'таджеро']],
        ['**Камолот** — 11'."\u{00A0}".'000'."\u{00A0}".'000,00', 'Камолот Монделез'],
    ],
]);

it('ranks only the requested family together and rejects incompatible grouping options', function (): void {
    $args = [
        'table' => 'purchases', 'measures' => ['purchase_amount'], 'dimensions' => ['supplier'],
        'order_by' => 'purchase_amount', 'order_direction' => 'desc', 'only_supplier_group' => 'Таджеро',
        'period' => 'all_time', 'limit' => 3,
    ];
    $pivot = app(PivotQueryTool::class);
    $result = $pivot->execute($args);
    expect($result['success'])->toBeTrue()
        ->and($result['data']['order_by'])->toBe('purchase_amount')
        ->and($result['data']['order_direction'])->toBe('desc')
        ->and($result['data']['rows'][0]['supplier'])->toContain('Таджеро')
        ->and($result['data']['rows'][1]['supplier'])->toBe('Азизи');
    expect($pivot->execute($args + ['share_of_whole' => true])['success'])->toBeFalse();
});

it('отбирает группы по общей сумме и исключает поставщика из предыдущего вопроса', function (string $question): void {
    $plans = app(QueryPlanner::class)->planAll($question, previousQuery: 'поставщик Таджеро за 07.09.2026–10.12.2026');
    $arguments = $plans[0]->arguments;

    expect($arguments['materiality'])->toBe([['measure' => 'purchase_amount', 'min_value' => 10_000_000.0]])
        ->and($arguments['exclude_supplier_group'])->toBe('таджеро');

    $result = app(PivotQueryTool::class)->execute($arguments);

    expect($result['data']['rows_matching_threshold'])->toBe(1)
        ->and($result['data']['matching_total'])->toBe(11_000_000.0)
        ->and(array_column($result['data']['rows'], 'supplier'))->toBe(['Камолот (2 поставщика)'])
        ->and($result['data']['supplier_report'])->toContain('Камолот Монделез', 'Камолот Перфетти')
        ->not->toContain('Таджеро', 'Азизи', 'Импорт');
})->with([
    'и еше поставшик на сумму больше 10 млн',
    'покажи еше одного поставшика который закупка на 10млн больше за 3 месяца',
]);

it('показывает, что выше строгой границы нет поставщиков', function (): void {
    $plans = app(QueryPlanner::class)->planAll('Какие поставщики с закупками больше 14 млн за 07.09.2026–10.12.2026?');
    $result = app(PivotQueryTool::class)->execute($plans[0]->arguments);

    expect($result['data']['rows_matching_threshold'])->toBe(0)
        ->and($result['data']['rows'])->toBe([])
        ->and($result['data']['supplier_report'])->toContain('Поставщиков с такой суммой закупок за период нет.');
});

it('сохраняет числовой суффикс в имени одного контрагента', function (): void {
    $plans = app(QueryPlanner::class)->planAll('Поставщик Таджеро МИКС 2 (период: 07.09.2026 – 10.12.2026)');

    expect($plans[0]->arguments['filters'])->toBe([
        ['column' => 'supplier', 'operator' => 'eq', 'value' => 'таджеро микс 2'],
    ]);
});
