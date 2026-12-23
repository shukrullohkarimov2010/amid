<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Support\NumberFormat;
use Carbon\CarbonImmutable;

final readonly class ForecastReport
{
    /**
     * @param  array<string,mixed>  $data
     */
    private function __construct(public string $text, public array $data) {}

    /**
     * @param  array{last:?string,last_complete:bool}  $window
     */
    public static function build(SqlRun $run, array $window, string $language): self
    {
        $forecast = $run->plan->forecast;
        $period = $run->plan->period;
        $result = $run->result;
        $through = $period['end'];
        $complete = $through < now()->companyTime()->toDateString() && $window['last'] !== null
            && ($through < $window['last'] || ($through === $window['last'] && $window['last_complete']));
        $history = self::range($period['start'], $through, $language);
        $target = self::range($forecast->start, $forecast->end, $language);
        $data = $forecast->toArray() + ['method' => 'weekday_mean', 'max_wape_pct' => (float) config('sqlchat.forecast_max_wape')];

        if ($result->isEmpty()) {
            return new self("За {$history} нет подходящих записей. Для прогноза на {$target} нужна история продаж.", $data);
        }
        if ($result->truncated || count($result->rows) >= $run->validated->limit) {
            return new self('Результат достиг лимита строк. Уточните товар, категорию или магазин, чтобы получить полные итоги и прогноз.', $data);
        }

        $series = $forecast->evaluate($result, $period, $complete);
        $data['series'] = $series;
        $lines = [];
        // Несколько категорий одной группы — одна подпись, а не два десятка повторов слова «категория».
        $named = [];
        foreach ($run->plan->filters as $filter) {
            $dimension = match ($filter['column']) {
                'store', 'store_number' => 'магазин',
                'sku' => 'артикул',
                'category' => 'категория',
                'product_name' => 'товар',
                'unit' => 'единица',
            };
            $named[($filter['op'] === '!=' ? 'кроме ' : '').$dimension][] = $filter['value'];
        }
        $filters = [];
        foreach ($named as $dimension => $values) {
            $filters[] = $dimension.' '.implode(', ', array_slice($values, 0, 4)).(count($values) > 4 ? ' и ещё '.(count($values) - 4) : '');
        }
        $title = $forecast->title().($filters === [] ? '' : ' · '.implode(', ', $filters));
        $lines[] = '**'.$title.'**';
        $checked = false;
        $estimated = false;
        foreach (array_slice($series, 0, 12) as $item) {
            $unit = $item['unit'];
            $precision = match ($unit) {
                'кг' => 3, 'сомони' => 2, default => 0,
            };
            $name = $item['name'] === '' ? '' : $item['name']."\n\n";
            $label = $complete && $item['days'] === (int) CarbonImmutable::parse($period['start'])->diffInDays($through) + 1
                ? 'Факт' : 'По доступным данным';
            $actual = $item['actual'] === null ? 'единица неизвестна' : NumberFormat::number($item['actual'], $precision, $language).' '.$unit;
            $lines[] = "{$name}{$label} за {$history} — **{$actual}**.";
            if ($item['value'] !== null) {
                $estimated = true;
                $value = NumberFormat::number($item['value'], $unit === 'кг' ? 1 : 0, $language);
                $lines[] = "Прогноз на {$target} — **около {$value} {$unit}**.";
                if (count($item['months']) > 1 && count($series) === 1) {
                    $months = [];
                    foreach ($item['months'] as $month => $total) {
                        $first = CarbonImmutable::parse($month.'-01');
                        $label = self::range(max($forecast->start, $first->toDateString()), min($forecast->end, $first->endOfMonth()->toDateString()), $language);
                        $months[] = '- '.$label.' — около '.NumberFormat::number($total, $unit === 'кг' ? 1 : 0, $language).' '.$unit;
                    }
                    $lines[] = implode("\n", $months);
                }
            } else {
                $lines[] = "Прогноз на {$target} не рассчитан. ".$item['reason'];
            }
            if ($item['error_pct'] !== null) {
                $checked = true;
                $error = NumberFormat::number($item['error_pct'], 2, $language);
                $lines[] = "Ошибка за последние {$item['validation_days']} дн. истории — {$error} %.";
            }
        }
        if (count($series) > 12) {
            $lines[] = 'Показаны первые 12 групп из '.count($series).'. Уточните отбор для остальных.';
        }
        if ($checked) {
            $lines[] = 'Для проверки я исключил последние дни из расчёта и сравнил оценку с фактом. Сумму абсолютных ошибок разделил на фактический итог за эти дни. Порог — '.$data['max_wape_pct'].' %.';
        }
        if ($estimated && $forecast->start <= now()->companyTime()->toDateString()) {
            $lines[] = 'Часть прогнозного периода уже прошла, но данные за неё ещё не загружены: для этих дней это тоже оценка, а не факт.';
        }
        if ($estimated) {
            $lines[] = 'Для прогноза я взял среднее за каждый день недели по всей указанной истории и сложил значения по календарю будущего периода. Праздники, сезонность, акции и изменения цен отдельно не учтены. Будущая ошибка может быть выше.';
        }

        return new self(implode("\n\n", $lines), $data);
    }

    private static function range(string $start, string $end, string $language): string
    {
        $date = CarbonImmutable::parse($start)->locale($language);
        if ($date->day === 1 && $date->endOfMonth()->toDateString() === $end) {
            return $date->isoFormat('MMMM YYYY');
        }

        return SqlValueFormat::rangeText($start, $end, $language);
    }
}
