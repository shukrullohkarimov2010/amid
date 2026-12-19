<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * Что в плане привязано к прежнему предмету и должно уйти или поехать вместе с ним, когда реплика называет другой.
 *
 * Участники рейтинга (`within_top`) — выборка, составленная при прежнем предмете: «топ 5 товаров категории Горошек»
 * как ограничитель числа строк, «участники рейтинга магазинов» как «они». Реплика «а майонез?» меняет предмет, а
 * выборка оставалась прежней, и новый отбор пересекался с чужими участниками — ответ «данных нет» при том, что товар
 * в данных есть. Период, магазины и показатель при смене предмета остаются: их реплика не трогала.
 *
 * Правило одно для всех путей продолжения (по кадру диалога и по тексту прошлого вопроса):
 * - предмет не изменился — участники остаются;
 * - выборка лишь повторяет прежний отбор по предмету (ограничитель числа строк) — она переписывается под новый отбор;
 * - выборка составлена без этого предмета (рейтинг, «они») — к новому предмету она не относится и снимается;
 * - отбор по другому полю (магазин) — то же правило, но выборка без отбора по этому полю остаётся.
 */
final class SubjectSwitch
{
    /** Колонки отбора, которыми задаётся предмет вопроса: товар или категория. */
    public const SUBJECT_COLUMNS = ['product_name', 'category', 'sku'];

    /**
     * Аргументы плана после реплики, в которых участники рейтинга согласованы с новым предметом.
     *
     * @param  array<string, mixed>  $before  аргументы прошлого плана
     * @param  array<string, mixed>  $after  аргументы с применённой репликой (отбор уже заменён)
     * @return array<string, mixed>
     */
    public static function rebind(array $before, array $after): array
    {
        $within = $before['within_top'] ?? null;

        // Участники названы самой репликой («а они в октябре?») — к ним предмет реплики не относится.
        if (! is_array($within) || ($after['within_top'] ?? null) !== $within) {
            return $after;
        }

        $withinFilters = self::filtersOf($within);
        $subjectBefore = self::subjectOf((array) ($before['filters'] ?? []));
        $subjectAfter = self::subjectOf((array) ($after['filters'] ?? []));

        if (! self::same($subjectBefore, $subjectAfter)) {
            $boundSubject = self::subjectOf($withinFilters);

            if ($boundSubject === [] || ! self::same($boundSubject, $subjectBefore)) {
                unset($after['within_top']);

                return $after;
            }

            $withinFilters = [...self::withoutSubject($withinFilters), ...$subjectAfter];
        }

        foreach (self::otherColumns((array) ($before['filters'] ?? []), (array) ($after['filters'] ?? [])) as $column) {
            $ownBefore = self::onColumn((array) ($before['filters'] ?? []), $column);
            $ownAfter = self::onColumn((array) ($after['filters'] ?? []), $column);

            if (self::same($ownBefore, $ownAfter)) {
                continue;
            }

            $bound = self::onColumn($withinFilters, $column);

            if ($bound === []) {
                continue;
            }

            if (! self::same($bound, $ownBefore)) {
                unset($after['within_top']);

                return $after;
            }

            $withinFilters = [...array_values(array_filter($withinFilters, static fn (array $filter): bool => ($filter['column'] ?? null) !== $column)), ...$ownAfter];
        }

        $within['filters'] = array_values($withinFilters);

        if ($within['filters'] === []) {
            unset($within['filters']);
        }

        $after['within_top'] = $within;

        return $after;
    }

    /**
     * @param  array<string, mixed>  $within
     * @return list<array<string, mixed>>
     */
    private static function filtersOf(array $within): array
    {
        return array_values(array_filter((array) ($within['filters'] ?? []), 'is_array'));
    }

    /**
     * @param  list<mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private static function subjectOf(array $filters): array
    {
        return array_values(array_filter($filters, static fn (mixed $filter): bool => is_array($filter) && in_array($filter['column'] ?? null, self::SUBJECT_COLUMNS, true)));
    }

    /**
     * @param  list<array<string, mixed>>  $filters
     * @return list<array<string, mixed>>
     */
    private static function withoutSubject(array $filters): array
    {
        return array_values(array_filter($filters, static fn (array $filter): bool => ! in_array($filter['column'] ?? null, self::SUBJECT_COLUMNS, true)));
    }

    /**
     * @param  list<mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private static function onColumn(array $filters, string $column): array
    {
        return array_values(array_filter($filters, static fn (mixed $filter): bool => is_array($filter) && ($filter['column'] ?? null) === $column));
    }

    /**
     * Колонки отбора, кроме предмета, названные до или после реплики.
     *
     * @param  list<mixed>  $before
     * @param  list<mixed>  $after
     * @return list<string>
     */
    private static function otherColumns(array $before, array $after): array
    {
        $columns = [];

        foreach ([...$before, ...$after] as $filter) {
            if (is_array($filter) && is_string($filter['column'] ?? null) && ! in_array($filter['column'], self::SUBJECT_COLUMNS, true)) {
                $columns[$filter['column']] = true;
            }
        }

        return array_keys($columns);
    }

    /**
     * @param  list<array<string, mixed>>  $a
     * @param  list<array<string, mixed>>  $b
     */
    private static function same(array $a, array $b): bool
    {
        $normalise = static function (array $filters): array {
            $result = array_map(static function (array $filter): string {
                $value = $filter['value'] ?? null;

                if (is_array($value)) {
                    $value = array_map('strval', $value);
                    sort($value);
                }

                return json_encode([$filter['column'] ?? null, $filter['operator'] ?? 'eq', $value], JSON_UNESCAPED_UNICODE) ?: '';
            }, $filters);
            sort($result);

            return $result;
        };

        return $normalise($a) === $normalise($b);
    }
}
