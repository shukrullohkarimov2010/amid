<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SemanticLayer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Слой знает, чего в данных нет, и не даёт подменить это близким показателем.
 *
 * Проверяется класс вопросов, а не конкретные формулировки одного вопроса:
 * каждое правило — с несколькими склонениями и языками и с противоположным
 * примером, где данные есть и слой обязан молчать.
 */
class SemanticLayerTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function absentQuestions(): array
    {
        return [
            'чистая прибыль' => ['Какая чистая прибыль за ноябрь?', 'net_profit'],
            'чистой прибыли' => ['Сравни динамику чистой прибыли по месяцам', 'net_profit'],
            'прибыль нетто' => ['покажи прибыль нетто за квартал', 'net_profit'],
            'чистая прибыль, таджикский' => ['Фоидаи софи барои моҳи ноябр чӣ қадар аст?', 'net_profit'],
            'net profit' => ['What was the net profit in November?', 'net_profit'],
            'расходы по статьям' => ['Какие у нас расходы за ноябрь по статьям?', 'operating_expenses'],
            'операционные расходы' => ['Сколько составили операционные расходы сети?', 'operating_expenses'],
            'расходы на аренду' => ['Какие расходы на аренду по магазинам?', 'operating_expenses'],
            'expenses' => ['Show expenses by month', 'operating_expenses'],
            'сумма скидок' => ['Какая сумма скидок за октябрь?', 'discounts'],
            'дисконтные карты' => ['продажи по дисконтным картам за октябрь', 'discounts'],
            'сколько скидок' => ['Сколько всего скидок мы дали?', 'discounts'],
            'общие скидки' => ['покажи общие скидки по магазинам', 'discounts'],
            'скидки были' => ['какие скидки были в ноябре', 'discounts'],
            'выполнение плана' => ['Каково выполнение плана по выручке за ноябрь?', 'plan_fact'],
            'план-факт' => ['покажи план-факт по магазинам', 'plan_fact'],
            'plan vs fact' => ['plan vs fact for November', 'plan_fact'],
            'по продавцам' => ['выручка по продавцам за ноябрь', 'seller'],
            'лучший продавец' => ['кто лучший продавец за октябрь', 'seller'],
            'по покупателям' => ['топ 5 покупателей по выручке', 'buyer'],
            'по клиентам' => ['выручка по клиентам за ноябрь', 'buyer'],
        ];
    }

    #[DataProvider('absentQuestions')]
    public function test_a_question_about_an_absent_measure_is_recognised(string $question, string $expectedId): void
    {
        $absent = SemanticLayer::absentMeasureIn($question);

        $this->assertNotNull($absent, $question);
        $this->assertSame($expectedId, $absent['id']);
        $this->assertNotSame('', $absent['label']);
        $this->assertNotSame('', $absent['answer_policy']);
        $this->assertNotSame([], $absent['nearest']);
        $this->assertSame('absent', $absent['status']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function questionsWithData(): array
    {
        return [
            'выручка' => ['Выручка по магазинам за прошлую неделю'],
            'валовая маржа' => ['Какая валовая маржа за ноябрь?'],
            'маржа' => ['маржа по категориям за октябрь'],
            // «Прибыль» без уточнения — это вопрос о трактовке, а не об отсутствующем показателе.
            'прибыль без уточнения' => ['Какая прибыль за ноябрь?'],
            'списания' => ['Сколько мы потеряли на списаниях и какие расходы на списание за ноябрь?'],
            'закупки' => ['Какие расходы на закупку у поставщиков за ноябрь?'],
            'себестоимость' => ['себестоимость проданного за октябрь'],
            'удержание покупателей' => ['Какова доля возвращающихся покупателей?'],
            'чистая выручка' => ['чистая выручка за октябрь без возвратов'],
            'планограмма' => ['планограмма выкладки в зале'],
            'обычный вопрос' => ['Сколько чеков было вчера?'],
            // Товар «со скидкой» и акция — вопрос о товарах, а не о показателе «скидки».
            'товары со скидкой' => ['какие товары продаются со скидкой в ноябре'],
            'акционные товары' => ['продажи акционных товаров за октябрь'],
            // У заказов покупатель есть (customer_name): разрез по клиентам заказов не пробел данных.
            'клиенты по заказам' => ['топ 5 клиентов по сумме заказов за ноябрь'],
            'покупатели заказов' => ['выручка по покупателям в заказах'],
            'customers orders' => ['top 5 customers by orders amount'],
            'пусто' => ['   '],
        ];
    }

    #[DataProvider('questionsWithData')]
    public function test_a_question_the_data_can_answer_is_left_alone(string $question): void
    {
        $this->assertNull(SemanticLayer::absentMeasureIn($question), $question);
    }

    public function test_a_question_naming_two_absent_measures_reports_the_first_and_lists_the_rest(): void
    {
        $absent = SemanticLayer::absentMeasureIn('Какая чистая прибыль и какие расходы по статьям за ноябрь?');

        $this->assertNotNull($absent);
        $this->assertSame('net_profit', $absent['id']);
        $this->assertContains('operating_expenses', $absent['also']);
    }

    public function test_every_absent_measure_in_the_configuration_has_valid_rules_and_a_policy(): void
    {
        $layer = $this->app->make(SemanticLayer::class);

        $this->assertNotSame([], $layer->absentMeasures());

        foreach ((array) config('semantic-layer.absent') as $id => $definition) {
            $this->assertContains($definition['kind'], ['measure', 'dimension'], (string) $id);
            $this->assertNotSame('', trim((string) $definition['answer_policy']), (string) $id);
            $this->assertNotSame([], $definition['nearest'], (string) $id);

            foreach ($definition['match'] as $language => $patterns) {
                $this->assertContains($language, ['ru', 'tg', 'en'], (string) $id);

                foreach ($patterns as $pattern) {
                    $this->assertNotFalse(
                        @preg_match('~(?<![\p{L}\p{N}])(?:'.$pattern.')~iu', 'проверка'),
                        sprintf('Некорректное выражение %s::%s', $id, $pattern),
                    );
                }
            }
        }
    }

    public function test_an_absent_measure_is_not_a_measure_of_the_schema(): void
    {
        $schema = $this->app->make(AnalyticsSchema::class);

        // Если показатель однажды появится в схеме, слой должен перестать называть его отсутствующим:
        // правило устареет, и этот тест напомнит убрать его из конфигурации.
        foreach (array_keys((array) config('semantic-layer.absent')) as $id) {
            foreach ($schema->tables() as $table) {
                $this->assertFalse($schema->hasMeasure($table, (string) $id), sprintf('%s описан в таблице %s', $id, $table));
            }
        }
    }

    public function test_measure_status_is_defined_partial_or_absent(): void
    {
        $layer = $this->app->make(SemanticLayer::class);

        $this->assertSame('defined', $layer->measureStatus('sales', 'revenue'));
        $this->assertSame('partial', $layer->measureStatus('sales', 'margin'));
        $this->assertSame(['zero_cost'], $layer->measureCaveats('sales', 'margin'));
        $this->assertSame('absent', $layer->measureStatus('sales', 'net_profit'));
        $this->assertSame('absent', $layer->measureStatus('no_such_table', 'revenue'));
    }

    public function test_checks_are_additive_along_the_axes_they_actually_are(): void
    {
        $layer = $this->app->make(SemanticLayer::class);

        // Сумма складывается везде.
        $this->assertTrue($layer->isAdditive('sales', 'revenue', ['category']));
        $this->assertTrue($layer->isAdditive('sales', 'revenue', ['warehouse', 'date']));

        // Чек принадлежит одному магазину и одному дню, но повторяется по категориям и товарам.
        $this->assertTrue($layer->isAdditive('sales', 'orders_count', ['warehouse']));
        $this->assertTrue($layer->isAdditive('sales', 'orders_count', ['date']));
        $this->assertFalse($layer->isAdditive('sales', 'orders_count', ['category']));
        $this->assertFalse($layer->isAdditive('sales', 'orders_count', ['sku']));
        $this->assertFalse($layer->isAdditive('sales', 'orders_count', ['warehouse', 'category']));
        $this->assertFalse($layer->isAdditive('sales', 'orders_count'));

        // Артикул принадлежит одной категории, но торгуется в разных магазинах и днях.
        $this->assertTrue($layer->isAdditive('sales', 'sku_count', ['category']));
        $this->assertFalse($layer->isAdditive('sales', 'sku_count', ['warehouse']));
        $this->assertFalse($layer->isAdditive('sales', 'sku_count', ['date']));

        // Дни складываются только по времени.
        $this->assertTrue($layer->isAdditive('sales', 'days_count', ['date']));
        $this->assertFalse($layer->isAdditive('sales', 'days_count', ['warehouse']));
    }

    public function test_ratios_and_extremes_are_never_additive(): void
    {
        $layer = $this->app->make(SemanticLayer::class);

        foreach ([['sales', 'average_check'], ['sales', 'margin_percent'], ['sales', 'average_price'], ['stock', 'max_price'], ['stock', 'min_price'], ['stock', 'average_price']] as [$table, $measure]) {
            $this->assertFalse($layer->isAdditive($table, $measure, ['warehouse']), $table.'.'.$measure);
            $this->assertFalse($layer->isAdditive($table, $measure, ['date']), $table.'.'.$measure);
        }
    }

    public function test_a_snapshot_is_not_added_across_dates_but_is_across_stores(): void
    {
        $layer = $this->app->make(SemanticLayer::class);

        $this->assertTrue($layer->isAdditive('stock', 'quantity', ['warehouse']));
        $this->assertTrue($layer->isAdditive('stock', 'stock_value', ['category']));
        $this->assertFalse($layer->isAdditive('stock', 'quantity', ['date']));
    }

    public function test_additivity_by_name_requires_every_table_that_defines_the_measure(): void
    {
        $layer = $this->app->make(SemanticLayer::class);

        $this->assertTrue($layer->isAdditiveByName('revenue'));
        $this->assertFalse($layer->isAdditiveByName('orders_count'));
        $this->assertFalse($layer->isAdditiveByName('average_check'));
        $this->assertNull($layer->isAdditiveByName('column_the_schema_does_not_know'));
    }

    public function test_company_settings_come_from_the_configuration(): void
    {
        $layer = $this->app->make(SemanticLayer::class);

        $this->assertSame('Asia/Dushanbe', $layer->companyTimezone());
        $this->assertSame(1, $layer->weekStartsOn());
        $this->assertSame(0.85, $layer->threshold('complete_day_ratio'));

        config(['semantic-layer.company.timezone' => 'Not/AZone', 'semantic-layer.company.week_starts_on' => 9]);

        $this->assertSame('UTC', $layer->companyTimezone());
        $this->assertSame(1, $layer->weekStartsOn());
    }

    /**
     * DATA-011: «чистая прибыль» и подобные не подменяются близким показателем. Слой — единственное место, где
     * записано «этого в данных нет»: идентификатор отсутствующего не должен существовать в схеме (иначе слой врёт),
     * а «ближайшие» обязаны существовать (иначе ответ предложит то, чего нет).
     */
    public function test_absent_measures_are_really_absent_and_their_nearest_exist(): void
    {
        $schema = new AnalyticsSchema;
        $layer = new SemanticLayer($schema);

        $this->assertNotSame([], $layer->absentMeasures());

        foreach ($layer->absentMeasures() as $id => $definition) {
            foreach ($schema->tables() as $table) {
                $this->assertFalse($schema->hasMeasure($table, $id), "«{$id}» описан в схеме ({$table}), но числится отсутствующим");
                $this->assertFalse($schema->hasColumn($table, $id), "«{$id}» есть колонкой ({$table}), но числится отсутствующим");
                $this->assertSame('absent', $layer->measureStatus($table, $id));
            }

            $this->assertNotSame('', $definition['answer_policy'], $id.': без правила ответа слой молчит');
            $this->assertNotSame([], $definition['nearest'], $id);

            foreach ($definition['nearest'] as $nearest) {
                $known = false;

                foreach ($schema->tables() as $table) {
                    $known = $known || $schema->hasMeasure($table, $nearest) || $schema->hasColumn($table, $nearest);
                }

                $this->assertTrue($known, "{$id}: ближайший «{$nearest}» схеме неизвестен");
            }
        }
    }

    public function test_the_policy_of_an_absent_measure_forbids_the_substitute(): void
    {
        foreach ((new SemanticLayer(new AnalyticsSchema))->absentMeasures() as $id => $definition) {
            $this->assertMatchesRegularExpression('/не\s+(?:подмен|выда|назыв|считай|заменя|приравнив)|нельзя/iu', $definition['answer_policy'], $id.': правило не запрещает подмену');
        }
    }
}
