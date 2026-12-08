<?php

declare(strict_types=1);

namespace App\Services\Recommendations;

use App\Services\Analytics\Metrics;

/**
 * Замер эффекта, сказанный словами.
 *
 * Текст собирает приложение по посчитанным числам, а не модель по своему
 * пересказу: здесь каждая фраза — про конкретную пару товар — магазин и
 * про две суммы, и достаточно одной перепутанной, чтобы «недобор сократился»
 * превратилось в «вырос».
 *
 * Оговорка про причину стоит в каждом выводе и не убирается. Замер честно
 * показывает изменение — и ровно настолько же честно молчит о том, чем
 * это изменение вызвано.
 */
final class EffectReport
{
    public const CAUSALITY_CAVEAT = 'Это изменение, а не доказанная причина: недобор мог сократиться '
        .'и сам по себе — сезон, цена соседа, ремонт дороги. Витрина такое не различает.';

    /** Сколько рекомендаций попадает в дописанный к ответу блок. */
    private const BLOCK_LIMIT = 5;

    /**
     * Блок для ответа агента.
     *
     * @param  list<array<string, mixed>>  $measured
     */
    public function block(array $measured): ?string
    {
        $ripe = array_values(array_filter(
            $measured,
            static fn (array $row): bool => ($row['measured'] ?? false) === true,
        ));

        if ($ripe === []) {
            return null;
        }

        $lines = [];

        foreach (array_slice($ripe, 0, self::BLOCK_LIMIT) as $index => $row) {
            $lines[] = sprintf('%d. %s', $index + 1, $this->line($row));
        }

        return "\n\n*Что стало с прошлыми рекомендациями:*\n"
            .implode("\n", $lines)
            ."\n".self::CAUSALITY_CAVEAT;
    }

    /**
     * Одна строка замера: что советовали, что стало.
     *
     * @param  array<string, mixed>  $row
     */
    public function line(array $row): string
    {
        $head = sprintf(
            '%s · %s — %s назад: %s (%s).',
            $row['product_name'] ?? '—',
            $row['warehouse'] ?? '—',
            $this->days((int) ($row['days_since'] ?? 0)),
            $row['action'] ?? 'без действия',
            $row['cause'] ?? 'причина не названа',
        );

        if (($row['measured'] ?? false) !== true) {
            return $head.' '.ucfirst((string) ($row['verdict'] ?? 'замер невозможен')).'.';
        }

        $before = $row['before']['shortfall'] ?? null;
        $after = $row['after']['shortfall'] ?? null;

        if (! is_numeric($before) || ! is_numeric($after)) {
            return $head.' '.ucfirst((string) ($row['verdict'] ?? 'замер невозможен')).'.';
        }

        return sprintf(
            '%s %s Итог: %s.',
            $head,
            $this->movement((float) $before, (float) $after, $row),
            $row['verdict'] ?? 'без заметных изменений',
        );
    }

    /**
     * Движение недобора одной фразой.
     *
     * Четыре случая написаны по отдельности, потому что общий шаблон
     * «Недобор X → Y» на них ломается: недобора могло не быть ни до, ни
     * после, и подстановка в него даёт «Недобор нет → 21 036 ₽» — фразу,
     * которую читатель разбирает дольше, чем таблицу.
     *
     * @param  array<string, mixed>  $row
     */
    private function movement(float $before, float $after, array $row): string
    {
        $window = $this->days((int) ($row['window_days'] ?? 0));

        if ($before <= 0.0 && $after <= 0.0) {
            return sprintf('Недобора не было ни до совета, ни после: за %s продажи держались не ниже ожидания.', $window);
        }

        if ($after <= 0.0) {
            return sprintf(
                'Недобор %s → нет%s за %s.',
                $this->money($before),
                $this->above($row['after'] ?? []),
                $window,
            );
        }

        if ($before <= 0.0) {
            return sprintf(
                'Недобора до совета не было%s, стало %s за %s.',
                $this->above($row['before'] ?? []),
                $this->money($after),
                $window,
            );
        }

        // Проценты называются только когда обе стороны положительны: рост
        // с нуля и падение в ноль в процентах бессмысленны.
        return sprintf(
            'Недобор %s → %s%s за %s.',
            $this->money($before),
            $this->money($after),
            $this->percent($row['change_percent'] ?? null),
            $window,
        );
    }

    /**
     * Насколько продажи перекрыли ожидание.
     *
     * Нулевой недобор без этой величины — просто отсутствие числа;
     * с ней видно, насколько именно пара ожидание перекрыла.
     *
     * @param  array<string, mixed>  $window
     */
    private function above(array $window): string
    {
        $above = $window['above_expectation'] ?? null;

        return is_numeric($above) && (float) $above > 0.0
            ? sprintf(' (продажи выше ожидания на %s)', $this->money((float) $above))
            : '';
    }

    /**
     * Итог замера одной фразой — для выдачи инструмента.
     *
     * @param  list<array<string, mixed>>  $measured
     */
    public function conclusion(array $measured): string
    {
        $ripe = array_values(array_filter(
            $measured,
            static fn (array $row): bool => ($row['measured'] ?? false) === true,
        ));

        if ($ripe === []) {
            return 'Рекомендации есть, но мерить их рано: в витрине после них прошло слишком мало дней. '
                .'Замер сравнивает одинаковые по длине окна до и после совета, и короткое окно показал бы '
                .'разницу выходных, а не результат.';
        }

        $improved = $this->countOf($ripe, ['недобор сократился', 'недобор закрылся']);
        $worsened = $this->countOf($ripe, ['недобор вырос', 'недобор появился']);
        $flat = count($ripe) - $improved - $worsened;

        $recovered = 0.0;

        foreach ($ripe as $row) {
            if (is_numeric($row['change'] ?? null) && (float) $row['change'] < 0.0) {
                $recovered += abs((float) $row['change']);
            }
        }

        return sprintf(
            'Померено рекомендаций: %d. Недобор сократился по %d, вырос или появился по %d, '
            .'остался прежним по %d. '
            .'Суммарно недобор по улучшившимся парам уменьшился на %s. %s',
            count($ripe),
            $improved,
            $worsened,
            $flat,
            $this->money($recovered),
            self::CAUSALITY_CAVEAT,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $verdicts
     */
    private function countOf(array $rows, array $verdicts): int
    {
        return count(array_filter(
            $rows,
            static fn (array $row): bool => in_array($row['verdict'] ?? '', $verdicts, true),
        ));
    }

    private function percent(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '';
        }

        // Знак ставится явно: «−88%» и «88%» читаются противоположно,
        // а минус из number_format теряется при округлении до нуля.
        return sprintf(' (%s%s%%)', (float) $value > 0 ? '+' : '−', $this->number(abs((float) $value)));
    }

    /**
     * Дни по-русски.
     *
     * «21 день», «22 дня», «25 дней» — без этого в ответе появляется
     * «21 дней», и весь блок начинает читаться как машинный вывод.
     */
    private function days(int $days): string
    {
        $tail = $days % 100;
        $last = $days % 10;

        $word = match (true) {
            $tail >= 11 && $tail <= 14 => 'дней',
            $last === 1 => 'день',
            $last >= 2 && $last <= 4 => 'дня',
            default => 'дней',
        };

        return $days.' '.$word;
    }

    private function money(float $value): string
    {
        return $this->number(Metrics::round($value, 2)).' ₽';
    }

    /** Разряды и запятая — тот же вид, что и в остальном ответе. */
    private function number(float $value): string
    {
        $decimals = $value == floor($value) ? 0 : 2;

        return number_format($value, $decimals, ',', "\u{00A0}");
    }
}
