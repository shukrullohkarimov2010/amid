<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\ChatMessage;
use App\Models\Conversation;

/**
 * Команды управления виджетами: «убери график», «верни парето».
 *
 * Разбирает и исполняет код, а не модель. Это интерфейсное действие, а не
 * вопрос к данным: модели здесь нечего добавить, а её ответ мог бы «убрать»
 * виджет только словами, оставив его на экране. И слово «удали» не должно
 * доходить до защиты от запросов на запись — иначе просьба спрятать график
 * читалась бы как просьба стереть данные и получала отказ.
 *
 * Грамматика узкая намеренно. Сообщение считается командой, только если оно
 * начинается с глагола убрать или вернуть, а всё остальное в нём — названия
 * виджетов и служебные слова. Любое незнакомое слово («убери график и покажи
 * выручку за июль») — и сообщение идёт обычным путём к агенту: лучше не понять
 * команду, чем принять вопрос о данных за приказ спрятать виджет.
 *
 * Состояние живёт в самом сообщении: виджеты, что остались на экране, и те,
 * что убраны. Отдельной таблицы нет — история переписки остаётся единственным
 * источником правды, и после перезагрузки страницы панель выглядит так же.
 */
final class WidgetCommands
{
    /** Команда длиннее этого — уже рассказ, а не приказ. */
    private const MAX_LENGTH = 160;

    /** Сколько названий показывается в ответе списком. */
    private const LIST_LIMIT = 6;

    private const REMOVE = '/^(?:убер\w*|убр\w*|убир\w*|удал\w*|скро\w*|скры\w*|спряч\w*|прибер\w*|выкин\w*|сотр\w*|не показыв\w*)\b\s*(.*)$/u';

    private const RESTORE = '/^(?:(?:верн\w*|восстанов\w*)|(?:показ\w*|включ\w*)\s+(?=обратно|снова|опять|заново))\b\s*(.*)$/u';

    /** Слова перед глаголом: «пожалуйста, убери», «давай уберём». */
    private const FILLERS = ['пожалуйста', 'ну', 'а', 'и', 'давай', 'давайте', 'можешь', 'можете', 'можно', 'мне', 'теперь', 'тогда', 'слушай', 'нужно', 'надо', 'хочу', 'еще', 'ещё', 'так', 'вот'];

    /** Служебные слова: сами ничего не называют. */
    private const STOP = [
        'весь', 'этот', 'эту', 'это', 'эти', 'этого', 'эта', 'из', 'в', 'на', 'с', 'со', 'ответа', 'ответ', 'экрана', 'экран',
        'пожалуйста', 'мне', 'его', 'ее', 'её', 'их', 'оттуда', 'там', 'тут', 'здесь', 'сейчас', 'последнего', 'последний',
        'последнюю', 'ненужные', 'ненужный', 'лишние', 'лишний', 'лишнюю', 'лишнее', 'ещё', 'еще', 'пока', 'тоже', 'также',
        'обратно', 'снова', 'опять', 'заново', 'вот', 'он', 'она', 'оно', 'они', 'не', 'нужен', 'нужна', 'нужны', 'нужно',
        'больше', 'вообще', 'совсем', 'мой', 'наш', 'поменьше', 'который', 'которая', 'которые', 'по', 'а', 'же', 'ка',
    ];

    /** Слова «всё» и его формы: команда ко всей панели или всей группе. */
    private const ALL_WORDS = ['все', 'всё', 'всех', 'всю', 'всего'];

    /**
     * Общие названия: что называет читатель, не зная имени виджета.
     * Значение — группа, из которой выбираются кандидаты.
     */
    private const GENERIC = [
        'график' => 'charts', 'диаграмм' => 'charts', 'таблиц' => 'tables', 'карточк' => 'numbers',
        'показател' => 'numbers', 'шкал' => 'meters', 'виджет' => 'all', 'блок' => 'all', 'панел' => 'all', 'элемент' => 'all',
    ];

    /** В команде есть слово «виджет», «график», «таблица»: значит, речь о панели. */
    private const NAMES_A_WIDGET = '/(?:^|\s)(?:виджет|график|диаграмм|таблиц|карточк|шкал|блок|панел|элемент)/u';

    /** Слова просьбы о данных: рядом с ними «убери» — часть вопроса, а не приказ. */
    private const DATA_REQUEST = '/^(?:покаж|показ|рассчита|посчита|сравн|найд|дай|выведи|построй|сделай|расскаж|добавь|замени|измени|подсчита|вычисл|сколько|какой|какая|какие|что|почему|когда|где)/u';

    /** Формы множественного числа: команда относится ко всей группе. */
    private const PLURAL = '/^(?:графики|графиков|диаграммы|диаграмм|таблицы|таблиц|карточки|карточек|виджеты|виджетов|блоки|блоков|шкалы|шкал|показатели|показателей|элементы|элементов)$/u';

    /** Обычные графики на Chart.js: их и имеют в виду, когда говорят «убери график». */
    private const PRIMARY_CHARTS = ['line', 'area', 'stepped', 'bar', 'hbar', 'grouped-bar', 'stacked-bar', 'mixed-bar-line', 'doughnut', 'pie', 'polar-area', 'radar'];

    private const TABLES = ['table', 'heat-table', 'summary-table', 'delta-table'];

    private const NUMBERS = ['kpi', 'kpi-delta', 'kpi-sparkline', 'trend-badge', 'stat-summary', 'momentum', 'extremes', 'range', 'comparison', 'gauge', 'progress'];

    /**
     * Имена конкретных виджетов: основы слов, как их произносят.
     *
     * @var array<string, list<string>>
     */
    private const TYPE_STEMS = [
        'pareto' => ['парето', '80/20'],
        'concentration' => ['концентрац', 'херфиндал'],
        'treemap' => ['структур', 'плитк', 'тримап', 'treemap'],
        'histogram' => ['гистограмм', 'распределени'],
        'outliers' => ['выброс'],
        'quadrant' => ['квадрант', 'матриц'],
        'heatmap' => ['тепловая карт', 'карт ассортимент', 'карту ассортимент', 'карта ассортимент', 'xyz', 'ассортимент'],
        'calendar-heatmap' => ['календар'],
        'small-multiples' => ['по отдельност', 'фасет', 'мини график'],
        'delta-table' => ['период к период', 'изменени'],
        'slope' => ['наклон', 'былостало'],
        'comparison' => ['былостало'],
        'stat-summary' => ['сводк'],
        'summary-table' => ['сводк', 'по группам', 'по причинам', 'причин'],
        'correlation' => ['корреляц', 'связь показател', 'связи показател'],
        'bullet' => ['против среднего', 'сравнение со средним'],
        'diverging-bar' => ['отклонени', 'от среднего'],
        'boxplot' => ['ящик', 'усами', 'разброс значений'],
        'abc-classes' => ['abc класс', 'классы abc', 'abc'],
        'contribution-waterfall' => ['водопад', 'складывается итог'],
        'waterfall' => ['водопад', 'вклад'],
        'lorenz' => ['лоренц', 'неравенств', 'джини'],
        'momentum' => ['последний период', 'последнего период'],
        'extremes' => ['лучший', 'худший', 'лучшего', 'худшего'],
        'trend-line' => ['линия тренда', 'линию тренда', 'тренд'],
        'moving-average' => ['скользящ', 'сглаженн'],
        'growth-bars' => ['прирост'],
        'cumulative' => ['накопленн', 'нарастающ'],
        'weekday-profile' => ['дням недели', 'дни недели', 'день недели', 'по дням'],
        'kpi' => ['kpi', 'кпи'],
        'kpi-delta' => ['kpi', 'кпи'],
        'kpi-sparkline' => ['kpi', 'кпи'],
        // «Динамика» — слово и графика по датам: «убери график динамики»
        // не должно убирать значок.
        'trend-badge' => ['значок'],
        'gauge' => ['полукруг', 'спидометр', 'gauge'],
        'progress' => ['полоск', 'прогресс'],
        'funnel' => ['воронк'],
        'range' => ['диапазон', 'мин макс'],
        'heat-table' => ['все показатели', 'всех показателей', 'все значения', 'всех значений'],
        'top-list' => ['лидер', 'рейтинг', 'топ'],
        'share-bar' => ['доли', 'полоса долей', 'полосу долей'],
        'doughnut' => ['кольц', 'пончик'],
        'pie' => ['круг'],
        'bubble' => ['пузыр'],
        'line' => ['линейн'],
        'area' => ['област'],
        'bar' => ['столбц', 'столбик'],
        'hbar' => ['столбц', 'столбик'],
        'empty' => ['пуст'],
    ];

    /**
     * Разобрать сообщение и, если это команда, исполнить над последними виджетами беседы.
     *
     * @return array{reply: string, widgets: list<array<string, mixed>>, hidden: list<array<string, mixed>>, changed: bool}|null
     */
    public function handle(Conversation $conversation, string $query): ?array
    {
        $text = $this->normalize($query);

        if ($text === '' || mb_strlen($text) > self::MAX_LENGTH) {
            return null;
        }

        [$action, $rest] = $this->split($text);

        if ($action === null) {
            return null;
        }

        [$visible, $hidden] = $this->state($conversation);

        $pool = $action === 'remove' ? $visible : $hidden;
        $known = $this->titleStems([...$visible, ...$hidden]);
        $phrases = $this->phrases($rest);
        $picked = [];
        $ambiguous = [];

        if ($phrases === []) {
            // «Убери» без названия — спрашивать надо, а не гадать.
            return $this->ask($action, $visible, $hidden, $visible);
        }

        $unknown = [];

        foreach ($phrases as $phrase) {
            $resolved = $this->resolve($phrase, $pool, $known);

            if ($resolved === null) {
                // Ни слова из словаря, ни из названий: это не команда.
                return null;
            }

            if (($resolved['unknown'] ?? []) !== []) {
                $unknown = [...$unknown, ...$resolved['unknown']];

                continue;
            }

            if ($resolved['ambiguous'] !== []) {
                $ambiguous = [...$ambiguous, ...$resolved['ambiguous']];

                continue;
            }

            $picked = [...$picked, ...$resolved['indexes']];
        }

        $picked = array_values(array_unique($picked));

        if ($unknown !== []) {
            // «Убери график и покажи выручку» — вопрос, он идёт к агенту.
            // А «убери виджет …» с названием, которое не сопоставилось, — это
            // команда: агент ответил бы на неё «я не понял», оставив виджет
            // на месте, а читатель решил бы, что чат его не слышит.
            if ($this->asksForData($unknown) || preg_match(self::NAMES_A_WIDGET, $rest) !== 1) {
                return null;
            }

            if ($picked === []) {
                return $this->nothingFound($action, $visible, $hidden);
            }
        }

        if ($picked === [] && $ambiguous !== []) {
            return $this->ask($action, $visible, $hidden, array_map(static fn (int $index): array => $pool[$index], array_values(array_unique($ambiguous))));
        }

        if ($picked === []) {
            return $this->nothingFound($action, $visible, $hidden);
        }

        return $this->apply($action, $visible, $hidden, $picked);
    }

    /**
     * Последнее состояние панели: что на экране и что убрано.
     *
     * Берётся ответ, у которого есть виджеты или убранные виджеты, а не просто
     * последний: реплика «привет» между ними виджетов не имеет, но панель
     * по-прежнему показывает прошлый ответ.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function state(Conversation $conversation): array
    {
        $messages = $conversation->messages()
            ->where('role', 'assistant')
            ->reorder()
            ->latest('id')
            ->limit(30)
            ->get();

        /** @var ChatMessage $message */
        foreach ($messages as $message) {
            $meta = is_array($message->meta) ? $message->meta : [];
            $widgets = is_array($meta['widgets'] ?? null) ? array_values($meta['widgets']) : [];
            $hidden = is_array($meta['widgets_hidden'] ?? null) ? array_values($meta['widgets_hidden']) : [];

            if ($widgets !== [] || $hidden !== []) {
                return [$widgets, $hidden];
            }
        }

        return [[], []];
    }

    /**
     * Приведение к виду для сравнения: строчные, «ё» как «е», без знаков.
     */
    private function normalize(string $query): string
    {
        $text = mb_strtolower(trim($query));
        $text = str_replace('ё', 'е', $text);
        // «Было и стало» — название, и союз внутри него не должен резать фразу.
        $text = str_replace('было и стало', 'былостало', $text);
        $text = preg_replace('/[,;]+/u', ' и ', $text) ?? $text;
        $text = preg_replace('/[^\p{L}\p{N}\/]+/u', ' ', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * Глагол в начале и остаток после него.
     *
     * @return array{0: 'remove'|'restore'|null, 1: string}
     */
    private function split(string $text): array
    {
        $words = explode(' ', $text);

        while ($words !== [] && in_array($words[0], array_map(static fn (string $word): string => str_replace('ё', 'е', $word), self::FILLERS), true)) {
            array_shift($words);
        }

        $text = implode(' ', $words);

        if (preg_match(self::REMOVE, $text, $match) === 1) {
            return ['remove', $match[1]];
        }

        if (preg_match(self::RESTORE, $text, $match) === 1) {
            return ['restore', $match[1]];
        }

        return [null, ''];
    }

    /**
     * @param  list<string>  $unknown
     */
    private function asksForData(array $unknown): bool
    {
        foreach ($unknown as $token) {
            if (preg_match(self::DATA_REQUEST, $token) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Части команды по союзу «и»: «парето и гистограмму» — два виджета.
     *
     * @return list<string>
     */
    private function phrases(string $rest): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split('/\s(?:и|плюс)\s|^и\s/u', $rest) ?: []),
            static fn (string $phrase): bool => $phrase !== '' && ! in_array($phrase, self::STOP, true),
        ));
    }

    /**
     * Основы значимых слов из названий виджетов.
     *
     * @param  list<array<string, mixed>>  $widgets
     * @return array<string, true>
     */
    private function titleStems(array $widgets): array
    {
        $stems = [];

        foreach ($widgets as $widget) {
            foreach ($this->titleTokens($widget) as $token) {
                $stems[$this->stem($token)] = true;
            }
        }

        return $stems;
    }

    /**
     * @param  array<string, mixed>  $widget
     * @return list<string>
     */
    private function titleTokens(array $widget): array
    {
        $title = $this->normalize((string) ($widget['title'] ?? ''));

        return array_values(array_filter(
            explode(' ', $title),
            // От двух букв: в названии бывает служебное слово вроде «avg», и
            // читатель, назвавший виджет его полным заголовком, не должен
            // остаться непонятым из-за трёх букв.
            static fn (string $token): bool => mb_strlen($token) >= 2,
        ));
    }

    private function stem(string $token): string
    {
        return mb_substr($token, 0, 5);
    }

    /**
     * Какие виджеты называет часть команды.
     *
     * Возвращает null, если в ней есть слово, которого не знает ни словарь,
     * ни названия виджетов, — тогда это не команда.
     *
     * @param  list<array<string, mixed>>  $pool
     * @param  array<string, true>  $known
     * @return array{indexes: list<int>, ambiguous: list<int>}|null
     */
    private function resolve(string $phrase, array $pool, array $known): ?array
    {
        $left = ' '.$phrase.' ';
        $typeCredit = [];
        $groups = [];
        $plural = false;
        $every = false;

        // Сначала длинные основы: «все показатели» — название таблицы, а не
        // «все» плюс «показатели».
        $stems = [];

        foreach (self::TYPE_STEMS as $type => $list) {
            foreach ($list as $stem) {
                $stems[$stem][] = $type;
            }
        }

        uksort($stems, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($stems as $stem => $types) {
            $pattern = '/(?<=\s)'.preg_quote($stem, '/').'\S*(?=\s)/u';

            if (preg_match_all($pattern, $left, $found) > 0) {
                foreach ($types as $type) {
                    $typeCredit[$type] = ($typeCredit[$type] ?? 0) + 10;
                }

                $left = preg_replace($pattern, ' ', $left) ?? $left;
            }
        }

        foreach (self::GENERIC as $stem => $group) {
            $pattern = '/(?<=\s)'.preg_quote($stem, '/').'\S*(?=\s)/u';

            if (preg_match_all($pattern, $left, $found) > 0) {
                $groups[$group] = true;

                foreach ($found[0] as $word) {
                    $plural = $plural || preg_match(self::PLURAL, $word) === 1;
                }

                $left = preg_replace($pattern, ' ', $left) ?? $left;
            }
        }

        $titleTokens = [];
        $unknown = [];

        foreach (preg_split('/\s+/u', trim($left)) ?: [] as $token) {
            if ($token === '') {
                continue;
            }

            if (in_array($token, self::ALL_WORDS, true)) {
                $every = true;

                continue;
            }

            if (in_array($token, self::STOP, true) || ctype_digit($token)) {
                continue;
            }

            if (isset($known[$this->stem($token)])) {
                $titleTokens[] = $this->stem($token);

                continue;
            }

            $unknown[] = $token;
        }

        // Слова, которых нет ни в словаре, ни в названиях виджетов. Решает
        // вызывающий: это может быть вопрос о данных, а может — название, которое
        // не удалось сопоставить.
        if ($unknown !== []) {
            return ['indexes' => [], 'ambiguous' => [], 'unknown' => $unknown];
        }

        if ($typeCredit === [] && $groups === [] && $titleTokens === [] && ! $every) {
            return null;
        }

        return $this->pick($pool, $typeCredit, array_keys($groups), $plural, $every, $titleTokens);
    }

    /**
     * Выбор виджетов по очкам: имя типа весомее общего слова, слово из названия
     * различает виджеты одного типа.
     *
     * @param  list<array<string, mixed>>  $pool
     * @param  array<string, int>  $typeCredit
     * @param  list<string>  $groups
     * @param  list<string>  $titleTokens
     * @return array{indexes: list<int>, ambiguous: list<int>}
     */
    private function pick(array $pool, array $typeCredit, array $groups, bool $plural, bool $every, array $titleTokens): array
    {
        $scores = [];

        foreach ($pool as $index => $widget) {
            $type = (string) ($widget['type'] ?? '');
            $score = $typeCredit[$type] ?? 0;
            $inGroup = false;

            foreach ($groups as $group) {
                $inGroup = $inGroup || $this->inGroup($group, $type, $plural);
            }

            if ($inGroup) {
                $score += 4;
            }

            $stems = array_map(fn (string $token): string => $this->stem($token), $this->titleTokens($widget));
            $hits = count(array_intersect($titleTokens, $stems));
            $score += $hits * 3;

            // Названное словом из заголовка, а не типом или группой, — только
            // если есть с чем сравнивать: одно слово из заголовка «Выручка»
            // совпало бы со всеми виджетами про выручку.
            if ($score > 0) {
                $scores[$index] = ['score' => $score, 'hits' => $hits];
            }
        }

        // «Убери всё» без уточнений — вся панель; «убери все графики» — вся группа.
        if ($every && $typeCredit === [] && $groups === [] && $titleTokens === []) {
            return ['indexes' => array_keys($pool), 'ambiguous' => []];
        }

        if ($scores === []) {
            return ['indexes' => [], 'ambiguous' => []];
        }

        $top = max(array_column($scores, 'score'));
        $best = array_keys(array_filter($scores, static fn (array $row): bool => $row['score'] === $top));

        // Название конкретного типа или слово из заголовка — точное указание.
        $explicit = $typeCredit !== [] || $titleTokens !== [];

        if ($plural || $every) {
            // Множественное число — вся группа; со словом из заголовка — то из неё, что названо.
            $chosen = $titleTokens !== []
                ? array_keys(array_filter($scores, static fn (array $row): bool => $row['hits'] > 0))
                : array_keys($scores);

            return ['indexes' => array_values($chosen), 'ambiguous' => []];
        }

        if (count($best) === 1) {
            return ['indexes' => [$best[0]], 'ambiguous' => []];
        }

        // Несколько виджетов одного типа, названного по имени, — «убери карточки»
        // не сказано, значит спрашиваем; а «убери парето» при двух парето — оба.
        if ($explicit && $this->sameType($pool, $best) && $typeCredit !== []) {
            return ['indexes' => $best, 'ambiguous' => []];
        }

        return ['indexes' => [], 'ambiguous' => $best];
    }

    private function inGroup(string $group, string $type, bool $plural): bool
    {
        return match ($group) {
            'all' => true,
            // «Убери график» — это обычный график; «убери графики» — любой рисунок.
            'charts' => $plural
                ? ! in_array($type, [...self::TABLES, ...self::NUMBERS], true)
                : in_array($type, self::PRIMARY_CHARTS, true),
            'tables' => in_array($type, self::TABLES, true),
            'numbers' => in_array($type, self::NUMBERS, true),
            'meters' => in_array($type, ['gauge', 'progress'], true),
            default => false,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $pool
     * @param  list<int>  $indexes
     */
    private function sameType(array $pool, array $indexes): bool
    {
        return count(array_unique(array_map(static fn (int $index): string => (string) ($pool[$index]['type'] ?? ''), $indexes))) === 1;
    }

    /**
     * Применить команду: перенести выбранные виджеты между «на экране» и «убраны».
     *
     * @param  list<array<string, mixed>>  $visible
     * @param  list<array<string, mixed>>  $hidden
     * @param  list<int>  $picked
     * @return array{reply: string, widgets: list<array<string, mixed>>, hidden: list<array<string, mixed>>, changed: bool}
     */
    private function apply(string $action, array $visible, array $hidden, array $picked): array
    {
        $source = $action === 'remove' ? $visible : $hidden;
        $moved = array_map(static fn (int $index): array => $source[$index], $picked);
        $rest = array_values(array_filter($source, static fn (array $widget, int $index): bool => ! in_array($index, $picked, true), ARRAY_FILTER_USE_BOTH));

        $widgets = $action === 'remove' ? $rest : [...$visible, ...$moved];
        $nowHidden = $action === 'remove' ? [...$hidden, ...$moved] : $rest;

        $names = $this->names($moved);
        $count = count($moved);

        $reply = $action === 'remove'
            ? sprintf('Убрал %s: %s.', $count === 1 ? 'виджет' : $count.' '.$this->plural($count, ['виджет', 'виджета', 'виджетов']), $names)
            : sprintf('Вернул %s: %s.', $count === 1 ? 'виджет' : $count.' '.$this->plural($count, ['виджет', 'виджета', 'виджетов']), $names);

        if ($action === 'remove') {
            $reply .= $widgets === []
                ? ' На экране больше ничего нет. Вернуть можно фразой «верни всё».'
                : sprintf(' Осталось %d. Вернуть можно фразой «верни %s».', count($widgets), $count === 1 ? 'этот виджет' : 'виджеты');
        } else {
            $reply .= sprintf(' На экране теперь %d.', count($widgets));
        }

        return ['reply' => $reply, 'widgets' => $widgets, 'hidden' => $nowHidden, 'changed' => true];
    }

    /**
     * Вопрос вместо действия: неясно, какой виджет имелся в виду.
     *
     * @param  list<array<string, mixed>>  $visible
     * @param  list<array<string, mixed>>  $hidden
     * @param  list<array<string, mixed>>  $options
     * @return array{reply: string, widgets: list<array<string, mixed>>, hidden: list<array<string, mixed>>, changed: bool}
     */
    private function ask(string $action, array $visible, array $hidden, array $options): array
    {
        $verb = $action === 'remove' ? 'убрать' : 'вернуть';
        $pool = $action === 'remove' ? $visible : $hidden;

        if ($pool === []) {
            return $this->nothingFound($action, $visible, $hidden);
        }

        $options = $options === [] ? $pool : $options;
        $shown = array_slice($options, 0, self::LIST_LIMIT);
        $more = count($options) - count($shown);

        return [
            'reply' => sprintf(
                'Уточните, какой виджет %s: %s%s.',
                $verb,
                $this->names($shown),
                $more > 0 ? sprintf(' и ещё %d', $more) : '',
            ),
            'widgets' => $visible,
            'hidden' => $hidden,
            'changed' => false,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $visible
     * @param  list<array<string, mixed>>  $hidden
     * @return array{reply: string, widgets: list<array<string, mixed>>, hidden: list<array<string, mixed>>, changed: bool}
     */
    private function nothingFound(string $action, array $visible, array $hidden): array
    {
        if ($action === 'remove') {
            $reply = $visible === []
                ? 'На экране сейчас нет виджетов, которые можно убрать.'
                : 'Такого виджета на экране нет. Сейчас показаны: '.$this->names(array_slice($visible, 0, self::LIST_LIMIT))
                    .(count($visible) > self::LIST_LIMIT ? sprintf(' и ещё %d', count($visible) - self::LIST_LIMIT) : '').'.';
        } else {
            $reply = $hidden === []
                ? 'Убранных виджетов нет — возвращать нечего.'
                : 'Такого убранного виджета нет. Убраны: '.$this->names(array_slice($hidden, 0, self::LIST_LIMIT))
                    .(count($hidden) > self::LIST_LIMIT ? sprintf(' и ещё %d', count($hidden) - self::LIST_LIMIT) : '').'.';
        }

        return ['reply' => $reply, 'widgets' => $visible, 'hidden' => $hidden, 'changed' => false];
    }

    /**
     * @param  list<array<string, mixed>>  $widgets
     */
    private function names(array $widgets): string
    {
        return implode(', ', array_map(
            static fn (array $widget): string => '«'.(string) ($widget['title'] ?? $widget['type'] ?? 'виджет').'»',
            $widgets,
        ));
    }

    /**
     * @param  array{0: string, 1: string, 2: string}  $forms
     */
    private function plural(int $count, array $forms): string
    {
        $tail = $count % 100;

        if ($tail >= 11 && $tail <= 19) {
            return $forms[2];
        }

        return match ($count % 10) {
            1 => $forms[0],
            2, 3, 4 => $forms[1],
            default => $forms[2],
        };
    }
}
