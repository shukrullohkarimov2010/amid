<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;

/**
 * Имена покупателей не покидают сервер: облачная модель видит «Покупатель №N».
 *
 * Имена берутся из заказов подключённой базы, а не из списка в коде: другая база принесёт другие имена. Замена идёт
 * по всему тексту, который уходит модели, — результатам инструментов, вопросу и истории, — потому что имя может
 * оказаться в любом из них (топ клиентов, удержание, заказы, сводная по заказам с разрезом по покупателю).
 * Обратно «Покупатель №N» превращается в настоящее имя в ответе модели и в аргументах её вызовов инструментов,
 * поэтому пользователь видит настоящих людей, а облако — номера.
 *
 * Номер зависит от имени (порядок по алфавиту), а не от порядка упоминания: в разных вопросах один человек остаётся
 * одним номером, пока состав покупателей не изменился.
 */
final class CustomerNameMasker
{
    /**
     * Псевдоним — одно слово с нижним подчёркиванием: «Покупатель_894». Прежний вид «Покупатель №894» модель в списках
     * сокращала до голого «№894» (слово терялось, номер оставался и блокировался проверкой как число без источника),
     * а идентификатор она копирует целиком.
     */
    public const LABEL = 'Покупатель_';

    /** Любая форма псевдонима: падеж слова, регистр, нижнее подчёркивание или прежний знак номера. */
    public const ALIAS_PATTERN = '/(?<![\p{L}])[Пп]окупател(?:ь|я|ю|ем|е)(?:_|\s*№\s*)(\d+)/u';

    /** Как долго помнится список имён: заказы меняются выгрузкой, а не каждую минуту. */
    private const CACHE_SECONDS = 3600;

    /** @var array<string, string>|null настоящее имя => псевдоним */
    private ?array $forward = null;

    /** @var array<string, string>|null псевдоним => настоящее имя */
    private ?array $backward = null;

    public function __construct(
        private readonly ?ClickHouseService $warehouse = null,
        private readonly ?AnalyticsSchema $schema = null,
        /** @var list<string>|null имена, заданные напрямую (тесты и подключения без заказов) */
        private readonly ?array $knownNames = null,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('services.llm.mask_customer_names', true);
    }

    public function mask(string $text): string
    {
        if ($text === '' || ! $this->enabled()) {
            return $text;
        }

        $map = $this->forward();

        return $map === [] ? $text : strtr($text, $map);
    }

    /**
     * Псевдоним возвращается именем в любой форме, в какой его написала модель: «Покупатель №3», «у Покупателя №3»,
     * «покупателю № 3». Модель склоняет слово, и разбор только точной формы оставлял в ответе номер, которого
     * пользователь не понимает, а приложение отбрасывало такой текст (облако не называло клиента в «у какого клиента
     * самый большой средний заказ»). Имя подставляется в именительном падеже, как оно записано в базе.
     */
    public function unmask(string $text): string
    {
        if ($text === '' || ! preg_match(self::ALIAS_PATTERN, $text)) {
            return $text;
        }

        $map = $this->backward();

        if ($map === []) {
            return $text;
        }

        return (string) preg_replace_callback(
            self::ALIAS_PATTERN,
            static fn (array $match): string => $map[self::LABEL.$match[1]] ?? $match[0],
            $text,
        );
    }

    /**
     * Любая вложенность: строки заменяются, остальное остаётся как есть.
     */
    public function maskValue(mixed $value): mixed
    {
        return $this->walk($value, fn (string $text): string => $this->mask($text));
    }

    public function unmaskValue(mixed $value): mixed
    {
        return $this->walk($value, fn (string $text): string => $this->unmask($text));
    }

    /**
     * @return array<string, string>
     */
    private function forward(): array
    {
        if ($this->forward === null) {
            $names = $this->names();
            sort($names, SORT_STRING);

            $this->forward = [];
            $this->backward = [];

            foreach ($names as $index => $name) {
                $alias = self::LABEL.($index + 1);
                $this->forward[$name] = $alias;
                $this->backward[$alias] = $name;
            }
        }

        return $this->forward;
    }

    /**
     * @return array<string, string>
     */
    private function backward(): array
    {
        $this->forward();

        return $this->backward ?? [];
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        if ($this->knownNames !== null) {
            return $this->clean($this->knownNames);
        }

        try {
            $warehouse = $this->warehouse ?? app(ClickHouseService::class);
            $schema = $this->schema ?? app(AnalyticsSchema::class);

            /** @var list<string> $names */
            $names = Cache::remember('llm:customer-names', self::CACHE_SECONDS, function () use ($warehouse, $schema): array {
                $rows = $warehouse->readQuery(sprintf(
                    "SELECT DISTINCT customer_name AS name FROM %s WHERE customer_name != ''",
                    $schema->qualifiedName(AnalyticsSchema::TABLE_ORDERS),
                ));

                return array_map(static fn (array $row): string => (string) $row['name'], $rows);
            });

            return $this->clean($names);
        } catch (\Throwable) {
            // В подключённой базе нет заказов с покупателями — скрывать нечего.
            return [];
        }
    }

    /**
     * Слишком короткие и общие строки не заменяются: «Анна» внутри чужого слова испортила бы текст.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function clean(array $names): array
    {
        $names = array_filter(array_map('trim', $names), static fn (string $name): bool => mb_strlen($name) >= 5);

        return array_values(array_unique($names));
    }

    private function walk(mixed $value, callable $replace): mixed
    {
        if (is_string($value)) {
            return $replace($value);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->walk($item, $replace);
            }
        }

        // Пустые аргументы вызова бывают объектом {}: имя могло оказаться и в нём.
        if ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = $this->walk($item, $replace);
            }
        }

        return $value;
    }
}
