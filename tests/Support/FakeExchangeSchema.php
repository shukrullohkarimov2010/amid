<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\ReadsExchangeSchema;
use App\Models\OneCSetting;

/**
 * Устройство обменной базы для тестов сверки соответствия.
 *
 * Имена колонок задаются как есть — в том написании, в каком их вернула бы
 * СУБД. Подделка, приводящая их к одному регистру, была бы снисходительнее
 * настоящей: тест зеленел бы там, где приложение сравнивает «Ref_Key»
 * с «ref_key» и не находит совпадения.
 */
final class FakeExchangeSchema implements ReadsExchangeSchema
{
    /**
     * @param  array<string, list<string>>  $tables  таблица => её колонки
     */
    public function __construct(private readonly array $tables = []) {}

    /**
     * @return list<string>
     */
    public function columns(OneCSetting $settings, string $table): array
    {
        return $this->tables[$table] ?? [];
    }

    /**
     * @return array<string, list<string>>
     */
    public function schema(OneCSetting $settings): array
    {
        return $this->tables;
    }
}
