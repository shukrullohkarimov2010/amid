<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SemanticCatalog;
use Illuminate\Support\Carbon;

/**
 * Проверка отказа «таких данных нет» кодом: модель не вправе отказать, пока код не собрал доказательства и не показал их ей.
 *
 * По словам вопроса код находит в каталоге представления по теме, признаки, которые выводятся из наименования товара (бренд, объём, вес,
 * вкус, тара, процент), и названные объекты из справочников (подсказки). Это уходит модели одним повторным вызовом: составить запрос по
 * ближайшему измеримому способу либо обосновать отказ, назвав проверенные представления и колонки. Отказ, переживший проверку,
 * показывается вместе с тем, что в данных есть: представления по теме, окно данных и готовые вопросы, которые чат выполнит.
 */
final class RefusalReview
{
    /** Слова вопроса, по которым нельзя судить о теме. */
    private const STOP = ['покажи', 'какие', 'какой', 'какая', 'каких', 'сколько', 'всего', 'продали', 'продано', 'продажи', 'продаж', 'самые', 'самый', 'топ', 'есть', 'была', 'были', 'было', 'нужно', 'можно', 'данные', 'данных', 'ноябре', 'октябре', 'сентябре', 'декабре', 'прошлом', 'месяц'];

    /**
     * Признаки товара, которые живут в наименовании: слова вопроса => колонки справочника products.
     *
     * @var array<string, array{pattern: string, columns: string}>
     */
    private const NAME_ATTRIBUTES = [
        'бренд' => ['pattern' => '/бренд|марк[аиуео]|фирм[аыуе]|производител/iu', 'columns' => 'brand, brand_known'],
        'объём' => ['pattern' => '/объ[её]м|литраж|литр|фасовк|бутыл|\bмл\b/iu', 'columns' => 'volume_l, weight_g'],
        'вес' => ['pattern' => '/\bвес\b|веса|грамм|килограмм|фасовк/iu', 'columns' => 'weight_g'],
        'вкус' => ['pattern' => '/вкус|аромат/iu', 'columns' => 'flavor'],
        'жирность или крепость' => ['pattern' => '/жирност|крепост|процент.{0,20}(?:жир|спирт|алкогол)/iu', 'columns' => 'name_percent'],
        'тара' => ['pattern' => '/\bтар[аыуе]\b|упаков|жестян|стеклян|пэт\b/iu', 'columns' => 'package'],
    ];

    /**
     * Готовые вопросы по представлениям: что чат точно выполнит.
     *
     * @var array<string, list<string>>
     */
    private const READY = [
        'sales' => ['Покажи выручку по магазинам за :month', 'Покажи топ-10 товаров по выручке за :month'],
        'checks' => ['Покажи число чеков и средний чек по магазинам за :month'],
        'purchases' => ['Покажи закупки по поставщикам за :month'],
        'stock' => ['Покажи остатки по категориям'],
        'stock_coverage' => ['Чего не хватает в магазинах по запасу в днях?'],
        'writeoffs' => ['Покажи списания по категориям за :month'],
        'supplier_returns' => ['Покажи возвраты поставщикам за :month'],
        'customer_returns' => ['Покажи возвраты покупателей за :month'],
        'card_payments' => ['Покажи оплаты картами по магазинам за :month'],
        'transfers' => ['Покажи перемещения между магазинами за :month'],
        'price_history' => ['Покажи последние цены продажи товаров категории'],
        'recounts' => ['Покажи недостачи и излишки по магазинам за :month'],
        'supplier_orders' => ['Покажи, сколько заказали поставщикам и сколько поступило за :month'],
        'cash_shifts' => ['Сколько кассовых смен было в магазинах за :month'],
        'ledger' => ['Покажи расходы по бухгалтерским счетам за :month'],
    ];

    public function __construct(private readonly SemanticCatalog $catalog) {}

    /**
     * Замечание модели после отказа: что нашёл код и что с этим делать. Один повторный вызов, дальше отказ принимается.
     */
    public function correction(SqlPlanRequest $request, SqlPlan $plan): string
    {
        $lines = ['Отказ «такого в данных нет» не принят без проверки. Код проверил за тебя:'];
        $attributes = $this->attributesIn($request->question);

        foreach ($attributes as $name => $columns) {
            $lines[] = "- «{$name}» выводится из наименования товара: в справочнике products есть готовые колонки {$columns}; соединяй факт с products по sku и составь запрос, отказывать нельзя.";
        }

        $views = $this->topicViews($request->question);

        if ($views !== []) {
            $lines[] = '- Представления по теме вопроса: '.implode('; ', array_map(fn (string $view): string => $view.' («'.$this->catalog->viewTitle($view).'»: '.implode(', ', array_slice($this->catalog->columnsOf($view), 0, 14)).')', $views)).'.';
        }

        if (trim($request->hints) !== '') {
            $lines[] = '- Названные объекты найдены в справочниках (используй найденные значения): '.mb_substr(trim($request->hints), 0, 700);
        }

        if (count($lines) === 1) {
            $lines[] = '- По словам вопроса ни признака из наименования, ни представления по теме код не нашёл.';
        }

        $lines[] = 'Составь запрос по ближайшему измеримому способу и в lead первой строкой скажи, чем он отличается от запрошенного. Если запросить действительно нечего, повтори refusal kind=no_data: в reason назови представления и колонки, которые ты проверил, и что в данных есть вместо этого. Это последняя проверка отказа.';

        return implode("\n", $lines);
    }

    /**
     * Признаки из наименования, о которых спрошено: название => колонки справочника.
     *
     * @return array<string, string>
     */
    public function attributesIn(string $question): array
    {
        $found = [];

        foreach (self::NAME_ATTRIBUTES as $name => $rule) {
            if (preg_match($rule['pattern'], $question) === 1) {
                $found[$name] = $rule['columns'];
            }
        }

        return $found;
    }

    /**
     * Представления по теме вопроса: основы слов вопроса встречаются в названии, описании или колонках представления.
     *
     * @return list<string>
     */
    public function topicViews(string $question): array
    {
        $stems = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word) >= 5 && ! in_array($word, self::STOP, true)) {
                $stems[NameFilters::stem($word)] = true;
            }
        }

        $scores = [];

        foreach ($this->catalog->viewNames() as $view) {
            $haystack = str_replace('ё', 'е', mb_strtolower($view.' '.$this->catalog->viewTitle($view).' '.$this->catalog->viewDescription($view).' '.implode(' ', $this->catalog->columnsOf($view))));
            $hits = count(array_filter(array_keys($stems), static fn (string $stem): bool => str_contains($haystack, $stem)));

            if ($hits > 0) {
                $scores[$view] = $hits;
            }
        }

        arsort($scores);

        return array_slice(array_keys($scores), 0, 4);
    }

    /**
     * Что в данных есть: представления по теме (или основные), окно данных.
     *
     * @return string текст для пользователя
     */
    public function dataFacts(string $question, string $language): string
    {
        $views = $this->topicViews($question) ?: array_values(array_intersect(['sales', 'purchases', 'stock'], $this->catalog->viewNames()));
        $titles = implode(', ', array_map(fn (string $view): string => $this->catalog->viewTitle($view), $views));
        $text = __('В данных есть: :list.', ['list' => $titles], $language);
        $window = $this->catalog->dataWindow('sales');

        if (($window['first_date'] ?? null) !== null && ($window['last_date'] ?? null) !== null) {
            $text .= ' '.__('Продажи — с :first по :last.', ['first' => SqlValueFormat::humanDate($window['first_date'], $language), 'last' => SqlValueFormat::humanDate($window['last_date'], $language)], $language);
        }

        return $text;
    }

    /**
     * Две-три готовые вопроса по представлениям темы: их чат точно выполнит.
     *
     * @return list<string>
     */
    public function readyQuestions(string $question, string $language): array
    {
        $month = $this->month($language);
        $questions = [];

        foreach ([...$this->topicViews($question), 'sales', 'purchases', 'stock'] as $view) {
            if (! ViewAccess::allows(ViewAccess::actor(), [$view]) || ($this->catalog->dataWindow($view)['loaded'] ?? true) === false) {
                continue;
            }

            foreach (self::READY[$view] ?? [] as $template) {
                $questions[$template] = str_replace(':month', $month, $this->translated($template, $language));
            }
        }

        return array_slice(array_values($questions), 0, 3);
    }

    private function translated(string $template, string $language): string
    {
        return match ($template) {
            'Покажи выручку по магазинам за :month' => __('Покажи выручку по магазинам за :month', [], $language),
            'Покажи топ-10 товаров по выручке за :month' => __('Покажи топ-10 товаров по выручке за :month', [], $language),
            'Покажи число чеков и средний чек по магазинам за :month' => __('Покажи число чеков и средний чек по магазинам за :month', [], $language),
            'Покажи закупки по поставщикам за :month' => __('Покажи закупки по поставщикам за :month', [], $language),
            'Покажи остатки по категориям' => __('Покажи остатки по категориям', [], $language),
            'Чего не хватает в магазинах по запасу в днях?' => __('Чего не хватает в магазинах по запасу в днях?', [], $language),
            'Покажи списания по категориям за :month' => __('Покажи списания по категориям за :month', [], $language),
            'Покажи возвраты поставщикам за :month' => __('Покажи возвраты поставщикам за :month', [], $language),
            'Покажи возвраты покупателей за :month' => __('Покажи возвраты покупателей за :month', [], $language),
            'Покажи оплаты картами по магазинам за :month' => __('Покажи оплаты картами по магазинам за :month', [], $language),
            'Покажи перемещения между магазинами за :month' => __('Покажи перемещения между магазинами за :month', [], $language),
            'Покажи недостачи и излишки по магазинам за :month' => __('Покажи недостачи и излишки по магазинам за :month', [], $language),
            'Покажи, сколько заказали поставщикам и сколько поступило за :month' => __('Покажи, сколько заказали поставщикам и сколько поступило за :month', [], $language),
            'Сколько кассовых смен было в магазинах за :month' => __('Сколько кассовых смен было в магазинах за :month', [], $language),
            'Покажи расходы по бухгалтерским счетам за :month' => __('Покажи расходы по бухгалтерским счетам за :month', [], $language),
            default => __('Покажи последние цены продажи товаров категории', [], $language),
        };
    }

    /**
     * Последний полный месяц данных: «ноябрь 2026», если данные идут до 10 декабря.
     */
    private function month(string $language): string
    {
        $last = $this->catalog->dataWindow('sales')['last_date'] ?? null;
        $date = $last === null ? Carbon::now()->subMonth() : Carbon::parse($last);

        if ($last !== null && $date->day < 25) {
            $date = $date->copy()->subMonthNoOverflow();
        }

        return $date->locale($language)->translatedFormat('F Y');
    }
}
