<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\RequiresDataSource;
use App\Contracts\ToolInterface;
use App\Models\User;
use App\Services\Tools\ToolRegistry;
use Illuminate\Console\Command;
use Throwable;

/**
 * Проверка инструментов по ЖИВОЙ витрине.
 *
 * Появилась после находки, которая иначе не находится: при 563 зелёных
 * тестах три инструмента не работали вовсе и на любой вопрос отвечали
 * «витрина данных временно недоступна». Причина у всех была одна —
 * псевдоним агрегата назван именем колонки, и ClickHouse отвечал
 * ILLEGAL_AGGREGATION. Подставная витрина в тестах отвечает на любой SQL,
 * поэтому такая ошибка на ней невидима.
 *
 * Здесь каждый инструмент вызывается с осмысленными аргументами по
 * настоящей базе. Проверяется не число в ответе — его проверяет
 * agent:evaluate, — а то, что инструмент вообще работает.
 *
 * Отдельно проверяется и обратное: инструмент, вернувший «данных нет»,
 * засчитывается как рабочий. Пустой результат — достоверный ответ,
 * и требовать непустой значило бы привязать приёмку к содержимому базы.
 */
final class CheckToolsAgainstWarehouse extends Command
{
    protected $signature = 'analytics:tools-selftest {--json : Машиночитаемый отчёт}';

    protected $description = 'Вызвать каждый инструмент по живой витрине и убедиться, что он работает';

    /**
     * Аргументы, при которых инструмент делает содержательную работу.
     *
     * Пустой вызов проверяет только разбор аргументов: он не доходит
     * до запроса и потому ничего не доказывает. Значения подобраны так,
     * чтобы каждый инструмент действительно обратился к источнику.
     *
     * @var array<string, array<string, mixed>>
     */
    private const CALLS = [
        'describe_data' => [],
        'data_availability' => [],
        'calculate' => ['expression' => '2 + 2'],
        'resolve_entity' => ['query' => 'молоко', 'entity_type' => 'product'],
        'run_pivot_query' => ['measures' => ['revenue', 'margin'], 'dimensions' => ['category'], 'period' => 'last_90_days'],
        'run_pivot_query_stock' => ['table' => 'stock', 'measures' => ['quantity', 'available'], 'dimensions' => ['warehouse']],
        'run_pivot_query_weekday' => ['measures' => ['revenue'], 'dimensions' => ['weekday'], 'period' => 'last_90_days'],
        // Отбор по складу и показатели, которых нет в остальных вызовах:
        // каждая ветка сборки запроса проверяется живой витриной отдельно.
        'run_pivot_query_warehouse_filter' => [
            'measures' => ['revenue', 'orders_count', 'average_check', 'sku_count'],
            'filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Гипермаркет Север']],
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
        ],
        'run_pivot_query_by_year' => ['measures' => ['revenue', 'margin'], 'dimensions' => ['year'], 'period' => 'all_time'],
        'run_pivot_query_orders' => ['table' => 'orders', 'measures' => ['orders_count'], 'dimensions' => ['status'], 'period' => 'last_90_days'],
        'analyze_trend' => ['measure' => 'revenue', 'grain' => 'month', 'period' => 'last_12_months'],
        'abc_xyz_analysis' => ['dimension' => 'category', 'measure' => 'revenue', 'period' => 'last_90_days'],
        'inventory_analytics' => ['action' => 'overview', 'period' => 'last_90_days'],
        'inventory_analytics_dead' => ['action' => 'dead_stock', 'period' => 'last_90_days'],
        'inventory_analytics_risk' => ['action' => 'stockout_risk', 'period' => 'last_90_days'],
        'inventory_analytics_turnover' => ['action' => 'turnover', 'period' => 'last_90_days'],
        'order_analytics' => ['period' => 'last_90_days'],
        'explain_change' => ['measure' => 'revenue', 'period' => 'last_month', 'compare_to' => 'previous_period'],
        'detect_anomalies' => ['measure' => 'revenue', 'grain' => 'day', 'period' => 'last_90_days'],
        'product_profile' => ['name' => 'молоко', 'period' => 'last_90_days'],
        // «Молоко» неоднозначно: инструмент возвращает список кандидатов и до
        // запросов продаж и остатков не доходит. Карточка по точному артикулу
        // дошла до них впервые только при живом вопросе — и упала на
        // ILLEGAL_AGGREGATION, потому что псевдоним затенял колонку.
        'product_profile_sku' => ['sku' => 'MILK-00011', 'period' => 'last_90_days'],
        'analyze_product_attributes' => ['query' => 'лимонад', 'period' => 'last_90_days'],
        'basket_analysis' => ['query' => 'лимонад', 'mode' => 'together', 'period' => 'last_90_days'],
        'basket_analysis_category' => ['category' => 'Чайный напиток', 'mode' => 'together', 'period' => 'last_90_days'],
        'basket_analysis_exclusive' => ['query' => 'лимонад', 'mode' => 'exclusive', 'period' => 'last_90_days'],
        'analyze_average_check' => ['period' => 'last_90_days'],
        'analyze_average_check_category' => ['category' => 'Чайный напиток', 'period' => 'last_90_days'],
        'analyze_underperformance' => ['period' => 'last_90_days'],
        // Замер эффекта на пустом журнале до витрины не доходит и потому
        // ничего не доказывает. Настоящую проверку запроса по парам даёт
        // тест RecommendationsWorkAgainstLiveWarehouseTest: он заводит
        // рекомендацию по товару, который в витрине действительно есть.
        'review_recommendations' => [],
        'customer_retention' => ['action' => 'overview', 'period' => 'last_12_months'],
        'customer_retention_churn' => ['action' => 'churn', 'period' => 'last_12_months'],
        'customer_retention_top' => ['action' => 'top', 'period' => 'last_12_months'],
        // Перечень складов не требует ни артикула, ни названия магазина:
        // вызов проверяет сам путь к 1С, а не содержимое ответа.
        'get_inventory' => ['action' => 'all_warehouses'],
        'get_sales_analytics' => ['period' => 'last_90_days'],
        // Справочник магазинов читает свою таблицу и продажи по складам:
        // оба запроса проходят настоящую защиту чтения (слово format в ней
        // запрещено, и столбец приходится брать в обратные кавычки).
        'store_directory' => ['action' => 'list', 'question' => 'сколько магазинов в Москве'],
        'store_directory_performance' => ['action' => 'performance', 'question' => 'выручка на метр по городам', 'group_by' => 'city', 'period' => 'last_30_days'],
        'store_directory_departments' => ['action' => 'departments'],
    ];

    public function handle(ToolRegistry $registry): int
    {
        $user = User::query()->first();

        if ($user === null) {
            $this->error('В базе нет пользователей — вызывать инструменты не от кого.');

            return self::FAILURE;
        }

        $report = [];
        $failed = 0;
        $skipped = 0;

        foreach (self::CALLS as $name => $arguments) {
            // Имя вызова может нести суффикс: один инструмент проверяется
            // несколькими вызовами, потому что ветки внутри него строят
            // разные запросы, и сломаться может любая из них.
            $toolName = $this->toolNameOf($name, $registry);
            $tool = $toolName === null ? null : $registry->get($toolName);

            if ($tool === null) {
                $this->line(sprintf('  <fg=gray>—</> %-32s инструмент не зарегистрирован', $name));
                $skipped++;

                continue;
            }

            if ($tool instanceof RequiresDataSource && ! $tool->dataSourceAvailable()) {
                $this->line(sprintf('  <fg=gray>—</> %-32s источник не поднят', $name));
                $skipped++;

                continue;
            }

            [$ok, $note, $seconds] = $this->invokeTool($tool, $arguments, $user);

            if (! $ok) {
                $failed++;
            }

            $report[$name] = ['ok' => $ok, 'note' => $note, 'seconds' => round($seconds, 2)];

            $this->line(sprintf(
                '  %s %-32s %5.1f c  %s',
                $ok ? '<fg=green>✓</>' : '<fg=red>✗</>',
                $name,
                $seconds,
                $ok ? '' : '<fg=red>'.$note.'</>',
            ));
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        $this->newLine();

        if ($failed > 0) {
            $this->error(sprintf('Не работают по живой витрине: %d из %d.', $failed, count($report)));

            return self::FAILURE;
        }

        $this->info(sprintf('Работают все %d вызовов%s.', count($report), $skipped > 0 ? sprintf(' (пропущено %d)', $skipped) : ''));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{bool, string, float}
     */
    private function invokeTool(ToolInterface $tool, array $arguments, User $user): array
    {
        $started = microtime(true);

        try {
            $result = $tool->execute($arguments, $user);
        } catch (Throwable $e) {
            return [false, 'исключение: '.$e->getMessage(), microtime(true) - $started];
        }

        $seconds = microtime(true) - $started;

        if (($result['success'] ?? false) === true) {
            return [true, (string) ($result['message'] ?? ''), $seconds];
        }

        // Недоступный источник — единственный отказ, который здесь считается
        // поломкой инструмента: витрина проверена выше и поднята, значит
        // запрос отклонила она сама.
        return [false, (string) ($result['error'] ?? 'отказ без объяснения'), $seconds];
    }

    private function toolNameOf(string $callName, ToolRegistry $registry): ?string
    {
        if ($registry->get($callName) !== null) {
            return $callName;
        }

        foreach (array_keys($registry->all()) as $name) {
            if (str_starts_with($callName, $name.'_')) {
                return $name;
            }
        }

        return null;
    }
}
