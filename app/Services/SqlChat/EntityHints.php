<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Models\User;
use App\Services\Agent\ProductGroups;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Support\WordStart;
use Throwable;

/**
 * Подсказка планировщику: что из названного в вопросе уже опознали детерминированные распознаватели проекта.
 *
 * Это подсказка, а не решение: каждое опознанное названо словами «в вопросе упомянуто…», и модель сама сверяет его
 * со смыслом вопроса. Распознаватели ходят в справочники витрины под правами пользователя, поэтому названия, которых
 * роль не видит, в подсказку не попадают. Любой сбой распознавателя — просто отсутствие подсказки: на ответ он не влияет.
 */
final class EntityHints
{
    private const NUMBERED_STORE = '/\bамид\s*[-–—№]?\s*(\d{1,3})\b/iu';

    /** @var list<string> слова и названия, которые подтвердили справочники при последнем разборе вопроса */
    private array $candidates = [];

    /** @var array{number: string, similar: list<string>}|null магазин с номером, которого нет в справочнике */
    private ?array $missingStore = null;

    private bool $knownStore = false;

    public function __construct(
        private readonly SubjectResolver $subjects,
        private readonly WarehouseResolver $warehouses,
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    /**
     * @return string строки подсказки; пусто, если ничего не опознано
     */
    public function for(string $question, ?User $user): string
    {
        $lines = [];
        $this->candidates = [];
        $this->missingStore = null;
        $this->knownStore = false;

        foreach (['stores', 'silentStores', 'places', 'unknownStore', 'groups', 'categories', 'subject', 'productExamples', 'directory'] as $part) {
            try {
                $line = AccessScope::runFor($user, fn (): ?string => $this->{$part}($question));
            } catch (Throwable) {
                $line = null;
            }

            if ($line !== null && $line !== '') {
                $lines[] = '- '.$line;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Слова и названия, подтверждённые справочниками (товар, категории, магазины, группы, написание марки): ими можно отбирать
     * по названию; всё остальное — домысел модели (см. NameFilters).
     *
     * @return list<string>
     */
    public function candidates(): array
    {
        return array_values(array_unique($this->candidates));
    }

    /**
     * Назван ли в вопросе хоть один существующий магазин (тогда несуществующий номер — лишь часть вопроса).
     */
    public function namesKnownStore(): bool
    {
        return $this->knownStore;
    }

    /**
     * Магазин, номер которого назван в вопросе, но которого нет в справочнике.
     *
     * @return array{number: string, similar: list<string>}|null
     */
    public function missingStore(): ?array
    {
        return $this->missingStore;
    }

    /**
     * Названия магазинов так, как их отдают представления (`Fragments::storeName`): в источнике «Амид- 8», в данных «Амид-8».
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function catalogNames(array $names): array
    {
        return array_values(array_map(static fn (string $name): string => (string) preg_replace('/Амид- +/u', 'Амид-', $name), $names));
    }

    /**
     * @param  list<string>  $names
     */
    private function remember(array $names): void
    {
        foreach ($names as $name) {
            $this->candidates[] = $name;
        }
    }

    private function stores(string $question): ?string
    {
        $names = self::catalogNames($this->warehouses->namedIn($question));
        $this->remember($names);
        $this->knownStore = $this->knownStore || $names !== [];

        return $names === [] ? null : 'в вопросе упомянуты магазины/склады: '.$this->quoted($names);
    }

    /**
     * Названный магазин без продаж: модель должна знать это до запроса, иначе ищет «заканчивающееся» по спросу, которого нет.
     */
    private function silentStores(string $question): ?string
    {
        $activity = new StoreActivity($this->validator, $this->executor);
        $numbers = array_unique(array_filter(array_map(StoreActivity::numberOf(...), self::catalogNames($this->warehouses->namedIn($question))), 'is_int'));
        $lines = [];

        foreach (array_slice($numbers, 0, 3) as $number) {
            $silent = $activity->silent($number, AccessScope::active());

            if ($silent !== null) {
                $lines[] = "у магазина №{$number} нет ни одной продажи в данных, остатки есть ({$silent['positions']} позиций). Спрос, is_shortage, days_of_supply, выручка и чеки по нему не считаются. "
                    .'На «что закончилось или заканчивается» отвечай по stock_coverage с available_real <= 0 без is_shortage и напиши в assumptions, что «заканчивается» без продаж посчитать нельзя';
            }
        }

        return $lines === [] ? null : implode('; ', $lines);
    }

    private function places(string $question): ?string
    {
        $place = $this->warehouses->namedByPlace($question);
        $place['names'] = self::catalogNames($place['names']);
        $this->remember([...$place['names'], ...$place['cities']]);
        $this->knownStore = $this->knownStore || $place['names'] !== [];
        $parts = [];

        if ($place['names'] !== []) {
            $parts[] = 'магазины: '.$this->quoted(array_slice($place['names'], 0, 15));
        }

        if ($place['cities'] !== []) {
            $parts[] = 'города: '.$this->quoted($place['cities']);
        }

        if ($place['formats'] !== []) {
            $parts[] = 'форматы: '.$this->quoted($place['formats']);
        }

        return $parts === [] ? null : 'по месту в вопросе подходят '.implode('; ', $parts);
    }

    private function unknownStore(string $question): ?string
    {
        $unknown = $this->warehouses->unknownNumberIn($question);

        if ($unknown === null) {
            return null;
        }

        $this->missingStore = ['number' => (string) $unknown['number'], 'similar' => array_values($unknown['similar'])];
        $similar = $unknown['similar'] === [] ? '' : '; похожие: '.$this->quoted($unknown['similar']);

        return "в вопросе назван номер магазина {$unknown['number']}, такого в справочнике нет{$similar}. Не подставляй другой магазин: спроси или сообщи, что такого нет";
    }

    private function groups(string $question): ?string
    {
        $groups = ProductGroups::namedIn($question);

        if ($groups === []) {
            return null;
        }

        $parts = [];

        foreach ($groups as $group) {
            $this->remember([$group['title'], ...$group['stems'], ...$group['categories']]);
            $categories = $group['categories'];
            $scope = AccessScope::active();
            if ($group['key'] === 'dairy') {
                $query = $this->validator->validate(
                    "SELECT category FROM products GROUP BY category HAVING countIf(match(lowerUTF8(product_name), '^(сыр |сырок |сырки |сыр-|сыр[.]|моцарелл|сулугун|брынз)')) >= 0.9 * count()"
                );
                $cheese = $this->executor->run($query, $scope);
                $categories = array_unique([...$categories, ...array_column($cheese->rows, 'category')]);
            }
            if ($scope->categories !== null) {
                $categories = array_intersect($categories, $scope->categories);
            }
            $parts[] = '«'.$group['title'].'» — товарная группа. Категорий в списке: '.count($categories).'. Полный список: '.$this->quoted($categories);
        }

        $house = ProductGroups::houseWords($question);

        return ($house === null ? '' : $house.' ').'Слова вопроса называют группы: '.implode('; ', $parts).'. Используй весь список для category IN или NOT IN по смыслу вопроса. Укажи название группы и число категорий в assumptions. Не заменяй список поиском по подстроке';
    }

    /** Названия из того же справочника показывают фактическое написание марки и фасовки. */
    private function productExamples(string $question): ?string
    {
        $terms = array_filter($this->subjects->questionWords($question, ['прогноз', 'спрогноз', 'следующ', 'будущ']), static fn (string $word): bool => mb_strlen($word) >= 4);
        if ($terms === [] || count($terms) > 4) {
            return null;
        }

        // Слова вопроса, которых нет в названиях («продажам», «выручки»), не должны обнулять поиск: выбираются названия с наибольшим числом совпавших слов.
        $matches = array_map(static fn (string $word): string => 'match(lowerUTF8(product_name), '.SqlEscaper::literal(WordStart::pattern(mb_strtolower($word))).')', array_values($terms));
        $query = $this->validator->validate(
            'SELECT DISTINCT product_name, ('.implode(' + ', $matches).') AS matched_words FROM products WHERE ('.implode(' OR ', $matches).') ORDER BY matched_words DESC, product_name LIMIT 40'
        );
        $rows = $this->executor->run($query, AccessScope::active())->rows;
        $top = $rows === [] ? 0 : max(array_map(static fn (array $row): int => (int) $row['matched_words'], $rows));
        $examples = array_slice(array_column(array_filter($rows, static fn (array $row): bool => (int) $row['matched_words'] === $top), 'product_name'), 0, 6);
        $this->remember($examples);

        return $examples === [] ? null : 'Примеры написания в справочнике (не полный список): '.$this->quoted($examples).'. Используй написание бренда из данных, включая латиницу.';
    }

    /** Слова вопроса, которые справочник не ищет: месяцы, показатели, служебные. */
    private const NOT_LOOKED_UP = ['январ', 'феврал', 'март', 'апрел', 'июн', 'июл', 'август', 'сентябр', 'октябр', 'ноябр', 'декабр', 'недел', 'месяц', 'квартал', 'выруч', 'продаж', 'остат', 'марж', 'закуп', 'поставк', 'долг', 'возврат', 'списан', 'перемещ', 'себестоим', 'сравн', 'покаж', 'сколько', 'какой', 'какая', 'какие', 'какое', 'процент', 'динамик', 'сумм', 'количеств', 'последн', 'прошл', 'текущ', 'период', 'между', 'которы', 'самый', 'самая', 'самые', 'больш', 'меньш', 'топ', 'поставщ', 'контрагент', 'договор', 'накладн', 'оплат', 'фирм', 'компани', 'предприят', 'долг', 'закупк', 'покупк', 'заказ',
        'покупател', 'клиент', 'пересч', 'инвентаризац', 'недостач', 'излиш', 'оприход', 'движени', 'проводк', 'бухгалтери'];

    /**
     * Точные названия поставщика и категории по словам вопроса, с учётом падежей («Молочной радости» → «Молочная радость»).
     *
     * Подсказка называет значение из справочника целиком: модель ставит его в отбор как есть, а не подстроку из вопроса.
     */
    private function directory(string $question): ?string
    {
        $words = [];

        foreach (NameFilters::words(self::withoutStoreNumbers($question)) as $word) {
            if (mb_strlen($word) < 4 || preg_match('/\d/', $word) === 1 || NameFilters::isNotName($word)) {
                continue;
            }

            foreach (self::NOT_LOOKED_UP as $skip) {
                if (str_starts_with($word, $skip)) {
                    continue 2;
                }
            }

            $words[NameFilters::stem($word)] = $word;
        }

        if ($words === []) {
            return null;
        }

        $words = array_slice($words, 0, 6, true);
        $supplierContext = preg_match('/поставщик|закуп|поставк|накладн|долг|оплат|контрагент|договор|возврат\s+поставщ/iu', $question) === 1;
        $lines = [];

        if ($supplierContext) {
            $suppliers = $this->lookup('suppliers', 'supplier', array_keys($words));

            if ($suppliers !== []) {
                $exact = array_filter(array_column($suppliers, 'name'), static fn (string $name): bool => NameFilters::mentionsFullName($question, $name));
                if (count($exact) === 1 && ! preg_match('/\b(?:семейств\p{L}*|групп\p{L}*\s+(?:компаний|поставщиков))\b/iu', $question)) {
                    $name = reset($exact);
                    $this->remember([$name]);

                    return 'Назван конкретный поставщик «'.$name.'». Применяй supplier = '.SqlEscaper::literal($name).'. Других контрагентов с похожими именами не включай.';
                }
                $this->remember(array_column($suppliers, 'name'));
                $family = $this->family(array_column($suppliers, 'name'));
                $lines[] = ($family === null ? '' : "это семейство «{$family['name']}» ({$family['count']} названий с общим первым словом): бери supplier_family = '{$family['name']}'. ")
                    .'в справочнике поставщиков по словам вопроса найдено (совпало слов): '.implode('; ', array_map(static fn (array $row): string => '«'.$row['name'].'» ('.$row['score'].')', $suppliers))
                    .'. При нескольких совпадениях покажи суммы по каждому поставщику отдельно. Не складывай разных контрагентов, если не запрошена группа.';
            } else {
                $capitalised = array_values(array_filter(
                    (array) preg_split('/[^\p{L}\p{N}-]+/u', $question, -1, PREG_SPLIT_NO_EMPTY),
                    static fn (string $word, int $index): bool => $index > 0 && mb_strlen($word) >= 4 && mb_strtoupper(mb_substr($word, 0, 1)) === mb_substr($word, 0, 1) && ! NameFilters::isNotName(mb_strtolower($word)),
                    ARRAY_FILTER_USE_BOTH,
                ));

                if ($capitalised !== []) {
                    $lines[] = 'в справочнике поставщиков нет названия, похожего на «'.implode('», «', array_slice($capitalised, 0, 2)).'». Не подставляй другого поставщика: честно ответь, что такого нет (refusal kind=no_data)';
                }
            }
        }

        if ($lines === []) {
            $categories = $this->lookup('products', 'category', array_keys($words));

            if ($categories !== []) {
                $this->remember(array_column($categories, 'name'));
                $lines[] = 'в справочнике категорий по словам вопроса найдено (совпало слов): '.implode('; ', array_map(static fn (array $row): string => '«'.$row['name'].'» ('.$row['score'].')', array_slice($categories, 0, 6)))
                    .'. Точное название категории предпочитай подстроке в названии товара: category IN (…). Укажи состав отбора в ответе.';
            }
        }

        return $lines === [] ? null : implode("\n- ", $lines);
    }

    public static function withoutStoreNumbers(string $question): string
    {
        return (string) preg_replace(self::NUMBERED_STORE, ' ', $question);
    }

    /** @return list<int> */
    public static function storeNumbers(string $question): array
    {
        preg_match_all(self::NUMBERED_STORE, $question, $matches);

        return array_values(array_unique(array_map('intval', $matches[1])));
    }

    /**
     * Семейство поставщика: общее первое слово у нескольких названий («Таджеро Микс», «Таджеро Нестле» → «Таджеро»).
     *
     * @param  list<string>  $names
     * @return array{name: string, count: int}|null
     */
    private function family(array $names): ?array
    {
        $first = [];

        foreach ($names as $name) {
            $word = (string) preg_split('/\s+/u', trim($name), 2)[0];

            if (mb_strlen($word) >= 4) {
                $first[$word] = ($first[$word] ?? 0) + 1;
            }
        }

        arsort($first);
        $name = array_key_first($first);

        return $name !== null && $first[$name] >= 3 ? ['name' => (string) $name, 'count' => $first[$name]] : null;
    }

    /**
     * Значения колонки справочника, в которых встречаются основы слов вопроса; остаются только лучшие по числу совпавших слов.
     *
     * @param  list<string>  $stems
     * @return list<array{name: string, score: int}>
     */
    private function lookup(string $view, string $column, array $stems): array
    {
        $matches = array_map(static fn (string $stem): string => "if(positionCaseInsensitiveUTF8({$column}, ".SqlEscaper::literal($stem).') > 0, 1, 0)', $stems);
        $query = $this->validator->validate(
            "SELECT DISTINCT {$column} AS found_name, (".implode(' + ', $matches).") AS matched_words FROM {$view} WHERE (".implode(' OR ', str_replace(', 1, 0)', ', 1, 0) > 0', $matches)).") ORDER BY matched_words DESC, lengthUTF8({$column}) LIMIT 12"
        );
        $rows = $this->executor->run($query, AccessScope::active())->rows;
        $top = $rows === [] ? 0 : max(array_map(static fn (array $row): int => (int) $row['matched_words'], $rows));

        return array_values(array_map(
            static fn (array $row): array => ['name' => (string) $row['found_name'], 'score' => (int) $row['matched_words']],
            array_filter($rows, static fn (array $row): bool => (int) $row['matched_words'] === $top && $top > 0),
        ));
    }

    private function categories(string $question): ?string
    {
        $categories = $this->subjects->categoriesNamed($question);
        $this->remember($categories);

        return $categories === [] ? null : 'в вопросе упомянуты категории: '.$this->quoted(array_slice($categories, 0, 10));
    }

    private function subject(string $question): ?string
    {
        $subject = $this->subjects->resolve($question);

        // Служебное слово («магазин», «выручка») встречается и в названиях товаров, но предметом вопроса не является.
        if ($subject === null || ($subject->source === 'product_name' && preg_match('/^(?:магазин|склад|товар|выручк|продаж|покупател|чек|марж|остат|поставщик|касс|час|будн)/iu', $subject->term) === 1)) {
            return null;
        }

        $this->remember($subject->terms());
        $where = match ($subject->source) {
            'category' => 'категория',
            'sku' => 'артикул',
            default => 'слово в названиях товаров',
        };

        $matches = $subject->source === 'product_name' && $subject->matches > 0 ? " (названий с ним: {$subject->matches})" : '';

        return "предмет вопроса, скорее всего: «{$subject->term}» — {$where}{$matches}";
    }

    /**
     * @param  list<string>  $names
     */
    private function quoted(array $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => '«'.$name.'»', $names));
    }
}
