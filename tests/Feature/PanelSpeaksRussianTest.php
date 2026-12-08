<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Charts\WidgetBuilder;
use App\Support\Measures;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Панель показателей говорит по-русски.
 *
 * Латиница посреди русского ответа читается не как название показателя,
 * а как сбой: на живом ответе ABC/XYZ в легенде стояло «Выручка», а рядом
 * «rank», «periods_with_sales», «periods_total», «variation_percent», и
 * первая колонка таблицы называлась «item».
 *
 * Причина была не в забытом слове, а в устройстве: словарь подписей жил
 * в трёх копиях — в сборщике виджетов, в ai-widgets.js и в ai-chart.js.
 * Копии разошлись. Поэтому проверяется не только результат, но и то,
 * что копия не появилась снова.
 */
class PanelSpeaksRussianTest extends TestCase
{
    /**
     * Каждое поле витрины имеет подпись.
     *
     * Без этой проверки новый показатель в схеме молча уезжает на экран
     * латиницей: сборщик виджетов ничего не сообщает — он просто выводит
     * имя поля как есть.
     */
    public function test_every_warehouse_field_has_a_russian_title(): void
    {
        $schema = app(AnalyticsSchema::class);
        $missing = [];

        foreach ($schema->tables() as $table) {
            foreach ([...array_keys($schema->columns($table)), ...array_keys($schema->measures($table))] as $field) {
                if (! array_key_exists($field, Measures::TITLES)) {
                    $missing[] = $table.'.'.$field;
                }
            }
        }

        $this->assertSame(
            [],
            $missing,
            'Поля витрины без русской подписи (добавь в Measures::TITLES): '.implode(', ', $missing),
        );
    }

    /**
     * Сумма в таблицах поставок — деньги, и график подписывает её валютой.
     *
     * Показатель, которого нет в списке денежных полей, уходит на график как «штуки»: «9 103 558,54» без знака валюты
     * читается как количество. На живом ответе так вышла сумма закупок у поставщиков.
     */
    public function test_every_money_measure_of_the_supply_tables_is_listed_as_money(): void
    {
        $schema = app(AnalyticsSchema::class);
        $missing = [];

        foreach ([
            AnalyticsSchema::TABLE_PURCHASES, AnalyticsSchema::TABLE_SUPPLIER_SETTLEMENTS, AnalyticsSchema::TABLE_RECEIPTS,
            AnalyticsSchema::TABLE_SUPPLIER_RETURNS, AnalyticsSchema::TABLE_CUSTOMER_RETURNS, AnalyticsSchema::TABLE_TRANSFERS,
            AnalyticsSchema::TABLE_RECOUNTS, AnalyticsSchema::TABLE_INVENTORY_COUNTS, AnalyticsSchema::TABLE_STOCK_SURPLUSES,
        ] as $table) {
            foreach ($schema->table($table)['measures'] as $name => $definition) {
                $isMoney = in_array($definition['unit'] ?? null, ['RUB', 'TJS'], true);

                if ($isMoney && ! in_array($name, Measures::MONEY, true) && ! in_array($name, Measures::NOT_ADDITIVE, true)) {
                    $missing[] = $table.'.'.$name;
                }
            }
        }

        $this->assertSame([], $missing, 'Денежные показатели вне Measures::MONEY: '.implode(', ', $missing));
    }

    /**
     * Поля, которые инструменты считают сами.
     *
     * В схеме витрины их нет — они появляются в разборе, — и именно они
     * дошли до пользователя латиницей.
     *
     * @return array<int, array{string}>
     */
    public static function computedFields(): array
    {
        return array_map(static fn (string $field): array => [$field], [
            // ABC/XYZ — то, что было видно на экране.
            'item', 'rank', 'share_percent', 'cumulative_share_percent',
            'abc_group', 'xyz_group', 'group',
            'periods_with_sales', 'periods_total', 'variation_percent',
            // Недобор по парам товар — магазин.
            'fact', 'expected', 'shortfall', 'weak_months', 'months_with_sales',
            'days_of_stock', 'network_price', 'cause', 'action',
            // Разбор свойств и аналитика запасов.
            'values_count', 'recognized_skus', 'coverage_percent',
            'stock_quantity', 'sold_quantity', 'average_daily_sales',
            'days_of_supply', 'turnover_ratio',
            // Анализ состава чека — то, что было видно латиницей на легенде.
            'partner', 'item_a', 'item_b', 'baskets_together',
            'baskets_with_partner', 'baskets_with_a', 'baskets_with_b',
            'baskets_expected', 'support_percent', 'confidence_percent',
            'confidence_a_to_b_percent',
            // Средний чек, динамика, разбор свойств: поля нашла сплошная проверка
            // всех инструментов, а не жалоба с экрана.
            'baskets', 'check_from', 'check_to', 'revenue_share_percent',
            'baskets_with', 'basket_share_percent', 'average_check_with',
            'average_check_without', 'uplift', 'change_absolute', 'average_per_sku',
        ]);
    }

    #[DataProvider('computedFields')]
    public function test_a_computed_field_has_a_russian_title(string $field): void
    {
        $title = Measures::title($field);

        $this->assertNotSame($field, $title, "Поле {$field} осталось без русской подписи.");
        $this->assertMatchesRegularExpression('/\p{Cyrillic}/u', $title);
    }

    /**
     * Разбор ABC/XYZ целиком: ни одной латинской подписи в панели.
     *
     * Проверяется собранная панель, а не словарь: подпись может потеряться
     * не только из-за пропущенного слова, но и оттого, что виджет её
     * не запросил.
     */
    public function test_an_abc_panel_carries_no_latin_labels(): void
    {
        $widgets = (new WidgetBuilder)->build([new ToolCall(
            id: 'c1',
            name: 'abc_xyz_analysis',
            arguments: [],
            result: [
                'success' => true,
                'data' => [
                    'measure_label' => 'Выручка',
                    'chart_rows' => 'items',
                    'chart_label' => 'item',
                    'items' => [
                        $this->item('Торт бисквитный «Сладкий Мир» 90 г', 8_528_231.58, 1, 26.14),
                        $this->item('Корм для собак сухой «Хвостики» 2 кг', 8_012_004.10, 2, 18.02),
                        $this->item('Молоко «Лугово» 0,9 л', 4_120_744.30, 3, 31.77),
                    ],
                ],
            ],
        )]);

        $this->assertNotSame([], $widgets, 'Панель по разбору ABC не собралась.');

        foreach ($widgets as $widget) {
            foreach ($widget['datasets'] ?? [] as $dataset) {
                $this->assertMatchesRegularExpression(
                    '/\p{Cyrillic}/u',
                    (string) ($dataset['title'] ?? ''),
                    'Ряд графика подписан латиницей: '.($dataset['label'] ?? '?'),
                );
            }

            foreach ($widget['column_titles'] ?? [] as $column => $title) {
                $this->assertMatchesRegularExpression(
                    '/\p{Cyrillic}/u',
                    (string) $title,
                    "Колонка таблицы подписана латиницей: {$column}",
                );
            }
        }
    }

    /**
     * Словарь подписей остаётся один.
     *
     * Копия на клиенте — это ровно та ошибка, которая довела «rank» и
     * «periods_total» до экрана: сервер знал русское название, а рисовал
     * подпись клиент по своему списку, отставшему на несколько правок.
     *
     * @return array<int, array{string}>
     */
    public static function clientScripts(): array
    {
        return [['resources/js/ai-widgets.js'], ['resources/js/ai-chart.js']];
    }

    #[DataProvider('clientScripts')]
    public function test_the_client_keeps_no_dictionary_of_its_own(string $path): void
    {
        $source = file_get_contents(base_path($path));

        $this->assertIsString($source);

        // Ключи словаря узнаются по паре «имя поля: строка». Проверяются
        // самые ходовые показатели: если копия словаря вернётся, она
        // начнётся именно с них.
        foreach (['revenue', 'quantity', 'reserved', 'available'] as $field) {
            $this->assertDoesNotMatchRegularExpression(
                '/\b'.$field.':\s*[\'"]/u',
                $source,
                "В {$path} снова заведён свой словарь подписей — подписывать поля должен сервер.",
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $name, float $value, int $rank, float $variation): array
    {
        return [
            'item' => $name,
            'value' => $value,
            'share_percent' => 26.14,
            'cumulative_share_percent' => 26.14,
            'abc_group' => 'A',
            'rank' => $rank,
            'periods_with_sales' => 14,
            'periods_total' => 12,
            'variation_percent' => $variation,
            'xyz_group' => 'Y',
            'group' => 'AY',
        ];
    }
}
