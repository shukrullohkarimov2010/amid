<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Models\User;

/**
 * Спецификация запроса из полей формы: показатель, разрез, период, магазин, категория.
 *
 * Форма не принимает произвольный JSON: из простых полей собирается тот же вид, что хранит версия дашборда, и
 * проходит ту же проверку (WidgetSpec). Показатель выбирается только из тех, что открыты роли пользователя.
 * Названия магазина и категории разрешаются по данным при составлении запроса (FilterNames): «магазин 5» становится
 * записью витрины, а несуществующее или неоднозначное название отклоняется сразу, с подсказкой. Инструмент сверяет
 * отбор ещё раз при каждом расчёте.
 */
final class QuerySpecBuilder
{
    public function __construct(
        private readonly WidgetSpec $specs,
        private readonly MeasureCatalog $catalog,
        private readonly FilterNames $names,
    ) {}

    /**
     * @param  array<string, mixed>  $input  measures[] ("таблица:показатель"), dimension, period, store, category, limit, order_direction, title, chart_type
     * @return array{title: string, tool: string, arguments: array<string, mixed>, chart_type: string}
     *
     * @throws \InvalidArgumentException
     */
    public function build(array $input, User $user): array
    {
        if (! $this->catalog->canQuery($user)) {
            throw new \InvalidArgumentException('Ваша роль не открывает аналитику продаж, поэтому составить такой запрос нельзя.');
        }

        $rawMeasures = $input['measures'] ?? (isset($input['measure']) ? [$input['measure']] : []);

        if (! is_array($rawMeasures) || $rawMeasures === []) {
            throw new \InvalidArgumentException('Выберите показатель.');
        }

        $table = null;
        $measures = [];

        foreach ($rawMeasures as $value) {
            [$measureTable, $measure] = $this->catalog->parse($value);

            if ($table !== null && $table !== $measureTable) {
                throw new \InvalidArgumentException('Показатели одного виджета должны быть из одной таблицы: продаж или остатков.');
            }

            $table = $measureTable;
            $measures[] = $measure;
        }

        $arguments = ['table' => $table, 'measures' => array_values(array_unique($measures)), 'dimensions' => []];

        $dimension = $input['dimension'] ?? null;

        if (is_string($dimension) && $dimension !== '') {
            $arguments['dimensions'] = [$dimension];
        }

        $filters = [];

        foreach (['store' => 'warehouse', 'category' => 'category'] as $field => $column) {
            $value = $input[$field] ?? null;

            if (is_string($value) && trim($value) !== '') {
                // Название приводится к записи данных сразу: «магазин 5» → «Магазин Амид- 5 (19 мкр.)», а несуществующее
                // и неоднозначное отклоняются здесь, а не при первом расчёте.
                $resolved = $field === 'store' ? $this->names->store($value) : $this->names->category($value);
                $filters[] = ['column' => $column, 'operator' => 'eq', 'value' => $resolved];
            }
        }

        if ($filters !== []) {
            $arguments['filters'] = $filters;
        }

        $period = $input['period'] ?? null;

        if (is_string($period) && $period !== '' && $this->catalog->hasDates((string) $table)) {
            $arguments['period'] = $period;
        }

        if (isset($input['limit']) && $input['limit'] !== '') {
            $arguments['limit'] = $input['limit'];
        }

        if ($arguments['dimensions'] !== []) {
            $arguments['order_by'] = $arguments['measures'][0];
            $arguments['order_direction'] = ($input['order_direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        }

        return $this->specs->normalize([
            'title' => $input['title'] ?? '',
            'tool' => WidgetSpec::TOOL,
            'arguments' => $arguments,
            'chart_type' => $input['chart_type'] ?? WidgetSpec::CHART_AUTO,
        ]);
    }
}
