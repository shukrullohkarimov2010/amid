<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Tools\ToolRegistry;
use App\Support\Measures;

/**
 * Какие показатели можно выбрать в формах дашбордов, правил и отчётов.
 *
 * Список строится по схеме витрины и по правам пользователя: инструмент сводных запросов должен быть ему открыт
 * (роль с «Аналитикой продаж»). Закрыт — выбирать нечего, и форма так и говорит. Ограничения по категориям
 * и магазинам форма не показывает: их ставит сам инструмент при каждом расчёте.
 */
final class MeasureCatalog
{
    /**
     * Таблицы, по которым формы предлагают показатели, и их названия.
     *
     * @var array<string, string>
     */
    public const TABLES = [
        AnalyticsSchema::TABLE_SALES => 'Продажи',
        AnalyticsSchema::TABLE_STOCK => 'Остатки',
    ];

    /**
     * Разрезы, которые формы предлагают, — только те, что есть у таблицы.
     *
     * @var list<string>
     */
    private const DIMENSIONS = ['category', 'warehouse', 'product_name', 'day', 'week', 'month'];

    public function __construct(
        private readonly AnalyticsSchema $schema,
        private readonly ToolRegistry $tools,
    ) {}

    /**
     * Открыт ли пользователю сводный запрос.
     */
    public function canQuery(?User $user): bool
    {
        $tool = $this->tools->get(WidgetSpec::TOOL);

        return $user !== null && $tool !== null && $tool->authorized($user);
    }

    /**
     * Показатели по таблицам: [таблица => [название таблицы, [ключ => название показателя]]].
     *
     * @return array<string, array{label: string, measures: array<string, string>}>
     */
    public function measuresFor(?User $user): array
    {
        if (! $this->canQuery($user)) {
            return [];
        }

        $catalog = [];

        foreach (self::TABLES as $table => $label) {
            $measures = [];

            foreach ($this->schema->measures($table) as $key => $definition) {
                $measures[$key] = (string) ($definition['label'] ?? (Measures::TITLES[$key] ?? $key));
            }

            $catalog[$table] = ['label' => $label, 'measures' => $measures];
        }

        return $catalog;
    }

    /**
     * Разрезы таблицы для формы: [ключ => подпись].
     *
     * @return array<string, string>
     */
    public function dimensionsFor(string $table): array
    {
        $result = [];

        foreach (self::DIMENSIONS as $dimension) {
            if ($this->schema->hasTable($table) && $this->schema->hasDimension($table, $dimension)) {
                $result[$dimension] = Measures::TITLES[$dimension] ?? $dimension;
            }
        }

        return $result;
    }

    /**
     * Есть ли у таблицы даты: у среза остатков периода нет, и задавать его нельзя.
     */
    public function hasDates(string $table): bool
    {
        return $this->schema->hasTable($table) && $this->schema->dateColumn($table) !== null;
    }

    /**
     * Разобрать значение выпадающего списка «таблица:показатель».
     *
     * @return array{0: string, 1: string}
     *
     * @throws \InvalidArgumentException
     */
    public function parse(mixed $value): array
    {
        if (! is_string($value) || substr_count($value, ':') !== 1) {
            throw new \InvalidArgumentException('Выберите показатель.');
        }

        [$table, $measure] = explode(':', $value);

        if (! array_key_exists($table, self::TABLES) || ! $this->schema->hasMeasure($table, $measure)) {
            throw new \InvalidArgumentException('Такого показателя нет.');
        }

        return [$table, $measure];
    }
}
