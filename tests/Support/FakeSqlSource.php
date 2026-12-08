<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\SearchesTheSqlSource;
use App\Models\OneCSetting;
use RuntimeException;

/**
 * Подставной источник живого поиска.
 *
 * Тем же приёмом, что FakeExchangeSchema: правило проверяется без живой
 * СУБД. Тест на настоящей базе доказывал бы работу конкретного сервера,
 * а не правила, и не прогонялся бы там, где базы нет вовсе.
 *
 * Подделка не смягчает поведение настоящего источника: отсутствующая
 * таблица здесь так же приводит к исключению, а не к пустому ответу.
 */
final class FakeSqlSource implements SearchesTheSqlSource
{
    /** @var list<string> запросы, с которыми его звали */
    public array $calls = [];

    /**
     * @param  array<string, list<array<string, mixed>>>  $tables  таблица => её строки
     */
    public function __construct(
        private readonly array $tables = [],
        private readonly ?string $failWith = null,
    ) {}

    public function searchRows(OneCSetting $settings, string $table, string $needle, int $limit = 25): array
    {
        $this->calls[] = $needle;

        if ($this->failWith !== null) {
            throw new RuntimeException($this->failWith);
        }

        if (! array_key_exists($table, $this->tables)) {
            throw new RuntimeException("В базе нет таблицы «{$table}».");
        }

        $rows = $this->tables[$table];
        $columns = $rows === [] ? [] : array_keys($rows[0]);

        // Отбор по подстроке во всех колонках — как у настоящего источника.
        $found = array_values(array_filter(
            $rows,
            static function (array $row) use ($needle): bool {
                foreach ($row as $value) {
                    if (is_string($value) && mb_stripos($value, $needle) !== false) {
                        return true;
                    }
                }

                return false;
            },
        ));

        return [
            'columns' => $columns,
            'rows' => array_slice($found, 0, $limit),
            'searched' => $columns,
        ];
    }
}
