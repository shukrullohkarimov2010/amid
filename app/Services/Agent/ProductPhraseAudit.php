<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Contracts\LLMDriver;
use App\DTO\Agent\Audience;
use App\DTO\Agent\QueryPlan;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Гибридный разбор названия товара: модель предлагает, код проверяет.
 *
 * Правила планировщика берут название товара из слов вопроса, и слово речи, совпавшее с маркой, становится
 * предметом: «посмотри обе артикула…» искало товары «Посмотри и раскрась», и выручка раскрасок отвечалась как продажи яиц.
 * Список служебных слов такое не закрывает — он пополняется после каждой жалобы.
 *
 * Здесь модель читает вопрос вместе с перепиской и называет товар одной фразой. Верить ей на слово нельзя, поэтому
 * фраза проходит два рубежа кода: каждое слово обязано стоять в тексте переписки (модель ничего не придумывает и не
 * переводит), а сама фраза обязана находиться в справочнике товаров. Выдержавшая оба рубежа фраза исправляет план, только
 * если расходится с отбором правил; согласие правил и модели план не трогает. Любой сбой — модель недоступна, ответ не
 * разобран, проверка не пройдена — оставляет план как был: хуже прежнего эта проверка стать не может.
 */
final class ProductPhraseAudit
{
    /** Сколько последних сообщений переписки читает модель. */
    private const CONTEXT_MESSAGES = 6;

    /** Длина ответа ассистента, которой хватает, чтобы опознать названные в нём товары. */
    private const ANSWER_EXCERPT = 600;

    public function __construct(
        private readonly LLMDriver $llm,
        private readonly QueryPlanner $planner,
    ) {}

    /**
     * @param  list<QueryPlan>  $plans  план правил
     * @param  array<int, array{role: string, content: string}>  $context  переписка, последний — вопрос пользователя
     * @return list<QueryPlan>
     */
    public function apply(array $plans, string $query, array $context, ?Audience $audience, ?string $previousQuery, array $earlierQueries): array
    {
        if (! config('chat.product_phrase_audit', true)) {
            return $plans;
        }

        $ruleWords = $this->productWordsOf($plans);

        // Предмета в плане нет — проверять нечего, кроме двух случаев: «план не построен» (модель — последняя попытка понять
        // вопрос) и «план без товара, а вопрос ссылается на товар из переписки» («покажи его по дням», «по ним», «обе артикула»):
        // без проверки такой вопрос отвечается итогом по всей сети.
        if ($ruleWords === [] && ($plans !== [] ? ! $this->refersToEarlierProduct($query, $context) : ! $this->worthAsking($query))) {
            return $plans;
        }

        $texts = $this->texts($query, $context);
        $phrase = $this->askForPhrase($texts);

        // Сбой модели: план остаётся таким, каким его построили правила.
        if ($phrase === false) {
            return $plans;
        }

        // Модель прямо ответила «товара в вопросе нет», а правила нашли в словах вопроса «товар»: правило приняло слово речи
        // за марку («создай виджет» — «Создай настроение»). Отбор по такому слову снимается, а если без него вопрос ничего не
        // значит, плана нет — чат спросит, что показать, вместо чужих цифр.
        if ($phrase === null) {
            return $this->withoutRuleProduct($plans, $ruleWords, $query, $audience, $previousQuery, $earlierQueries);
        }

        $verified = $this->verified($phrase, $texts);

        if ($verified === null) {
            Log::info('product_phrase_audit', ['verdict' => 'rejected', 'phrase' => $phrase, 'rule_words' => $ruleWords]);

            return $plans;
        }

        if ($ruleWords !== [] && $this->agree($ruleWords, $verified)) {
            return $plans;
        }

        // Переспрос идёт фразой модели целиком, а не выбранными словами: размер фасовки («1,5 л») и короткая марка («RC») — часть названия.
        $cleaned = $this->withoutWords($query, $ruleWords);
        $replanned = $this->planner->planAll(trim($cleaned.' '.$phrase), $audience, $previousQuery, $earlierQueries);
        $newWords = $this->productWordsOf($replanned);

        if ($replanned === [] || ($newWords !== [] && ! $this->agree($newWords, $verified))) {
            Log::info('product_phrase_audit', ['verdict' => 'replan_failed', 'phrase' => $phrase, 'rule_words' => $ruleWords]);

            return $plans;
        }

        Log::info('product_phrase_audit', ['verdict' => 'corrected', 'phrase' => $phrase, 'rule_words' => $ruleWords, 'new_words' => $newWords]);

        return $replanned;
    }

    /**
     * @param  list<QueryPlan>  $plans
     * @param  list<string>  $ruleWords
     * @param  list<string>  $earlierQueries
     * @return list<QueryPlan>
     */
    private function withoutRuleProduct(array $plans, array $ruleWords, string $query, ?Audience $audience, ?string $previousQuery, array $earlierQueries): array
    {
        // Названия в кавычках пользователь назвал сам, это не догадка правил: им модель не перечит.
        if ($ruleWords === [] || preg_match('/«[^»]{2,}»|"[^"]{2,}"/u', $query) === 1) {
            return $plans;
        }

        // Слово стоит там, где называют товар («сколько продали мотоциклов»): модель здесь ошибается, а снятый отбор
        // отвечал бы итогом по всей сети под именем спрошенного товара.
        if ($this->isObjectOfQuestion($query, $ruleWords)) {
            Log::info('product_phrase_audit', ['verdict' => 'product_kept', 'rule_words' => $ruleWords]);

            return $plans;
        }

        $replanned = $this->planner->planAll(trim($this->withoutWords($query, $ruleWords)), $audience, $previousQuery, $earlierQueries);

        if ($replanned !== [] && $this->productWordsOf($replanned) === []) {
            Log::info('product_phrase_audit', ['verdict' => 'product_dropped', 'rule_words' => $ruleWords]);

            return $replanned;
        }

        Log::info('product_phrase_audit', ['verdict' => 'product_dropped_no_plan', 'rule_words' => $ruleWords]);

        return [];
    }

    /**
     * Названо ли слово предметом вопроса: после «продали», «остатки», «маржа по», «цена на», «сколько».
     *
     * @param  list<string>  $words
     */
    private function isObjectOfQuestion(string $query, array $words): bool
    {
        $stems = implode('|', array_map(fn (string $word): string => preg_quote($word, '/'), $words));

        return preg_match(
            '/(?<![\p{L}])(?:продал\p{L}*|продаж\p{L}*|прода[её]тся|продаются|купил\p{L}*|остат\p{L}*|цен[аыуе](?:\s+на)?|стоит|стоят|сколько|выручк\p{L}*(?:\s+по)?|марж\p{L}*(?:\s+по)?|прибыл\p{L}*(?:\s+по)?|закуп\p{L}*|списа\p{L}*|возврат\p{L}*(?:\s+по)?|по|есть\s+ли(?:\s+в\s+продаже)?)\s+(?:'.$stems.')/u',
            $this->normalize($query),
        ) === 1;
    }

    /**
     * Слова отбора по названию товара во всех планах.
     *
     * @param  list<QueryPlan>  $plans
     * @return list<string>
     */
    public function productWordsOf(array $plans): array
    {
        $words = [];

        foreach ($plans as $plan) {
            foreach ((array) ($plan->arguments['filters'] ?? []) as $filter) {
                if (! in_array($filter['column'] ?? null, ['product_name', 'name'], true)) {
                    continue;
                }

                foreach ((array) ($filter['value'] ?? []) as $value) {
                    if (is_string($value) && preg_match('/\p{L}{3,}/u', $value) === 1 && preg_match('/^\d/u', $value) !== 1) {
                        $words[] = $this->normalize($value);
                    }
                }
            }
        }

        return array_values(array_unique($words));
    }

    /**
     * Ссылается ли вопрос на товар из прошлых сообщений: «его», «их», «по ним», «этот», «обе», «такой же».
     *
     * @param  array<int, array{role: string, content: string}>  $context
     */
    private function refersToEarlierProduct(string $query, array $context): bool
    {
        // Контекст приложения не содержит текущего вопроса, но тест и другие вызовы могут его включать: он не в счёт.
        $earlier = array_filter(
            $context,
            fn (array $message): bool => ($message['role'] ?? '') === 'user'
                && trim((string) ($message['content'] ?? '')) !== ''
                && trim((string) $message['content']) !== trim($query),
        );

        if ($earlier === []) {
            return false;
        }

        return preg_match(
            '/(?<![\p{L}])(?:его|её|ее|их|него|неё|нее|ним|ними|них|эти|этих|обе|оба|обеих|обоих|такой\s+же|тот\s+же|те\s+же)(?![\p{L}])/u',
            $this->normalize($query),
        ) === 1;
    }

    /**
     * Стоит ли звать модель, когда план не построен: вопрос должен быть хотя бы из двух слов.
     */
    private function worthAsking(string $query): bool
    {
        return preg_match_all('/\p{L}{3,}/u', $query) >= 2;
    }

    /**
     * Тексты переписки, из которых модель вправе брать слова: текущий вопрос и несколько предыдущих сообщений.
     *
     * @param  array<int, array{role: string, content: string}>  $context
     * @return list<array{role: string, text: string}>
     */
    private function texts(string $query, array $context): array
    {
        $texts = [];

        foreach (array_slice($context, -self::CONTEXT_MESSAGES) as $message) {
            $role = ($message['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $content = (string) ($message['content'] ?? '');

            if (! in_array($message['role'] ?? '', ['user', 'assistant'], true) || trim($content) === '') {
                continue;
            }

            $texts[] = ['role' => $role, 'text' => $role === 'assistant' ? mb_substr($content, 0, self::ANSWER_EXCERPT) : $content];
        }

        // Текущий вопрос — всегда последний, даже если контекст его уже содержит.
        if ($texts === [] || end($texts)['role'] !== 'user' || trim(end($texts)['text']) !== trim($query)) {
            $texts[] = ['role' => 'user', 'text' => $query];
        }

        return $texts;
    }

    /**
     * @param  list<array{role: string, text: string}>  $texts
     * @return string|false|null фраза; null — модель сказала «товара нет»; false — ответа нет или он не разобран
     */
    private function askForPhrase(array $texts): string|false|null
    {
        $dialogue = implode("\n", array_map(
            static fn (array $item): string => ($item['role'] === 'assistant' ? 'Ассистент: ' : 'Пользователь: ').str_replace("\n", ' ', $item['text']),
            $texts,
        ));

        $system = 'Ты разбираешь вопрос сотрудника сети магазинов. Назови ТОВАР (или марку), о котором спрашивает пользователь в ПОСЛЕДНЕМ сообщении. '
            .'Название состоит только из слов самого товара. НЕ включай: глаголы просьбы («посмотри», «покажи», «сравни»), показатели (выручка, продажи, чеки, маржа), '
            .'периоды, магазины, валюту (сомони, рубли), слова «товар», «артикул», «номенклатура». '
            .'Если пользователь ссылается на товар из переписки («эти», «обе», «по ним», «этот артикул»), возьми название оттуда. '
            .'Используй ТОЛЬКО слова, которые есть в тексте переписки: ничего не придумывай, не переводи и не исправляй. '
            .'Если в вопросе нет конкретного товара или марки — верни null. '
            .'Ответ — только JSON без пояснений: {"product": "название"} или {"product": null}.';

        // Рассуждающая модель тратит часть лимита на мысли и при малом лимите отвечает пустотой, поэтому лимит с запасом;
        // пустой ответ повторяется один раз.
        $response = null;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $response = $this->llm->chat(
                    [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $dialogue]],
                    [],
                    ['max_tokens' => 800, 'temperature' => 0],
                );
            } catch (Throwable $e) {
                Log::info('product_phrase_audit', ['verdict' => 'llm_unavailable', 'error' => mb_substr($e->getMessage(), 0, 120)]);

                return false;
            }

            if (trim((string) $response->content) !== '') {
                break;
            }
        }

        if ($response === null) {
            return false;
        }

        if (preg_match('/\{.*?\}/su', (string) $response->content, $json) !== 1) {
            Log::info('product_phrase_audit', ['verdict' => 'unparsed', 'reply' => mb_substr((string) $response->content, 0, 160)]);

            return false;
        }

        $decoded = json_decode($json[0], true);

        if (! is_array($decoded) || ! array_key_exists('product', $decoded)) {
            return false;
        }

        // Явное «товара нет» — null; всё непонятное (не строка, слишком длинное) — сбой, а не вердикт.
        if ($decoded['product'] === null) {
            return null;
        }

        if (! is_string($decoded['product'])) {
            return false;
        }

        $phrase = (string) preg_replace('/^[\s\0"«»]+|[\s\0"«»]+$/u', '', $decoded['product']);

        if ($phrase === '' || strtolower($phrase) === 'null') {
            return null;
        }

        return mb_strlen($phrase) > 80 || preg_match_all('/\S+/u', $phrase) > 6 ? false : $phrase;
    }

    /**
     * Фраза, прошедшая оба рубежа: слова из переписки и товар из справочника. Возвращает слова отбора или null.
     *
     * @param  list<array{role: string, text: string}>  $texts
     * @return list<string>|null
     */
    private function verified(string $phrase, array $texts): ?array
    {
        $tokens = [];

        foreach ($texts as $item) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $this->normalize($item['text']), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                $tokens[] = $token;
            }
        }

        $words = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', $this->normalize($phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word) < 3) {
                continue;
            }

            $supported = false;

            foreach ($tokens as $token) {
                if ($this->related($word, $token)) {
                    $supported = true;

                    break;
                }
            }

            if (! $supported) {
                return null;
            }

            $words[] = $word;
        }

        if ($words === []) {
            return null;
        }

        $resolved = $this->planner->resolvedProductWords(implode(' ', $words));

        return $resolved === [] ? null : $words;
    }

    /**
     * Совпадают ли отбор правил и фраза модели: каждое слово одной стороны имеет родственное слово в другой хотя бы с одной стороны.
     *
     * @param  list<string>  $ruleWords
     * @param  list<string>  $phraseWords
     */
    private function agree(array $ruleWords, array $phraseWords): bool
    {
        foreach ($ruleWords as $rule) {
            foreach ($phraseWords as $word) {
                if ($this->related($rule, $word)) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * Слова одного корня: общее начало не короче трёх букв и не короче трёх четвертей меньшего слова.
     */
    private function related(string $a, string $b): bool
    {
        $limit = min(mb_strlen($a), mb_strlen($b));
        $common = 0;

        while ($common < $limit && mb_substr($a, $common, 1) === mb_substr($b, $common, 1)) {
            $common++;
        }

        return $common >= 3 && $common >= (int) floor($limit * 0.75);
    }

    /**
     * Вопрос без слов, которые правила приняли за товар.
     *
     * @param  list<string>  $words
     */
    private function withoutWords(string $query, array $words): string
    {
        if ($words === []) {
            return $query;
        }

        return (string) preg_replace_callback('/[\p{L}\p{N}]+/u', function (array $match) use ($words): string {
            $token = $this->normalize($match[0]);

            foreach ($words as $word) {
                if (str_starts_with($token, $word) || str_starts_with($word, $token) && mb_strlen($token) >= 3) {
                    return '';
                }
            }

            return $match[0];
        }, $query);
    }

    private function normalize(string $text): string
    {
        return str_replace('ё', 'е', mb_strtolower($text));
    }
}
