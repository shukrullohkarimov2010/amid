<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\ValidatedSql;

final class QuestionConstraints
{
    private const OVERLAP = 'Сравни два множества товаров одним запросом. Внутри SELECT sku, max(store_number = A) AS in_a, max(store_number = B) AS in_b FROM sales WHERE store_number IN (A,B) с отбором по периоду GROUP BY sku. Подставь номера магазинов. Снаружи выведи четыре числа: countIf(in_a=1 AND in_b=1), countIf(in_a=1 AND in_b=0), countIf(in_a=0 AND in_b=1), count(). Не фильтруй только общие товары.';

    private const THREE_WAY = 'При трёх группах по знаку разницы нужны три независимых счётчика: countIf(amount_diff < 0), countIf(amount_diff = 0), countIf(amount_diff > 0). Не объединяй равенство с другими группами. Сохрани общие итоги.';

    private const SURPLUS = 'Оформленные излишки по документам оприходования без уточнения базы — stock_surpluses, сумма sum(amount), категория category из этих же строк. Укажи источник — документы бухгалтерии. Не подменяй их розничным оприходованием retail_inbound_surplus или выявленными при пересчёте излишками.';

    private const ADJACENT_DAYS = "Сравнение с предыдущим календарным днём: сначала агрегируй по дате. В следующем SELECT вычисли lagInFrame(date) OVER (ORDER BY date) AS prev_day и lagInFrame(day_amount) OVER (ORDER BY date) AS prev_amount. Снаружи проверь dateDiff('day', prev_day, date) = 1. Не соединяй дни по равенству исходных дат, это сравнивает день с самим собой.";

    private const ALL_MOVES = 'Запрошены все движения регистра. В stock_movements включай и перемещения внутри магазина, не исключай их из прихода и расхода. Для каждого показателя суммируй исходные движения в нужной единице.';

    private const SOURCE = "В поступлениях по источникам используй только store_supplies. Магазин назначения задаётся store_number. Сгруппируй по multiIf(is_from_supplier = 1, 'Поставщики', from_store_number IS NULL, 'Склады', 'Другие магазины'). Поставщики включают Амид РЦ. Покажи перемещения из других магазинов отдельно, не приписывай их складам. Доля от всех поступлений включает все три группы. Число SKU — uniqExact(sku) по каждой группе.";

    private const UNIT = "При отборе товаров по единице задавай unit = 'шт' или unit = 'кг' до подсчёта SKU. В quantity_pcs и quantity_kg у других товаров ноль, проверка IS NOT NULL их не исключит. В штуках тоже бывают дробные количества, сохраняй до трёх знаков.";

    public function __construct(private readonly string $question) {}

    private function asksForStoreOverlap(): bool
    {
        return count(EntityHints::storeNumbers($this->question)) === 2
            && preg_match('/продаж|продавал/iu', $this->question)
            && preg_match('/в обоих|пересечени/iu', $this->question)
            && preg_match('/только/iu', $this->question)
            && preg_match('/объединени|всего разных/iu', $this->question);
    }

    public function missingMeasures(int $rows, int $columns): ?string
    {
        if ($this->asksForStoreOverlap() && $rows < 4 && $columns < 4) {
            return self::OVERLAP;
        }

        $limit = $this->singleRankingLimit();
        if ($limit !== null && $rows > $limit) {
            return "Запрошен один рейтинг из {$limit} позиций. Сохрани отборы, отсортируй по запрошенной мере и поставь LIMIT {$limit} во внешнем запросе.";
        }

        return null;
    }

    private function singleRankingLimit(): ?int
    {
        if (preg_match('/по каждому|в каждом|для каждого магазина|по отдельности|в разрезе|отдельно для|в каждой|для каждой категории по/iu', $this->question)) {
            return null;
        }
        if (! preg_match('/\b(?:топ|лидир\p{L}*|наибольш\p{L}*|крупнейш\p{L}*|высочайш\p{L}*|наименьш\p{L}*)\b/iu', $this->question)
            || preg_match_all('/\b(?:топ[\s–—-]*)?(две|два|три|четыре|пять|десять|[1-9]\d{0,2})\s+(?:крупнейш\p{L}*\s+)?(?:категори|магазин|товар|поставщик|контрагент|бренд)/iu', $this->question, $matches) !== 1) {
            return null;
        }
        $word = mb_strtolower($matches[1][0]);

        return ['две' => 2, 'два' => 2, 'три' => 3, 'четыре' => 4, 'пять' => 5, 'десять' => 10][$word] ?? (int) $word;
    }

    private function bookedSurplus(): bool
    {
        return preg_match('/оприход/iu', $this->question) && preg_match('/излиш/iu', $this->question)
            && ! preg_match('/розниц|розничн|обеих баз|двух баз|сопостав|свер[ьи]|сравни/iu', $this->question);
    }

    private function supplySources(): bool
    {
        return preg_match('/поступлен|поставк/iu', $this->question) && preg_match('/поставщик/iu', $this->question)
            && preg_match('/со склад|из склад/iu', $this->question) && preg_match('/источник/iu', $this->question);
    }

    private function adjacentDays(): bool
    {
        return preg_match('/предыдущ\p{L}*\s+(?:календарн\p{L}*\s+)?д(?:ня|н[её]м|ень)\b/iu', $this->question) === 1;
    }

    private function threeWay(): bool
    {
        return preg_match('/(?:три|3)\s+групп/iu', $this->question)
            && preg_match('/сумм|стоимост|денежн/iu', $this->question)
            && preg_match('/ниже|меньше|недостач/iu', $this->question)
            && preg_match('/выше|больше|излиш/iu', $this->question)
            && preg_match('/равн|совпад|без расхожд/iu', $this->question);
    }

    private function allMovements(): bool
    {
        return preg_match('/\b(?:все|всех|всем|всеми)\s+движени|включая\s+(?:внутренн|перемещени)/iu', $this->question)
            && ! preg_match('/(?:без|кроме|исключ\p{L}*)\s+(?:внутренн|перемещени)/iu', $this->question);
    }

    private function onlyUnit(): ?string
    {
        $pcs = preg_match('/только\s+(?:для\s+)?штучн|только\s+в\s+штук/iu', $this->question);
        $kg = preg_match('/только\s+(?:для\s+)?весов|только\s+в\s+(?:кг|килограмм)/iu', $this->question);

        return $pcs === $kg ? null : ($pcs ? 'шт' : 'кг');
    }

    /** @return list<string> */
    public function hints(): array
    {
        $hints = [];
        if ($this->bookedSurplus()) {
            $hints[] = self::SURPLUS;
        }
        if (preg_match('/\bчек/iu', $this->question)
            && preg_match('/повторн\p{L}*\s+строк|сверх первой|строк\s+больше\s+числа/iu', $this->question)) {
            $hints[] = 'В чеке число повторных товарных строк сверх первой для каждого SKU равно lines - distinct_items. Для статистики по таким чекам используй только checks, условие lines > distinct_items, count(), sum(revenue), sum(lines - distinct_items). Не соединяй чеки с их строками. Если спрашивают конкретные повторённые товары, используй sales с группировкой по document_id, sku.';
        }
        if ($this->adjacentDays()) {
            $hints[] = self::ADJACENT_DAYS;
        }
        if ($this->supplySources()) {
            $hints[] = self::SOURCE;
        }
        $limit = $this->singleRankingLimit();
        if ($limit !== null) {
            $hints[] = "Запрошен один рейтинг. Примени ORDER BY и LIMIT {$limit} во внешнем SELECT, не добавляй другие позиции. Если у регистра есть category, бери её напрямую без соединения со справочником.";
        }
        if (preg_match('/положительн\p{L}*\s+превышени/iu', $this->question)) {
            $hints[] = 'Применяй HAVING разница > 0 после группировки и до составления рейтинга.';
        }
        if ($this->asksForStoreOverlap()) {
            $hints[] = self::OVERLAP;
        }
        if (preg_match('/чек/iu', $this->question) && preg_match('/дол[яюи]/iu', $this->question)
            && preg_match('/не менее|не более|от \d+|свыше/iu', $this->question)) {
            $hints[] = 'Для доли чеков по порогу суммы используй checks (одна строка на чек). Примени порог к revenue внутри countIf и sumIf, оставь в знаменателе все чеки той же выборки. Условие о наличии товарных строк задаётся lines > 0. В filters пиши имена без пояснений в скобках.';
        }
        if ($this->threeWay()) {
            $hints[] = self::THREE_WAY;
        }
        if ($this->allMovements()) {
            $hints[] = self::ALL_MOVES;
        }
        if ($this->onlyUnit() !== null) {
            $hints[] = self::UNIT;
        }
        if (preg_match('/перв\p{L}*.*последн|начал\p{L}*.*кон[ец]/iu', $this->question)
            && preg_match('/себестоим|цен[аыуе]/iu', $this->question)) {
            $hints[] = 'Для значений на первую и последнюю даты записи используй в одном SELECT min(date), argMin(unit_cost,date), max(date), argMax(unit_cost,date). В cost_history отфильтруй cost_known=1 для известных значений. Для истории цен подставь price. Разницу и процент вычисли по этим значениям, не по минимуму и максимуму цены. Не нужны JOIN и подзапросы.';
        }
        if (preg_match('/дол[яюи]/iu', $this->question) && preg_match('/лидир|топ|наибольш|крупнейш/iu', $this->question)) {
            $hints[] = 'Доля в общей сумме всех групп: дели на сумму по всей отобранной совокупности до LIMIT. Используй категорию из самого регистра при её наличии. Отдельный вывод знаменателя нужен только если его спрашивают.';
        }
        if (preg_match('/падени|снизил|упала|прирост/iu', $this->question) && preg_match('/процент|%/iu', $this->question)) {
            $hints[] = 'Ранжируй только по названному критерию. Максимальное изменение в деньгах не означает максимального изменения в процентах. Для абсолютной величины падения покажи положительную величину снижения и долю от базы.';
        }

        return $hints;
    }

    public function objection(ValidatedSql $query): ?string
    {
        $sql = $query->sql;
        if ($this->bookedSurplus() && (! in_array('stock_surpluses', $query->views, true)
            || in_array('retail_inbound_surplus', $query->views, true))) {
            return self::SURPLUS;
        }
        if ($this->adjacentDays() && preg_match('/\bJOIN\b/i', $sql)
            && preg_match('/\b\w+\.date\s*=\s*\w+\.date\b(?!\s*[-+])/i', $sql)
            && ! preg_match('/\b(?:lagInFrame|leadInFrame)\s*\(/i', $sql)) {
            return self::ADJACENT_DAYS;
        }
        if ($this->supplySources() && (! in_array('store_supplies', $query->views, true)
            || ! preg_match('/\bfrom_store(?:_number)?\b/i', $sql) || ! preg_match('/\bis_from_supplier\b/i', $sql))) {
            return self::SOURCE;
        }
        if (in_array('stock_movements', $query->views, true) && preg_match('/положительн\p{L}*\s+превышени/iu', $this->question)
            && ! preg_match('/\b(?:HAVING|WHERE|QUALIFY)\s+[^;]*?>\s*0\b/i', $sql)) {
            return 'Запрошено только положительное превышение. Отфильтруй группы через HAVING разница > 0 до сортировки и LIMIT.';
        }
        if ($this->threeWay() && array_intersect($query->views, ['inventory_counts', 'recounts'])
            && ! preg_match('/\b(?:GROUP\s+BY|UNION)\b/i', $sql)) {
            if (preg_match_all('/\b(?:countIf|sumIf|sum)\s*\(/i', $sql) < 3
                || ! preg_match('/\bamount_(?:diff|book|fact)\b/i', $sql)
                || preg_match('/\bamount_(?:diff|book|fact)\s*(?:>=|<=)/i', $sql)) {
                return self::THREE_WAY;
            }
        }
        if ($this->allMovements() && in_array('stock_movements', $query->views, true)
            && preg_match("/\bdocument_kind\s*(?:!=|<>|NOT\s+IN\s*\()\s*'внутри магазина'/iu", $sql)) {
            return self::ALL_MOVES;
        }
        $unit = $this->onlyUnit();
        if ($unit !== null && preg_match('/\bsku\b/i', $sql)
            && preg_match('/\b(?:quantity|received|issued)(?:_real)?(?:_pcs|_kg)?\b/i', $sql)
            && ! preg_match("/\bunit\s*(?:=|IN\s*\()\s*'{$unit}'/iu", $sql)) {
            return self::UNIT;
        }
        if ($unit !== null && preg_match('/\bround\s*\(\s*sum\s*\(\s*(?:\w+\.)?quantity(?:_pcs|_kg)?\s*\)\s*(?:,\s*0)?\s*\)/i', $sql)
            && ! preg_match('/целых|округл\p{L}*\s+до\s+цел/iu', $this->question)) {
            return self::UNIT;
        }

        return null;
    }
}
