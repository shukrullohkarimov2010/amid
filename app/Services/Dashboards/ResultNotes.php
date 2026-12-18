<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Support\NumberFormat;

/**
 * Пометки к результату: что читателю нужно знать, прежде чем верить числу.
 *
 * Берутся из самого результата инструмента, ничего не угадывается: урезанная область доступа, сдвинутое окно периода,
 * отставание витрины, неполный последний день. Пометки «устарело» и «неполно» важны для оповещений: значение,
 * посчитанное по неполным данным, нельзя выдавать за достоверное.
 */
final class ResultNotes
{
    /** С какого отставания витрины (в днях) данные считаются устаревшими. */
    public const STALE_AFTER_DAYS = 2;

    /**
     * @param  array<string, mixed>  $data  `data` результата инструмента
     * @return array{notes: list<string>, stale: bool, last_date: string|null, scope_limited: bool}
     */
    public static function describe(array $data): array
    {
        $notes = [];
        $stale = false;
        $scopeLimited = false;

        $categories = is_array($data['category_scope'] ?? null) ? array_values(array_filter($data['category_scope'], 'is_string')) : null;
        $stores = is_array($data['store_scope'] ?? null) ? array_values(array_filter($data['store_scope'], 'is_string')) : null;

        if ($categories !== null || $stores !== null) {
            $scopeLimited = true;
            $parts = [];

            if ($categories !== null) {
                $parts[] = 'категории: '.implode(', ', array_slice($categories, 0, 3)).(count($categories) > 3 ? ' и ещё '.(count($categories) - 3) : '');
            }

            if ($stores !== null) {
                $parts[] = 'магазинов: '.count($stores);
            }

            $notes[] = 'Данные ограничены вашей областью доступа ('.implode('; ', $parts).'): итог посчитан по ним, а не по всей сети.';
        }

        $period = is_array($data['period'] ?? null) ? $data['period'] : [];

        if (($period['shifted'] ?? false) === true) {
            $notes[] = 'Окно периода сдвинуто к последним загруженным данным: '.(is_string($period['label'] ?? null) ? $period['label'] : 'период сдвинут').'.';
            $stale = true;
        }

        $warning = is_string($data['period_warning'] ?? null) ? trim($data['period_warning']) : '';

        if ($warning !== '') {
            $notes[] = $warning;
            $stale = true;
        }

        $lastDate = is_string($data['data_last_available_date'] ?? null) && $data['data_last_available_date'] !== ''
            ? substr($data['data_last_available_date'], 0, 10)
            : null;
        $lag = is_numeric($data['data_lag_days'] ?? null) ? (int) $data['data_lag_days'] : null;

        if ($lastDate !== null && $lag !== null && $lag >= self::STALE_AFTER_DAYS) {
            $notes[] = 'Витрина отстаёт: последние данные за '.NumberFormat::date($lastDate).' ('.$lag.' дн. назад). Значение может не учитывать последние дни.';
            $stale = true;
        }

        $partial = array_values(array_filter((array) ($data['data_partial_days'] ?? []), 'is_string'));
        $periodEnd = is_string($period['end'] ?? null) ? substr($period['end'], 0, 10) : null;

        if ($partial !== [] && $periodEnd !== null && in_array($periodEnd, array_map(static fn (string $day): string => substr($day, 0, 10), $partial), true)) {
            $notes[] = 'Последний день периода ('.NumberFormat::date($periodEnd).') загружен не полностью: значение может быть занижено.';
            $stale = true;
        }

        // Проверки качества данных реестра: «себестоимость не заведена в 11,5 % выручки, маржа завышена», «остаток виртуальный».
        // Без них маржа и наценка читались бы как безоговорочные, хотя чат такие оговорки называет.
        foreach ((array) ($data['data_checks'] ?? []) as $check) {
            if (! is_array($check) || ($check['status'] ?? 'pass') === 'pass') {
                continue;
            }

            $detail = is_string($check['detail'] ?? null) ? trim($check['detail']) : '';

            if ($detail !== '' && ! in_array($detail, $notes, true)) {
                $notes[] = $detail;
            }
        }

        return ['notes' => $notes, 'stale' => $stale, 'last_date' => $lastDate, 'scope_limited' => $scopeLimited];
    }

    /**
     * Строка «Как получено»: что и как посчитано.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $data
     */
    public static function method(array $arguments, array $data, string $whose): string
    {
        $period = is_array($data['period'] ?? null) && is_string($data['period']['start'] ?? null) && is_string($data['period']['end'] ?? null)
            ? NumberFormat::date($data['period']['start']).' — '.NumberFormat::date($data['period']['end'])
            : WidgetSpec::periodLabel($arguments);

        $measures = [];

        foreach ((array) ($data['measures'] ?? []) as $meta) {
            if (is_array($meta) && is_string($meta['label'] ?? null)) {
                $measures[] = mb_strtolower($meta['label']);
            }
        }

        $dimensions = array_map(
            static fn (mixed $dimension): string => is_string($dimension) ? WidgetSpec::byDimension($dimension) : '',
            (array) ($data['dimensions'] ?? []),
        );

        return 'Как получено: сводный запрос к витрине подключённой базы — '.($measures !== [] ? implode(', ', $measures) : 'показатель')
            .($dimensions !== [] ? ' '.implode(', ', array_filter($dimensions)) : '')
            .', период '.$period.($whose !== '' ? '; '.$whose : '').'. Числа считает приложение по данным витрины, не языковая модель.';
    }
}
