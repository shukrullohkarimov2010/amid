<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\OneCSetting;
use Throwable;

/**
 * Валюта данных: какая она у подключённой базы и как её показывать.
 *
 * Знак рубля нельзя прошивать в код. Чат отвечает по той базе, что
 * подключена последней: у одной деньги в рублях, у другой в сомони или
 * долларах, и число «26 295 637» без верной единицы либо врёт, либо
 * молчит. Поэтому валюта берётся из источника, а не из привычки:
 *
 *  - у витрины из 1С — из настройки подключённой базы (страница «1С»);
 *  - у загруженного файла — из шапки столбца: «Цена, сомони», «Сумма, $».
 *    Не нашлась — символа нет совсем. Подставить рубль по умолчанию значило
 *    бы приписать числам единицу, которой файл не называл.
 */
final class Currency
{
    /**
     * Код → знак, как он пишется после числа.
     *
     * Слова («сомони», «сум») стоят там, где у валюты нет общепринятого
     * значка: в русском тексте они читаются лучше, чем латинский код.
     *
     * @var array<string, string>
     */
    public const SYMBOLS = [
        'RUB' => '₽',
        'USD' => '$',
        'EUR' => '€',
        'TJS' => 'сомони',
        'KZT' => '₸',
        'UZS' => 'сум',
        'KGS' => 'сом',
        'BYN' => 'Br',
        'UAH' => '₴',
        'AMD' => '֏',
        'GEL' => '₾',
        'AZN' => '₼',
        'CNY' => '¥',
        'TRY' => '₺',
    ];

    /**
     * Названия для выбора в настройках.
     *
     * @var array<string, string>
     */
    public const NAMES = [
        'RUB' => 'Российский рубль',
        'USD' => 'Доллар США',
        'EUR' => 'Евро',
        'TJS' => 'Таджикский сомони',
        'KZT' => 'Казахстанский тенге',
        'UZS' => 'Узбекский сум',
        'KGS' => 'Киргизский сом',
        'BYN' => 'Белорусский рубль',
        'UAH' => 'Украинская гривна',
        'AMD' => 'Армянский драм',
        'GEL' => 'Грузинский лари',
        'AZN' => 'Азербайджанский манат',
        'CNY' => 'Китайский юань',
        'TRY' => 'Турецкая лира',
    ];

    /**
     * Слова валют там, где знака нет: по-русски «сомони», по-английски «somoni», по-таджикски «сомонӣ». Знаки (₽, $, €)
     * от языка не зависят и здесь не перечисляются.
     *
     * @var array<string, array<string, string>>
     */
    public const WORDS = [
        'en' => ['сомони' => 'somoni', 'сум' => 'sum', 'сом' => 'som'],
        'tg' => ['сомони' => 'сомонӣ', 'сум' => 'сӯм'],
    ];

    /**
     * Признаки валюты в шапке столбца. Порядок важен: «сомони» раньше «сом»,
     * «бел. руб» раньше «руб».
     *
     * @var array<string, string>
     */
    private const MARKERS = [
        '/сомони|\btjs\b/iu' => 'TJS',
        '/бел\w*\.?\s*руб|\bbyn\b/iu' => 'BYN',
        '/руб|₽|\brub\b|\brur\b/iu' => 'RUB',
        '/долл|\$|\busd\b/iu' => 'USD',
        '/евро|€|\beur\b/iu' => 'EUR',
        '/тенге|₸|\bkzt\b/iu' => 'KZT',
        '/\bсум\b|\buzs\b/iu' => 'UZS',
        '/\bсом\b|\bkgs\b/iu' => 'KGS',
        '/грн|гривн|₴|\buah\b/iu' => 'UAH',
        '/драм|֏|\bamd\b/iu' => 'AMD',
        '/лари|₾|\bgel\b/iu' => 'GEL',
        '/манат|₼|\bazn\b/iu' => 'AZN',
        '/юан|¥|\bcny\b/iu' => 'CNY',
        '/лир[аыу]|₺|\btry\b/iu' => 'TRY',
    ];

    private static ?string $connected = null;

    /** Прочитана ли валюта: null в $connected сам по себе значит «без валюты», а не «не читали». */
    private static bool $known = false;

    /** Когда валюта прочитана: запоминается ненадолго, чтобы не ходить в базу на каждый показатель. */
    private static float $readAt = 0.0;

    /** Секунд, пока прочитанная валюта считается свежей. Долгоживущий процесс (очередь) иначе не заметил бы смену настройки. */
    private const FRESH_FOR = 5.0;

    /**
     * Валюта подключённой базы 1С. null — «без валюты»: так выбрано в настройках.
     *
     * Пока валюта не выбрана — её нет: числа показываются без единицы, а не с
     * рублём, которого никто не называл. Это касается любой базы: и 1С по HTTP,
     * и прямого подключения MySQL — настройка у них одна. Без записи настроек
     * берётся значение из конфигурации, а оно по умолчанию пусто.
     */
    public static function connected(): ?string
    {
        if (self::$known && microtime(true) - self::$readAt < self::FRESH_FOR) {
            return self::$connected;
        }

        // Чистые модульные тесты живут без приложения: ни базы, ни конфигурации
        // там нет, и валютой остаётся привычный рубль, а не исключение.
        try {
            $setting = OneCSetting::getActive();
        } catch (Throwable) {
            // Таблицы настроек ещё нет (первый запуск, тесты без миграций).
            $setting = null;
        }

        if ($setting !== null) {
            $code = strtoupper((string) $setting->currency);
            $result = isset(self::SYMBOLS[$code]) ? $code : null;
        } else {
            try {
                $code = strtoupper((string) config('one-c.currency'));
            } catch (Throwable) {
                $code = '';
            }

            $result = isset(self::SYMBOLS[$code]) ? $code : null;
        }

        self::$readAt = microtime(true);
        self::$known = true;

        return self::$connected = $result;
    }

    /** Сбросить запомненную валюту: после смены настройки и между тестами. */
    public static function forget(): void
    {
        self::$connected = null;
        self::$known = false;
    }

    /** Знак валюты по коду; неизвестный код остаётся кодом. */
    public static function symbol(string $code, ?string $language = null): string
    {
        $symbol = self::SYMBOLS[strtoupper($code)] ?? strtoupper($code);

        return self::WORDS[$language ?? 'ru'][$symbol] ?? $symbol;
    }

    /**
     * Заменить знак рубля в текстах результата валютой подключённой базы.
     *
     * «₽» в шаблонах означает «валюта базы» — так они писались. Нет валюты — знак
     * и пробел перед ним убираются, и число остаётся числом.
     *
     * @template T
     *
     * @param  T  $data
     * @return T
     */
    public static function localize(mixed $data, ?string $language = null): mixed
    {
        if (is_string($data)) {
            return str_contains($data, '₽') ? (string) preg_replace('/\s*₽/u', self::suffix($language), $data) : $data;
        }

        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = self::localize($value, $language);
            }
        }

        return $data;
    }

    /** Знак для дописывания к числу: « ₽» или пустая строка, если валюты нет. */
    public static function suffix(?string $language = null): string
    {
        $symbol = self::connectedSymbol($language);

        return $symbol === null ? '' : ' '.$symbol;
    }

    /** Знак валюты подключённой базы; null — без валюты. */
    public static function connectedSymbol(?string $language = null): ?string
    {
        $code = self::connected();

        return $code === null ? null : self::symbol($code, $language);
    }

    /**
     * Какая валюта названа в тексте шапки столбца.
     *
     * Возвращает null, когда не названа: молчание файла — не повод
     * приписывать ему рубли.
     */
    public static function detect(string $text): ?string
    {
        foreach (self::MARKERS as $pattern => $code) {
            if (preg_match($pattern, $text) === 1) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Заменить код валюты в тексте знаком: «120 RUB» → «120 ₽».
     *
     * Коды берутся из выдачи инструментов и в русском тексте лишние.
     */
    public static function symbolize(string $text, ?string $language = null): string
    {
        return (string) preg_replace_callback(
            '/(\d)\s*(RUB|USD|EUR|TJS|KZT|UZS|KGS|BYN|UAH|AMD|GEL|AZN|CNY|TRY)\b/u',
            static fn (array $m): string => $m[1].' '.self::symbol($m[2], $language),
            $text,
        );
    }
}
