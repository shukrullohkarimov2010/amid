<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Contracts\LLMDriver;
use App\Enums\FinishReason;
use App\Models\Dashboard;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Дашборд по описанию: «собери дашборд по продажам магазина 5 за месяц».
 *
 * Модель только предлагает состав виджетов, и верить ей на слово нельзя. Каждое предложение проходит те же рубежи, что
 * виджет из формы: показатель и разрез — только из каталога, открытого роли; название магазина и категории
 * приводится к записи данных (FilterNames) и отклоняется, если такой записи нет; спецификацию проверяет WidgetSpec.
 * Затем виджет выполняется тем же инструментом, что отвечает в чате, под правами автора. Пустой результат чинится
 * один раз — период расширяется до 90 дней, и это сказано в заметках; виджет без данных, без прав или с устаревшей
 * спецификацией в дашборд не попадает, а причина называется. Если модели нет, она ответила мусором или ни один её
 * виджет не прошёл проверку, берётся стандартный набор: он собран кодом из того же каталога и проходит ту же проверку.
 *
 * Числа здесь не хранятся: дашборд хранит спецификации и пересчитывает их при каждом открытии.
 */
final class DashboardDesigner
{
    /** Сколько виджетов берётся из предложения модели. */
    private const MAX_WIDGETS = 8;

    /** Период, до которого расширяется виджет без данных. */
    private const WIDER_PERIOD = 'last_90_days';

    /** Слова вопроса → именованный период. Порядок важен: более конкретное раньше. */
    private const PERIOD_WORDS = [
        'last_quarter' => '/прошл\p{L}*\s+квартал/u',
        'this_quarter' => '/(?:этот|текущ\p{L}*)\s+квартал/u',
        'last_month' => '/прошл\p{L}*\s+месяц|за\s+прошл\p{L}*\s+месяц/u',
        'this_month' => '/(?:этот|текущ\p{L}*)\s+месяц|с\s+начала\s+месяца/u',
        'last_week' => '/прошл\p{L}*\s+недел/u',
        'this_week' => '/(?:эт[ау]|текущ\p{L}*)\s+недел/u',
        'yesterday' => '/(?<![\p{L}])вчера/u',
        'today' => '/(?<![\p{L}])сегодня/u',
        'last_12_months' => '/12\s+месяцев|за\s+год|последн\p{L}*\s+год/u',
        'last_90_days' => '/квартал|90\s+дней|3\s+месяц|три\s+месяца/u',
        'last_7_days' => '/недел|7\s+дней|семь\s+дней/u',
        'last_30_days' => '/месяц|30\s+дней/u',
    ];

    public function __construct(
        private readonly QuerySpecBuilder $builder,
        private readonly WidgetSpec $specs,
        private readonly WidgetSpecRunner $runner,
        private readonly MeasureCatalog $catalog,
        private readonly DashboardVersioner $versioner,
        private readonly AnalyticsSchema $schema,
        private readonly LLMDriver $llm,
    ) {}

    /**
     * @throws \InvalidArgumentException текст ошибки — по-русски, его можно показать пользователю
     */
    public function design(string $request, User $user): DashboardDesign
    {
        $request = trim(preg_replace('/\s+/u', ' ', $request) ?? '');

        if (mb_strlen($request) < 3) {
            throw new \InvalidArgumentException('Опишите, что нужно увидеть в дашборде: например «продажи по магазинам и категориям за месяц».');
        }

        if (mb_strlen($request) > 800) {
            throw new \InvalidArgumentException('Описание слишком длинное: не больше 800 знаков.');
        }

        if (! $this->catalog->canQuery($user)) {
            throw new \InvalidArgumentException('Ваша роль не открывает аналитику продаж, поэтому собрать дашборд нельзя.');
        }

        $notes = [];
        $title = null;
        $widgets = [];
        $source = DashboardDesign::SOURCE_MODEL;
        $proposal = $this->askModel($request, $user);

        if ($proposal !== null) {
            $title = $proposal['title'];
            $widgets = $this->verified($proposal['widgets'], $user, $notes);
        }

        if ($widgets === []) {
            $source = DashboardDesign::SOURCE_TEMPLATE;

            if ($proposal !== null) {
                $notes[] = 'Ни один виджет из предложения модели не прошёл проверку, поэтому взят стандартный набор.';
            }

            $standard = $this->template($request);

            if ($standard === []) {
                throw new \InvalidArgumentException('Не поняла, какие данные показать. Назовите тему, например: продажи, маржа, чеки, остатки, магазин или категория.');
            }

            $widgets = $this->verified($standard, $user, $notes);
        }

        if ($widgets === []) {
            throw new \InvalidArgumentException('Не удалось собрать ни одного виджета с данными. '.implode(' ', array_slice($notes, 0, 3)));
        }

        return new DashboardDesign($this->titleFor($request, $title), $widgets, $notes, $source);
    }

    /**
     * Завести дашборд из проверенного состава: он сразу версия 1 и принадлежит автору.
     */
    public function create(DashboardDesign $design, User $owner): Dashboard
    {
        return $this->versioner->create(
            $owner,
            $design->title,
            null,
            $design->widgets,
            $design->source === DashboardDesign::SOURCE_MODEL ? 'Собран по описанию (предложение модели, проверено кодом)' : 'Собран по описанию (стандартный набор)',
        );
    }

    /**
     * Спросить модель. Любой сбой — null: дальше работает стандартный набор.
     *
     * @return array{title: ?string, widgets: list<array<string, mixed>>}|null
     */
    private function askModel(string $request, User $user): ?array
    {
        try {
            $response = $this->llm->chat(
                [['role' => 'system', 'content' => $this->instructions($user)], ['role' => 'user', 'content' => $request]],
                [],
                ['max_tokens' => 1500, 'temperature' => 0],
            );
        } catch (Throwable $e) {
            Log::info('dashboard_designer', ['verdict' => 'llm_unavailable', 'error' => mb_substr($e->getMessage(), 0, 120)]);

            return null;
        }

        if ($response->finishReason === FinishReason::Error || trim($response->content) === '') {
            Log::info('dashboard_designer', ['verdict' => 'llm_empty']);

            return null;
        }

        if (preg_match('/\{.*\}/su', $response->content, $json) !== 1) {
            Log::info('dashboard_designer', ['verdict' => 'unparsed']);

            return null;
        }

        $decoded = json_decode($json[0], true);

        if (! is_array($decoded) || ! is_array($decoded['widgets'] ?? null) || ! array_is_list($decoded['widgets'])) {
            Log::info('dashboard_designer', ['verdict' => 'bad_shape']);

            return null;
        }

        $title = isset($decoded['title']) && is_string($decoded['title']) ? trim($decoded['title']) : null;

        return [
            'title' => $title !== null && $title !== '' ? mb_substr($title, 0, 120) : null,
            'widgets' => array_values(array_filter(array_slice($decoded['widgets'], 0, self::MAX_WIDGETS), 'is_array')),
        ];
    }

    private function instructions(User $user): string
    {
        $measures = [];

        foreach ($this->catalog->measuresFor($user) as $table => $group) {
            foreach ($group['measures'] as $key => $label) {
                $measures[] = $table.':'.$key.' — '.$label;
            }
        }

        $dimensions = [];

        foreach (array_keys(MeasureCatalog::TABLES) as $table) {
            $dimensions[] = $table.': '.implode(', ', array_keys($this->catalog->dimensionsFor($table)));
        }

        return 'Ты помогаешь собрать дашборд по данным сети магазинов. Верни ТОЛЬКО JSON без пояснений: '
            .'{"title": "название дашборда", "widgets": [{"title": "...", "measure": "таблица:показатель", "dimension": "разрез или null", '
            .'"period": "ключ периода или null", "store": "магазин, как назван в просьбе, или null", "category": "категория, как названа в просьбе, или null", '
            .'"limit": число или null, "order_direction": "desc|asc", "chart_type": "auto|bar|hbar|line|pie|doughnut|kpi|table"}]}. '
            .'От 3 до '.self::MAX_WIDGETS.' виджетов: числа-карточки (без разреза) и разрезы, которые нужны просьбе. Показатель — только из списка: '
            .implode('; ', $measures).'. Разрезы по таблицам: '.implode('; ', $dimensions).'. Ключи периода: '
            .implode(', ', array_keys(WidgetSpec::PERIOD_LABELS)).'. Магазин и категорию указывай только если они названы в просьбе, словами из просьбы; '
            .'ничего не выдумывай. Все показатели одного виджета — из одной таблицы. Для динамики бери разрез day, week или month и chart_type line. '
            .'Если просьба не о продажах и остатках — верни {"widgets": []}.';
    }

    /**
     * Проверить предложения кодом и выполнить: в дашборд идут только виджеты, прошедшие всё.
     *
     * @param  list<array<string, mixed>>  $proposals
     * @param  list<string>  $notes
     * @return list<array{title: string, tool: string, arguments: array<string, mixed>, chart_type: string}>
     */
    private function verified(array $proposals, User $user, array &$notes): array
    {
        $accepted = [];
        $seen = [];

        foreach ($proposals as $proposal) {
            $label = is_string($proposal['title'] ?? null) && trim($proposal['title']) !== '' ? '«'.trim($proposal['title']).'»' : 'Виджет';

            try {
                $spec = $this->spec($proposal, $user);
            } catch (\InvalidArgumentException $e) {
                $notes[] = $label.' не вошёл: '.$e->getMessage();

                continue;
            }

            $fingerprint = md5((string) json_encode([$spec['arguments'], $spec['chart_type']]));

            if (isset($seen[$fingerprint])) {
                continue;
            }

            $outcome = $this->runner->run($spec, $user);

            if ($outcome->status === SpecOutcome::EMPTY && ($spec['arguments']['period'] ?? null) !== self::WIDER_PERIOD && $this->schema->dateColumn((string) ($spec['arguments']['table'] ?? '')) !== null) {
                $wider = $proposal;
                $wider['period'] = self::WIDER_PERIOD;

                try {
                    $retry = $this->spec($wider, $user);
                    $outcome = $this->runner->run($retry, $user);

                    if ($outcome->status === SpecOutcome::OK) {
                        $notes[] = $label.': за выбранный период данных нет, период расширен до последних 90 дней.';
                        $spec = $retry;
                    }
                } catch (\InvalidArgumentException) {
                    // Расширенный период не собрался — остаётся исходный пустой результат и его отказ ниже.
                }
            }

            switch ($outcome->status) {
                case SpecOutcome::OK:
                    break;
                case SpecOutcome::UNVERIFIED:
                    $notes[] = $label.': проверить не удалось ('.$outcome->message.'). Виджет оставлен, дашборд пересчитает его при открытии.';

                    break;
                case SpecOutcome::EMPTY:
                    $notes[] = $label.' не вошёл: по нему нет данных даже за 90 дней.';

                    continue 2;
                default:
                    $notes[] = $label.' не вошёл: '.$outcome->message;

                    continue 2;
            }

            $seen[$fingerprint] = true;
            $accepted[] = $spec;
        }

        return array_slice($accepted, 0, WidgetSpec::MAX_WIDGETS);
    }

    /**
     * Предложение (простые поля, как в форме) → нормализованная спецификация.
     *
     * @param  array<string, mixed>  $proposal
     * @return array{title: string, tool: string, arguments: array<string, mixed>, chart_type: string}
     *
     * @throws \InvalidArgumentException
     */
    private function spec(array $proposal, User $user): array
    {
        $input = [
            'measures' => [$proposal['measure'] ?? ''],
            'dimension' => $this->nullable($proposal['dimension'] ?? null),
            'period' => $this->nullable($proposal['period'] ?? null),
            'store' => $this->nullable($proposal['store'] ?? null),
            'category' => $this->nullable($proposal['category'] ?? null),
            'limit' => is_numeric($proposal['limit'] ?? null) ? (int) $proposal['limit'] : null,
            'order_direction' => ($proposal['order_direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc',
            'title' => is_string($proposal['title'] ?? null) ? mb_substr(trim($proposal['title']), 0, 160) : '',
            'chart_type' => is_string($proposal['chart_type'] ?? null) && $proposal['chart_type'] !== '' ? $proposal['chart_type'] : WidgetSpec::CHART_AUTO,
        ];

        $spec = $this->builder->build($input, $user);
        $dimension = $spec['arguments']['dimensions'][0] ?? null;

        // Динамика идёт по порядку времени, а не по величине: иначе график показал бы десять лучших дней вперемешку.
        if (in_array($dimension, ['day', 'week', 'month'], true)) {
            $spec['arguments']['order_by'] = $dimension;
            $spec['arguments']['order_direction'] = 'asc';
            $spec['arguments']['limit'] = min(WidgetSpec::MAX_LIMIT, (int) ($input['limit'] ?? 0) ?: ($dimension === 'day' ? 31 : 24));
            $spec = $this->specs->normalize($spec);
        }

        return $spec;
    }

    private function nullable(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' && mb_strtolower(trim($value)) !== 'null' ? trim($value) : null;
    }

    /**
     * Стандартный набор: числа и разрезы по тому, что названо в просьбе. Собран кодом, без модели.
     *
     * @return list<array<string, mixed>>
     */
    private function template(string $request): array
    {
        $text = mb_strtolower($request);
        $period = $this->periodIn($text) ?? 'last_30_days';
        $store = preg_match('/(?<![\p{L}])магазин\p{L}*\s*[-№#]?\s*(\d{1,2})(?![\d])/u', $text, $number) === 1 ? 'магазин '.$number[1] : null;
        $category = preg_match('/категори\p{L}*\s+[«"]?([\p{L}][\p{L}\s,-]{2,60}?)[»"]?(?:\s+(?:за|по|в|на)\s|[.,;]|$)/u', $text, $named) === 1 ? trim($named[1]) : null;
        // Стандартный набор — про продажи и остатки: просьба не о них («рецепт борща») набора не получает.
        if ($store === null && $category === null && preg_match('/продаж|выруч|марж|прибыл|чек|магазин|категори|товар|остат|запас|склад|дефицит|динамик|оборот|ассортимент|сводк|показател|сети|сеть|реализац|торговл/u', $text) !== 1) {
            return [];
        }

        $scope = ['store' => $store, 'category' => $category, 'period' => $period];
        $card = static fn (string $title, string $measure): array => ['title' => $title, 'measure' => $measure, 'chart_type' => 'kpi'] + $scope;

        if (preg_match('/остат|запас|дефицит|склад|нехват/u', $text) === 1 && preg_match('/продаж|выруч/u', $text) !== 1) {
            return [
                ['title' => 'Остаток, единиц', 'measure' => 'stock:quantity', 'chart_type' => 'kpi'] + $scope,
                ['title' => 'Доступно к продаже', 'measure' => 'stock:available', 'chart_type' => 'kpi'] + $scope,
                ['title' => 'Артикулов на складах', 'measure' => 'stock:sku_count', 'chart_type' => 'kpi'] + $scope,
                ['title' => 'Остаток по магазинам', 'measure' => 'stock:quantity', 'dimension' => 'warehouse', 'limit' => 15, 'chart_type' => 'hbar'] + $scope,
                ['title' => 'Остаток по категориям', 'measure' => 'stock:quantity', 'dimension' => 'category', 'limit' => 10, 'chart_type' => 'doughnut'] + $scope,
            ];
        }

        $widgets = [
            $card('Выручка', 'sales:revenue'),
            $card('Маржа', 'sales:margin'),
            $card('Количество чеков', 'sales:orders_count'),
            $card('Средний чек', 'sales:average_check'),
        ];

        if ($store === null) {
            $widgets[] = ['title' => 'Выручка по магазинам', 'measure' => 'sales:revenue', 'dimension' => 'warehouse', 'limit' => 10, 'chart_type' => 'hbar'] + $scope;
        }

        if ($category === null) {
            $widgets[] = ['title' => 'Выручка по категориям', 'measure' => 'sales:revenue', 'dimension' => 'category', 'limit' => 10, 'chart_type' => 'doughnut'] + $scope;
        }

        $widgets[] = ['title' => 'Динамика выручки по дням', 'measure' => 'sales:revenue', 'dimension' => 'day', 'chart_type' => 'line'] + $scope;
        $widgets[] = ['title' => 'Маржа по категориям', 'measure' => 'sales:margin', 'dimension' => 'category', 'limit' => 10, 'chart_type' => 'bar'] + $scope;

        return $widgets;
    }

    private function periodIn(string $text): ?string
    {
        foreach (self::PERIOD_WORDS as $key => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $key;
            }
        }

        return null;
    }

    private function titleFor(string $request, ?string $modelTitle): string
    {
        $title = $modelTitle !== null && trim($modelTitle) !== '' ? trim($modelTitle) : 'Дашборд: '.mb_substr($request, 0, 70);

        return mb_substr($title, 0, 160);
    }
}
