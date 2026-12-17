<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\ToolCall;

/**
 * Условия вопроса, которых нет в выполненных вызовах инструментов.
 *
 * Живой диалог: «Сколько товаров в номенклатуре?» — «А сколько из них неактивных?».
 * У модели нет фильтра по активности, она вызвала меру sku_count без него и заявила «данных нет»,
 * после чего приложение подставило вывод инструмента: «Итог по показателю «Количество артикулов»:
 * 1 505 шт.» — общее число вместо ответа на вопрос с условием (верный ответ — 0).
 *
 * Подставлять итог инструмента можно, только когда он отвечает на заданный вопрос. Здесь проверяется
 * необходимое условие: каждое условие вопроса из известных семейств нашло отражение в аргументах вызовов.
 * Периоды и даты не проверяются — их разбирает PeriodResolver.
 *
 * Ошибка в сторону пропуска дешевле ложного отказа: сомнение трактуется как «условие применено».
 * Единственное исключение — «неактивные» и родственные формулировки: фильтра по активности без явного
 * is_active в аргументах быть не может.
 */
final class UnappliedConditionGuard
{
    /** Начало любого честного отказа этого класса: по нему текст узнаётся дальше по конвейеру. */
    public const REFUSAL_PREFIX = 'Не получилось применить услови';

    private const LABEL_INACTIVE = 'неактивные';

    private const LABEL_ACTIVE = 'активные';

    /**
     * Формулировки, означающие «выключено / выведено из оборота».
     *
     * Ищутся первыми: «неактивных» содержит «активных», и без этого порядка один признак
     * считался бы двумя противоположными условиями.
     */
    private const INACTIVE_PATTERN = '/(?<![\p{L}])(?:не\s*активн\p{L}*'
        .'|(?<!не )выведен\p{L}*'
        .'|в\s+архив\p{L}*'
        .'|архивн\p{L}*'
        .'|снят\p{L}*\s+с\s+(?:продаж|производств)\p{L}*)/u';

    /** Падежные формы прилагательного; «активность» и «активация» сюда не попадают. */
    private const ACTIVE_PATTERN = '/(?<![\p{L}])активн(?:ы[йехм]|ыми|ая|ое|ого|ому|ой|ую|ом)(?![\p{L}])/u';

    /**
     * Единицы времени и месяцы после числа: «больше 30 дней» — это период, а не порог значения.
     */
    private const NOT_A_VALUE = '(?!\d)(?!\s*(?:дн|недел|месяц|лет|год|час|мин|квартал|сут|раз'
        .'|январ|феврал|март|апрел|ма[яй]|июн|июл|август|сентябр|октябр|ноябр|декабр))';

    private const NUMBER = '(?>\d+(?:[ \x{00A0}]\d{3})*(?:[.,]\d+)?)';

    /** Единицы, которые стоят рядом с порогом и входят в его название. */
    private const UNIT = '(?:\s*(?:тыс\p{L}*|млн|млрд|руб\p{L}*|₽|%|шт\p{L}*|единиц\p{L}*))?';

    /**
     * Ключи аргументов и колонок, которыми задаётся фильтр по активности.
     *
     * @var list<string>
     */
    private const ACTIVITY_KEYS = [
        'is_active', 'active', 'status', 'is_archived', 'archived', 'is_deleted', 'deleted', 'deletion_mark',
    ];

    /**
     * Операторы сравнения, задающие числовую границу.
     *
     * @var list<string>
     */
    private const RANGE_OPERATORS = ['gt', 'gte', 'lt', 'lte', 'between', '>', '>=', '<', '<='];

    /**
     * Ключи аргументов инструментов, которыми задаётся числовая граница.
     *
     * @var list<string>
     */
    private const RANGE_KEYS = [
        'min_value', 'max_value', 'at_least', 'at_most', 'above_average', 'materiality', 'threshold', 'thresholds',
    ];

    /**
     * Условия вопроса, не отражённые в аргументах вызовов.
     *
     * Вызовы, завершившиеся ошибкой, не учитываются: итог из них не берётся, и фильтр,
     * который не отработал, ничего не применил.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return list<string> человекочитаемые названия условий
     */
    public function unapplied(string $query, array $toolCalls): array
    {
        $normalized = mb_strtolower($query);
        $arguments = [];

        foreach ($toolCalls as $call) {
            if (is_array($call->result) && ($call->result['success'] ?? null) === false) {
                continue;
            }

            $arguments[] = $call->arguments;
        }

        $missing = [];

        $activity = $this->activityCondition($normalized);

        if ($activity !== null && ! $this->anyArguments($arguments, $this->hasActivityFilter(...))) {
            $missing[] = $activity;
        }

        $thresholds = $this->thresholdConditions($normalized);

        if ($thresholds !== [] && ! $this->anyArguments($arguments, $this->hasRangeFilter(...))) {
            array_push($missing, ...$thresholds);
        }

        return $missing;
    }

    /**
     * Честный ответ вместо итога, который отвечает на другой вопрос.
     *
     * @param  list<string>  $conditions  названия из unapplied()
     */
    public function refusal(array $conditions): string
    {
        $quoted = array_map(static fn (string $condition): string => '«'.$condition.'»', $conditions);

        $isActivity = $conditions !== []
            && array_diff($conditions, [self::LABEL_INACTIVE, self::LABEL_ACTIVE]) === [];

        $subject = count($quoted) === 1
            ? 'условие '.$quoted[0]
            : 'условия '.implode(' и ', array_slice($quoted, 0, 2));

        $consequence = $isActivity
            ? 'по этому признаку я не смогу отфильтровать данные'
            : 'я не смогу применить '.(count($quoted) === 1 ? 'его' : 'их').' к данным';

        $example = match ($conditions[0] ?? '') {
            self::LABEL_INACTIVE => 'Сколько неактивных товаров в номенклатуре?',
            self::LABEL_ACTIVE => 'Сколько активных товаров в номенклатуре?',
            default => 'Какие товары с остатком больше 50?',
        };

        return sprintf(
            'Не получилось применить %s: %s, поэтому точный ответ дать не могу. '
                .'Попробуйте переформулировать, например: «%s»',
            $subject,
            $consequence,
            $example,
        );
    }

    /**
     * Является ли текст отказом, который написал этот класс.
     */
    public function isRefusal(string $content): bool
    {
        return str_starts_with(trim($content), self::REFUSAL_PREFIX)
            || str_starts_with(trim($content), 'Не получилось применить все условия');
    }

    /**
     * Название условия активности из вопроса или null, если вопрос о нём не спрашивает.
     */
    private function activityCondition(string $query): ?string
    {
        if (preg_match(self::INACTIVE_PATTERN, $query) === 1) {
            return self::LABEL_INACTIVE;
        }

        return preg_match(self::ACTIVE_PATTERN, $query) === 1 ? self::LABEL_ACTIVE : null;
    }

    /**
     * Числовые границы из вопроса: «дороже 1000», «больше 50 штук», «от 5 до 10».
     *
     * @return list<string>
     */
    private function thresholdConditions(string $query): array
    {
        $number = self::NUMBER;
        $tail = self::NOT_A_VALUE;
        $unit = self::UNIT;

        $patterns = [
            '/(?<![\p{L}])(?:не\s+(?:менее|более|больше|меньше)|дороже|дешевле|больше|меньше|свыше|менее|более|выше|ниже'
                .'|превыша\p{L}*|превышающ\p{L}*)\s+(?:чем\s+)?(?:на\s+)?'.$number.$tail.$unit.'/u',
            '/(?<![\p{L}])от\s+'.$number.'\s+до\s+'.$number.$tail.$unit.'/u',
        ];

        $found = [];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $query, $matches) === false) {
                continue;
            }

            foreach ($matches[0] as $match) {
                $found[] = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $match));
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  list<array<array-key, mixed>>  $arguments
     * @param  callable(array<array-key, mixed>): bool  $check
     */
    private function anyArguments(array $arguments, callable $check): bool
    {
        foreach ($arguments as $item) {
            if ($check($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Есть ли в аргументах отбор по признаку активности — как ключ или как название колонки фильтра.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    private function hasActivityFilter(array $arguments): bool
    {
        foreach ($arguments as $key => $value) {
            if (is_string($key) && in_array(mb_strtolower($key), self::ACTIVITY_KEYS, true)) {
                return true;
            }

            if (is_string($value) && in_array(mb_strtolower(trim($value)), self::ACTIVITY_KEYS, true)) {
                return true;
            }

            if (is_array($value) && $this->hasActivityFilter($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Есть ли в аргументах числовая граница: оператор сравнения в фильтре либо параметр порога у инструмента.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    private function hasRangeFilter(array $arguments): bool
    {
        foreach ($arguments as $key => $value) {
            $name = is_string($key) ? mb_strtolower($key) : '';

            if (in_array($name, ['operator', 'op'], true)
                && is_string($value)
                && in_array(mb_strtolower(trim($value)), self::RANGE_OPERATORS, true)) {
                return true;
            }

            if ($name !== '' && (in_array($name, self::RANGE_KEYS, true)
                || preg_match('/^(?:min|max)_|(?:threshold|_from|_to)$/', $name) === 1)) {
                return true;
            }

            if (is_array($value) && $this->hasRangeFilter($value)) {
                return true;
            }
        }

        return false;
    }
}
