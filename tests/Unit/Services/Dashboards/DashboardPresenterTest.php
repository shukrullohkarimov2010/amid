<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Dashboards;

use App\Models\DashboardVersion;
use App\Services\Dashboards\DashboardPresenter;
use Tests\TestCase;

/**
 * Карточка дашборда в списке: число виджетов, подпись доступа, типы виджетов и состав миниатюры.
 * Всё считается по спецификациям виджетов — в витрину список не ходит.
 */
final class DashboardPresenterTest extends TestCase
{
    /**
     * @param  list<array<string, mixed>>  $widgets
     */
    private function version(array $widgets, int $number = 1, ?string $note = null): DashboardVersion
    {
        return new DashboardVersion(['widgets' => $widgets, 'number' => $number, 'note' => $note]);
    }

    /**
     * @param  list<string>  $dimensions
     * @return array<string, mixed>
     */
    private static function widget(string $chart = 'auto', array $dimensions = []): array
    {
        return ['title' => 'Виджет', 'tool' => 'run_pivot_query', 'arguments' => ['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => $dimensions], 'chart_type' => $chart];
    }

    public function test_the_widget_count_is_declined_in_russian(): void
    {
        $words = [1 => '1 виджет', 2 => '2 виджета', 4 => '4 виджета', 5 => '5 виджетов', 11 => '11 виджетов', 12 => '12 виджетов', 21 => '21 виджет', 22 => '22 виджета', 0 => '0 виджетов'];

        foreach ($words as $count => $expected) {
            $this->assertSame($expected, DashboardPresenter::widgetsLabel($count));
        }
    }

    public function test_access_is_named_by_people_and_roles(): void
    {
        $this->assertSame('', DashboardPresenter::accessLabel(0, 0), 'Не открыт никому — подписи доступа нет.');
        $this->assertSame('доступ: 2 чел.', DashboardPresenter::accessLabel(2, 0));
        $this->assertSame('доступ: 1 роль', DashboardPresenter::accessLabel(0, 1));
        $this->assertSame('доступ: 3 роли', DashboardPresenter::accessLabel(0, 3));
        $this->assertSame('доступ: 1 чел., 5 ролей', DashboardPresenter::accessLabel(1, 5));
    }

    public function test_the_widget_kind_follows_the_chosen_chart_and_otherwise_the_query(): void
    {
        $this->assertSame('doughnut', DashboardPresenter::widgetKind(self::widget('doughnut', ['category'])), 'Выбранный тип сильнее запроса.');
        $this->assertSame('kpi', DashboardPresenter::widgetKind(self::widget('auto', [])), 'Без разреза — одно число.');
        $this->assertSame('line', DashboardPresenter::widgetKind(self::widget('auto', ['month'])), 'Разрез по времени — линия.');
        $this->assertSame('line', DashboardPresenter::widgetKind(self::widget('auto', ['DAY'])));
        $this->assertSame('bar', DashboardPresenter::widgetKind(self::widget('auto', ['category'])), 'Прочий разрез — столбцы.');
        $this->assertSame('bar', DashboardPresenter::widgetKind(['arguments' => ['dimensions' => ['warehouse']]]), 'Без chart_type — автоподбор.');
    }

    public function test_the_thumbnail_shows_number_tiles_above_up_to_two_different_charts(): void
    {
        $layout = DashboardPresenter::thumbLayout($this->version([
            self::widget('auto', []), self::widget('auto', []), self::widget('auto', []), self::widget('auto', []), self::widget('auto', []),
            self::widget('line'), self::widget('line'), self::widget('table'), self::widget('bar'),
        ]));

        $this->assertSame(4, $layout['kpis'], 'Плиток не больше четырёх.');
        $this->assertSame(['line', 'table'], $layout['panels'], 'Диаграмм не больше двух и без повторов, по порядку появления.');
        $this->assertFalse($layout['empty']);

        $this->assertSame(['kpis' => 0, 'panels' => ['bar'], 'empty' => false], DashboardPresenter::thumbLayout($this->version([self::widget('bar')])));
        $this->assertSame(['kpis' => 2, 'panels' => [], 'empty' => false], DashboardPresenter::thumbLayout($this->version([self::widget('auto'), self::widget('kpi')])));
    }

    public function test_a_dashboard_without_widgets_has_an_empty_thumbnail(): void
    {
        $this->assertSame(['kpis' => 0, 'panels' => [], 'empty' => true], DashboardPresenter::thumbLayout($this->version([])));
        $this->assertSame(['kpis' => 0, 'panels' => [], 'empty' => true], DashboardPresenter::thumbLayout(null));
        $this->assertSame('', DashboardPresenter::kindsLabel(null));
    }

    public function test_the_kinds_label_lists_each_word_once_in_order(): void
    {
        $this->assertSame('показатели · график · таблица', DashboardPresenter::kindsLabel($this->version([
            self::widget('kpi'), self::widget('line'), self::widget('bar'), self::widget('doughnut'), self::widget('table'), self::widget('kpi'),
        ])));
        $this->assertSame('график', DashboardPresenter::kindsLabel($this->version([self::widget('bar'), self::widget('hbar')])));
    }

    public function test_only_an_untouched_single_widget_chat_save_counts_as_one(): void
    {
        $widgets = [self::widget('auto', ['category'])];

        $this->assertTrue(DashboardPresenter::isSingleChatSave($this->version($widgets, 1, DashboardPresenter::CHAT_NOTE)));
        $this->assertFalse(DashboardPresenter::isSingleChatSave($this->version($widgets, 2, DashboardPresenter::CHAT_NOTE)), 'После правки это уже обычный дашборд.');
        $this->assertFalse(DashboardPresenter::isSingleChatSave($this->version($widgets, 1, 'Дашборд создан')), 'Созданный вручную — не из чата.');
        $this->assertFalse(DashboardPresenter::isSingleChatSave($this->version([self::widget(), self::widget()], 1, DashboardPresenter::CHAT_NOTE)));
        $this->assertFalse(DashboardPresenter::isSingleChatSave(null));
    }
}
