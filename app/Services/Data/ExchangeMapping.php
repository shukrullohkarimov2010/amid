<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\ReadsExchangeSchema;
use App\Models\OneCSetting;

/**
 * Сверка соответствия «обменная база — витрина» с настоящей схемой.
 *
 * Соответствие описано настройкой (config/one-c-exchange.php), а описание
 * может расходиться с базой: колонку переименовали, таблицу не создали,
 * обмен поменяли. Выгрузка, читающая «что нашлось», такое расхождение
 * не заметит — она просто положит в витрину пустые поля, и ответы поверх
 * них будут выглядеть настоящими.
 *
 * Поэтому проверка стоит ДО выгрузки и падает закрыто: чего нет, о том
 * говорится поимённо, и выгрузка не начинается.
 */
final class ExchangeMapping
{
    public function __construct(private readonly ReadsExchangeSchema $probe) {}

    /**
     * Проверить одну сущность соответствия.
     *
     * @return array{ok: bool, table: string, missing_table: bool, missing_columns: list<string>, found: list<string>}
     */
    public function verify(OneCSetting $settings, string $entity): array
    {
        $config = (array) config('one-c-exchange.'.$entity, []);
        $table = (string) ($config['table'] ?? '');
        $columns = array_values(array_filter(
            (array) ($config['columns'] ?? []),
            static fn (mixed $column): bool => is_string($column) && $column !== '',
        ));

        // Ключ соединения проверяется отдельно, в СПРАВОЧНИКЕ.
        //
        // Первая редакция искала его в таблице остатков — там его нет
        // и быть не должно: `Ref_Key` это колонка номенклатуры, по которой
        // регистр с ней соединяется. Проверка честно доложила о нехватке
        // колонки, которой в этой таблице и не полагается быть.
        $joinKey = isset($config['nomenclature_key_column'])
            ? (string) $config['nomenclature_key_column']
            : null;

        $actual = $table === '' ? [] : $this->probe->columns($settings, $table);

        if ($actual === []) {
            return [
                'ok' => false,
                'table' => $table,
                'missing_table' => true,
                'missing_columns' => [],
                'found' => [],
            ];
        }

        // Сравнение без учёта регистра: MySQL на Windows отдаёт имена
        // так, как их записал создатель таблицы, а на Linux — как есть,
        // и соответствие не должно зависеть от операционной системы.
        $lowered = array_map(mb_strtolower(...), $actual);

        $missing = array_values(array_filter(
            $columns,
            static fn (string $column): bool => ! in_array(mb_strtolower($column), $lowered, true),
        ));

        // Ключ соединения ищется там, где ему место, — в справочнике.
        if ($joinKey !== null) {
            $catalog = array_map(
                mb_strtolower(...),
                $this->probe->columns($settings, $this->tableOf('nomenclature')),
            );

            if (! in_array(mb_strtolower($joinKey), $catalog, true)) {
                $missing[] = $joinKey.' (в справочнике '.$this->tableOf('nomenclature').')';
            }
        }

        return [
            'ok' => $missing === [],
            'table' => $table,
            'missing_table' => false,
            'missing_columns' => $missing,
            'found' => $actual,
        ];
    }

    /**
     * Проверить всё соответствие разом.
     *
     * @param  list<string>  $entities
     * @return array<string, array{ok: bool, table: string, missing_table: bool, missing_columns: list<string>, found: list<string>}>
     */
    public function verifyAll(OneCSetting $settings, array $entities = ['nomenclature', 'stock', 'sales']): array
    {
        $result = [];

        foreach ($entities as $entity) {
            $result[$entity] = $this->verify($settings, $entity);
        }

        return $result;
    }

    /**
     * Список колонок сущности в виде «колонка витрины => колонка базы».
     *
     * @return array<string, string>
     */
    public function columnsOf(string $entity): array
    {
        /** @var array<string, string> */
        return array_filter(
            (array) config('one-c-exchange.'.$entity.'.columns', []),
            static fn (mixed $column): bool => is_string($column) && $column !== '',
        );
    }

    /**
     * Необязательные колонки сущности: «колонка витрины => колонка базы».
     *
     * @return array<string, string>
     */
    public function optionalColumnsOf(string $entity): array
    {
        /** @var array<string, string> */
        return array_filter(
            (array) config('one-c-exchange.'.$entity.'.optional_columns', []),
            static fn (mixed $column): bool => is_string($column) && $column !== '',
        );
    }

    public function tableOf(string $entity): string
    {
        return (string) config('one-c-exchange.'.$entity.'.table', '');
    }
}
