<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\OneCSetting;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Из какой 1С наполнена витрина — и та ли это 1С, что подключена сейчас.
 *
 * Витрина — копия, и по самим числам не видно, какому подключению они
 * принадлежат. Адрес меняется на странице /one-c, выгрузка после этого
 * может не выполниться ни разу, и тогда агент отвечает числами прежней
 * базы, подписывая их «Источник данных: 1С». Подпись верна по форме,
 * числа настоящие, база другая — и отличить это в ответе нельзя ничем.
 *
 * Класс отвечает ровно на этот вопрос и ничего не чинит: расхождение
 * устраняется выгрузкой, а дело агента — не молчать о нём.
 */
final class MartOrigin
{
    /**
     * Отметка меняется только после выгрузки, то есть раз в сутки. Пять
     * минут — тот же срок, что у пробы актуальности: достаточно, чтобы
     * не ходить в витрину на каждый вызов инструмента, и достаточно мало,
     * чтобы смена подключения заметилась в пределах разговора.
     */
    private const CACHE_TTL_SECONDS = 300;

    private const CACHE_KEY = 'analytics:mart-origin';

    public function __construct(
        private readonly ClickHouseService $clickHouse,
    ) {}

    /**
     * Последняя завершённая выгрузка, либо null, если отметки нет.
     *
     * Отметки нет у витрины, наполненной до появления этой таблицы, или
     * генератором тестовых данных. Это не расхождение и не повод для
     * тревоги: просто про такую витрину нечего утверждать.
     *
     * @return array{finished_at: string, base_url: string, sales_rows: int}|null
     */
    public function recorded(): ?array
    {
        /** @var array{finished_at: string, base_url: string, sales_rows: int}|null */
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): ?array {
            try {
                $rows = $this->clickHouse->readQuery(sprintf(
                    'SELECT finished_at, source_base_url, sales_rows FROM %s.etl_runs '
                        .'ORDER BY finished_at DESC LIMIT 1',
                    config('services.clickhouse.database', 'analytics'),
                ));
            } catch (Throwable) {
                // Витрина недоступна или таблицы ещё нет. Утверждать
                // о происхождении нечего, и молчание здесь честнее догадки.
                return null;
            }

            $row = $rows[0] ?? null;

            if (! is_array($row) || ($row['source_base_url'] ?? '') === '') {
                return null;
            }

            return [
                'finished_at' => (string) $row['finished_at'],
                'base_url' => (string) $row['source_base_url'],
                'sales_rows' => (int) ($row['sales_rows'] ?? 0),
            ];
        });
    }

    /**
     * Адрес 1С, подключённой сейчас, — тот, что задан на странице /one-c.
     */
    public function activeBaseUrl(): ?string
    {
        $settings = null;

        try {
            $settings = OneCSetting::getActive();
        } catch (Throwable) {
            // Таблицы настроек может не быть — миграция не выполнена. Это
            // не «подключения нет»: сам OneCService в этом случае работает
            // по конфигурации, и сверять надо именно с ней. Возврат null
            // здесь означал бы «сравнивать не с чем» и глушил бы оговорку
            // на любой машине без этой таблицы.
            $settings = null;
        }

        // Когда задано прямое подключение к базе, выгрузка идёт из неё, и
        // витрина подписывается адресом mysql://…: сравнивать её с адресом
        // HTTP-сервиса значило бы объявлять расхождение при любой выгрузке.
        if ($settings?->hasMysqlConnection()) {
            return sprintf('%s://%s:%d/%s', $settings->sqlDriver(), $settings->mysql_host, $settings->sqlPort(), $settings->mysql_database);
        }

        $url = $settings?->base_url ?? config('services.one_c.base_url');

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Название источника для подписи под ответом: «MySQL / MariaDB · one_c_supermarkets».
     *
     * Берётся из отметки последней выгрузки, а не из текущих настроек: числа в ответе
     * принадлежат той базе, из которой наполнена витрина, и подпись должна называть
     * именно её. Прежняя подпись «1С» не отличала подключение по HTTP от прямого чтения
     * MySQL, и под ответом из базы `one_c_supermarkets` стояло слово, которого в шапке
     * страницы нет. Без отметки (витрина без журнала выгрузок) называется подключённая база.
     */
    public function sourceLabel(): string
    {
        $base = $this->recorded()['base_url'] ?? $this->activeBaseUrl();

        if (! is_string($base) || $base === '') {
            return '1С';
        }

        return $this->labelOf($base);
    }

    /**
     * Расходится ли витрина с текущим подключением.
     *
     * Три исхода, и смешивать их нельзя. Отметки нет — сказать нечего
     * (false). Адреса совпали — всё в порядке (false). Адреса разошлись —
     * витрина хранит данные другой базы, и об этом обязан знать читатель.
     */
    public function mismatched(): bool
    {
        $recorded = $this->recorded();
        $active = $this->activeBaseUrl();

        if ($recorded === null || $active === null) {
            return false;
        }

        return $this->normalize($recorded['base_url']) !== $this->normalize($active);
    }

    /** Что видит обычный пользователь вместо технического текста неудавшейся загрузки. */
    public const FAILED_PUBLIC_MESSAGE = 'Загрузка данных не завершилась. Данные могут быть неполными. Обратитесь к администратору.';

    /**
     * Состояние наполнения витрины подключённой базой.
     *
     * - ready — витрина заполнена из подключённой базы, предупреждать не о чем;
     * - loading — загрузка идёт, числа могут быть неполными, minutes — оценка по темпу или null;
     * - stalled — загрузка началась и замолчала: процесс погиб, не сообщив об этом;
     * - failed — загрузка завершилась ошибкой, витрина осталась прежней;
     * - not_started — подключена другая база, чем та, из которой заполнена витрина, а загрузка не идёт.
     *
     * Автообновление последних дней состояния «идёт загрузка» не создаёт (MartSync::beginQuiet),
     * поэтому «ready» не мигает раз в пять минут.
     *
     * Поле message — сырой текст ошибки загрузки: в чат и в ответы оно не идёт (см. warning()).
     *
     * @return array{state: string, minutes: ?int, stage: ?string, loaded: ?string, connected: ?string, message: ?string}
     */
    public function loadState(): array
    {
        $sync = app(MartSync::class);
        $status = $sync->status();
        $recorded = $this->recorded();
        $active = $this->activeBaseUrl();

        $state = match (true) {
            $sync->isRunning() => 'loading',
            $sync->isStalled() => 'stalled',
            $this->mismatched() => ($status['state'] ?? null) === 'failed' ? 'failed' : 'not_started',
            default => 'ready',
        };

        return [
            'state' => $state,
            'minutes' => $state === 'loading' ? $sync->estimateMinutes() : null,
            'stage' => $state === 'loading' ? ($status['stage'] ?? null) : null,
            'loaded' => $recorded === null ? null : $this->labelOf($recorded['base_url']),
            'connected' => $active === null ? null : $this->labelOf($active),
            'message' => $state === 'failed' ? ($status['message'] ?? null) : null,
        ];
    }

    /**
     * Предупреждение о том, что витрина ещё не заполнена подключённой базой, — либо null.
     *
     * Чат при этом отвечает, а не молчит: человеку важно знать, что числа могут быть неполными
     * или прежней базы, и сколько ждать. Текст пишет приложение целиком — модели знать об устройстве
     * данных неоткуда. Администратор видит названия баз и этап, остальные роли — только суть:
     * внутренние названия баз им ни к чему.
     *
     * @return array{state: string, minutes: ?int, title: string, detail: string}|null
     */
    public function warning(bool $detailed, bool $includeProgress = true): ?array
    {
        $load = $this->loadState();

        if ($load['state'] === 'ready') {
            return null;
        }

        $connected = $load['connected'] ?? 'подключённая база';
        $loaded = $load['loaded'];
        $stage = $includeProgress && $detailed && $load['stage'] !== null ? "Этап: {$load['stage']}. " : '';
        $eta = $includeProgress ? $this->etaText($load['minutes'], $detailed).' ' : '';

        [$title, $detail] = match ($load['state']) {
            'loading' => $detailed
                ? [
                    "Витрина заполняется данными базы «{$connected}».",
                    $stage.$eta.'Пока числа могут быть неполными'.($loaded !== null && $loaded !== $connected ? " или относиться к прежней базе «{$loaded}»" : '').'.',
                ]
                : [
                    'Данные сейчас обновляются.',
                    $eta.'Числа могут быть неполными.',
                ],
            'stalled' => $detailed
                ? [
                    "Загрузка данных базы «{$connected}» остановилась.",
                    'Процесс давно не подаёт признаков жизни'.($loaded !== null ? ", в чате пока данные базы «{$loaded}»" : '').'. Запустите загрузку заново на странице «1С».',
                ]
                : ['Данные не обновляются.', 'Обратитесь к администратору.'],
            'failed' => $detailed
                ? [
                    "Загрузка данных базы «{$connected}» завершилась ошибкой.",
                    // Сырой текст ошибки (пути сервера, коды, имена таблиц) в чат не попадает ни у кого:
                    // он лежит в журнале и на странице «1С», где его видит только администратор.
                    ($loaded !== null ? "В чате пока данные базы «{$loaded}». " : '').'Подробности — на странице «1С», затем запустите загрузку заново.',
                ]
                : ['Данные могут быть неактуальны.', 'Обновление не удалось. Обратитесь к администратору.'],
            default => $detailed
                ? [
                    "Подключена база «{$connected}», а в чате данные ".($loaded !== null ? "базы «{$loaded}»" : 'другой базы').'.',
                    'Загрузка не запущена. Запустите её на странице «1С» — до тех пор числа относятся к прежней базе.',
                ]
                : ['Данные могут быть неактуальны.', 'Обновление не запущено. Обратитесь к администратору.'],
        };

        return ['state' => $load['state'], 'minutes' => $load['minutes'], 'title' => $title, 'detail' => $detail];
    }

    /**
     * Готовая строка для начала ответа — либо null, если предупреждать не о чем.
     */
    public function note(bool $detailed = true, bool $includeProgress = true): ?string
    {
        $warning = $this->warning($detailed, $includeProgress);

        return $warning === null ? null : "⚠ **{$warning['title']}** {$warning['detail']}";
    }

    /**
     * Сколько ждать — словами; для загрузки без оценки честно сказано, что оценки пока нет.
     */
    private function etaText(?int $minutes, bool $detailed): string
    {
        if ($minutes === null) {
            return $detailed
                ? 'Время окончания назову, когда начнётся загрузка продаж.'
                : 'Время окончания уточняется.';
        }

        return $minutes === 0 ? 'Осталось меньше минуты.' : "Осталось примерно {$minutes} мин.";
    }

    /**
     * Название базы из записи об адресе: «MySQL / MariaDB · one_c_supermarkets».
     */
    public function labelOf(string $base): string
    {
        $parts = parse_url($base);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (isset(OneCSetting::SQL_DRIVERS[$scheme])) {
            $database = ltrim((string) ($parts['path'] ?? ''), '/');

            return OneCSetting::SQL_DRIVERS[$scheme].($database !== '' ? ' · '.$database : '');
        }

        $host = (string) ($parts['host'] ?? '');

        return $host !== '' ? '1С · '.$host : '1С';
    }

    /** Сбросить кэшированную отметку: после окончания загрузки она должна читаться заново. */
    public static function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Убрать различия, которые адресом не являются: хвостовой слэш
     * и регистр схемы с хостом. Иначе «…/hs» и «…/hs/» разошлись бы
     * и агент оговаривал бы совпадающие адреса в каждом ответе.
     */
    private function normalize(string $url): string
    {
        return rtrim(mb_strtolower(trim($url)), '/');
    }
}
