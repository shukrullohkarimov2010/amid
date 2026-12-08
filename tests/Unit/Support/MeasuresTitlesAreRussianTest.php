<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Measures;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Прогон 03.10.2026: в легенде графиков разбора изменения стояли «current», «baseline»
 * и «contribution_percent», в панели времени сборки заказов — «average_hours».
 * Подпись, которую читает человек, на латинице с подчёркиванием — утечка внутренностей.
 */
final class MeasuresTitlesAreRussianTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function fieldsShownInCharts(): array
    {
        return array_map(
            static fn (string $field): array => [$field],
            array_combine(
                ['current', 'baseline', 'contribution_percent', 'average_hours', 'median_hours', 'p90_hours', 'lift'],
                ['current', 'baseline', 'contribution_percent', 'average_hours', 'median_hours', 'p90_hours', 'lift'],
            ),
        );
    }

    #[DataProvider('fieldsShownInCharts')]
    public function test_a_field_shown_in_a_chart_has_a_russian_title(string $field): void
    {
        $title = Measures::title($field);

        $this->assertNotSame($field, $title, "У поля {$field} нет подписи.");
        $this->assertMatchesRegularExpression('/\p{Cyrillic}/u', $title);
        $this->assertDoesNotMatchRegularExpression('/[a-z]+_[a-z_]+/', $title);
    }

    /**
     * Живая проверка 17.11.2026: карточка динамики выручки подписывалась «Изменение недобора, %».
     * Процент изменения общий для динамики и эффекта советов, поэтому слова про недобор в его подписи нет.
     */
    public function test_the_change_percent_title_does_not_mention_shortfall(): void
    {
        $this->assertSame('Изменение, %', Measures::title('change_percent'));
    }

    /**
     * Заголовок столбца шага ряда не латиницей: в таблице сравнения месяцев стояло «month».
     */
    public function test_the_time_step_columns_have_russian_titles(): void
    {
        $this->assertSame('Месяц', Measures::title('month'));
        $this->assertSame('Неделя', Measures::title('week'));
        $this->assertSame('День', Measures::title('day'));
        $this->assertSame('Квартал', Measures::title('quarter'));
    }

    /**
     * Живая проверка 03.12.2026: таблица продаж по дням называла колонку дат «Дата остатков».
     * Колонка period в рядах динамики — дата продаж, остатки тут ни при чём.
     */
    public function test_the_period_column_is_titled_plain_date(): void
    {
        $this->assertSame('Дата', Measures::title('period'));
    }
}
