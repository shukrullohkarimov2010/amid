<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Support\NumberFormat;

/**
 * Зонд оговорки о себестоимости: второй запрос кода по тем же отборам и периоду.
 *
 * По умолчанию маржа считается по строкам с известной себестоимостью; по просьбе «как в учёте» — по всем строкам, и тогда там,
 * где себестоимость не заведена, маржа строки равна выручке и итог завышен. Код сам считает, какую долю выручки отбора это
 * затрагивает и чему равна маржа вторым способом, и ставит эти числа первой оговоркой. Модель оговорку не пишет.
 */
final class CostProbe
{
    /** Колонки представления продаж, из-за которых нужна оговорка. */
    private const COLUMNS = ['margin', 'cost', 'margin_known', 'revenue_with_cost'];

    /** Колонки «как в учёте»: с ними показанная маржа завышена. */
    private const BOOK_COLUMNS = ['margin', 'cost'];

    /** Начало постоянной оговорки каталога: при успешном зонде её заменяет оговорка с числами. */
    public const STATIC_CAVEAT = 'Себестоимость заведена не во всех строках продаж';

    /** Постоянная оговорка каталога о марже по известной себестоимости: при зонде её тоже заменяют числа. */
    public const STATIC_KNOWN_CAVEAT = 'Маржа посчитана только по строкам продаж с известной себестоимостью';

    public function __construct(
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    public static function applies(ValidatedSql $validated): bool
    {
        return in_array('sales', $validated->views, true) && array_intersect(self::COLUMNS, $validated->columns['sales'] ?? []) !== [];
    }

    /**
     * Оговорка с числами; пустой список — зонд не удался или не нужен (остаётся оговорка каталога).
     *
     * @return list<string>
     */
    public function probe(SqlPlan $plan, ValidatedSql $validated, ?AccessScope $scope, string $language): array
    {
        if (! self::applies($validated)) {
            return [];
        }

        $where = $this->where($plan);

        if ($where === null) {
            return [];
        }

        try {
            $query = $this->validator->validate(
                'SELECT sum(revenue) AS total_revenue, sumIf(revenue, cost_known = 0) AS revenue_without_cost, '
                .'sumIf(margin, cost_known = 1) AS margin_known_cost, sumIf(revenue, cost_known = 1) AS revenue_known_cost, '
                .'sum(margin) AS margin_all FROM sales'
                .($where['text'] === '' ? '' : ' WHERE '.$where['text'])
            );
            $row = $this->executor->run($query, $scope)->rows[0] ?? null;
        } catch (\Throwable) {
            return [];
        }

        if ($row === null || ! is_numeric($row['total_revenue'] ?? null) || (float) $row['total_revenue'] <= 0.0) {
            return [];
        }

        $total = (float) $row['total_revenue'];
        $without = (float) ($row['revenue_without_cost'] ?? 0);
        $known = (float) ($row['revenue_known_cost'] ?? 0);
        $marginKnown = (float) ($row['margin_known_cost'] ?? 0);
        $currency = (string) config('sqlchat.currency', 'сомони');
        $scopeNote = $where['approximate'] ? ' '.__('(оценка по всей сети за период запроса: отборы запроса к проверке не применены)', [], $language) : '';

        if ($without <= 0.0) {
            return [__('Себестоимость заведена во всех строках продаж этого отбора, маржа посчитана полностью.', [], $language).$scopeNote];
        }

        $share = round(100 * $without / $total, 2);

        if (array_intersect(self::BOOK_COLUMNS, $validated->columns['sales'] ?? []) === []) {
            $text = __('Маржа посчитана по строкам с известной себестоимостью. У :share % выручки (:amount :currency) себестоимости в учёте нет, эти строки в маржу не вошли.', [
                'share' => NumberFormat::number($share, 2, $language, "\u{00A0}"),
                'amount' => NumberFormat::number($without, 2, $language, "\u{00A0}"),
                'currency' => $currency,
            ], $language);

            if (is_numeric($row['margin_all'] ?? null)) {
                $all = (float) $row['margin_all'];
                $text .= ' '.__('По всем строкам, как в учёте, маржа — :margin :currency (:percent % выручки), но она завышена.', [
                    'margin' => NumberFormat::number($all, 2, $language, "\u{00A0}"),
                    'currency' => $currency,
                    'percent' => NumberFormat::number(round(100 * $all / $total, 2), 2, $language, "\u{00A0}"),
                ], $language);
            }

            return [$text.$scopeNote];
        }

        $text = __('Себестоимость заведена не во всех строках: у :share % выручки (:amount :currency) её нет, и там маржа равна выручке, поэтому показанная маржа завышена.', [
            'share' => NumberFormat::number($share, 2, $language, "\u{00A0}"),
            'amount' => NumberFormat::number($without, 2, $language, "\u{00A0}"),
            'currency' => $currency,
        ], $language);

        if ($known > 0.0) {
            $text .= ' '.__('По строкам с известной себестоимостью маржа — :margin :currency (:percent % выручки этих строк).', [
                'margin' => NumberFormat::number($marginKnown, 2, $language, "\u{00A0}"),
                'currency' => $currency,
                'percent' => NumberFormat::number(round(100 * $marginKnown / $known, 2), 2, $language, "\u{00A0}"),
            ], $language);
        }

        return [$text.$scopeNote];
    }

    /**
     * Условие зонда: WHERE запроса модели, если запрос читает продажи напрямую; иначе только период плана.
     *
     * @return array{text: string, approximate: bool}|null
     */
    private function where(SqlPlan $plan): ?array
    {
        $parsed = SqlClauses::parse((string) $plan->sql);

        if ($parsed !== null && $parsed['from'] === 'sales') {
            return ['text' => (string) SqlClauses::whereText((string) $plan->sql), 'approximate' => false];
        }

        if ($plan->period === null) {
            return null;
        }

        return ['text' => "date >= '{$plan->period['start']}' AND date < '".SqlPeriod::shift($plan->period['end'], 1)."'", 'approximate' => true];
    }
}
