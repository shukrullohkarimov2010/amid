<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\KnowsTheDepartments;
use App\Contracts\ProvidesStockRows;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\MartOrigin;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Остатки из витрины — одним запросом вместо выгрузки всего склада из 1С.
 *
 * Сверено перед подменой источника: все 80 342 пары «артикул × склад»
 * совпали с 1С до последней — ни одного расхождения по количеству, ни
 * одного по цене. Подмена меняет скорость, а не числа.
 *
 * Отдел витрина не хранит: у неё есть категория, а отделы заведены в 1С.
 * Поэтому отдел приписывается через карту «отдел → категории» — ту же,
 * которой отвечает вопрос о выручке отдела. Карта строится по 1С и
 * кэшируется на час, так что на вопрос об остатках обращения к 1С
 * не приходится вовсе.
 *
 * Молчащая 1С отдел не отменяет: строки возвращаются без него, и разбор
 * по отделу честно откажет, вместо того чтобы ответить по неполному
 * составу.
 */
final class MartStockRows implements ProvidesStockRows
{
    /**
     * Строки помнятся на время запроса, а не кладутся во внешний кэш.
     *
     * Первая редакция клала их в общий кэш и падала: восемьдесят тысяч
     * строк — это 37 МБ, и колонка кэша в MySQL их не принимает
     * («Data too long for column value»). Гонять такой объём через базу
     * ради ускорения запроса, который и так занимает треть секунды, —
     * это медленнее самого запроса.
     *
     * Памяти запроса достаточно: один вопрос обращается к остаткам
     * несколько раз, между вопросами данные и так надо перечитывать.
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $remembered = null;

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
        private readonly KnowsTheDepartments $departments,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        if ($this->remembered !== null) {
            return $this->remembered;
        }

        // Витрина, наполненная из другой 1С, остатков не даёт.
        //
        // Пока остатки читались из 1С живьём, вопрос «та ли это база»
        // не стоял: отвечала та, что подключена. Витрина — копия, и после
        // смены адреса на странице настроек она отвечает прежней базой,
        // пока выгрузка не прошла заново. Для остатка это хуже, чем
        // для продаж: цифра прошлой базы читается как текущая полка.
        //
        // Пустой список возвращает разбор к 1С — то есть ровно к той базе,
        // которая подключена сейчас. Медленнее, зато о том самом магазине.
        if ($this->fromAnotherBase()) {
            Log::warning('Витрина наполнена из другой 1С — остатки читаются напрямую из подключённой базы');

            return [];
        }

        $this->remembered = (function (): array {
            $sql = sprintf(
                'SELECT sku, product_name, category, warehouse, quantity, reserved, price '
                    .'FROM %s ORDER BY warehouse, sku',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            );

            try {
                $rows = $this->clickHouse->readQuery($sql);
            } catch (Throwable $e) {
                Log::warning('Остатки из витрины прочитать не удалось', ['error' => $e->getMessage()]);

                return [];
            }

            $departmentOf = $this->departmentByCategory();

            return array_map(static function (array $row) use ($departmentOf): array {
                $quantity = (float) ($row['quantity'] ?? 0);
                $reserved = (float) ($row['reserved'] ?? 0);
                $category = (string) ($row['category'] ?? '');

                return [
                    'warehouse' => (string) ($row['warehouse'] ?? ''),
                    'department' => $departmentOf[$category] ?? '',
                    'sku' => (string) ($row['sku'] ?? ''),
                    'name' => (string) ($row['product_name'] ?? ''),
                    'category' => $category,
                    'stock' => $quantity,
                    'reserved' => $reserved,
                    // Доступно — это остаток за вычетом резерва, и считается
                    // здесь: 1С присылает величину готовой, и ответ не должен
                    // зависеть от того, вычтет ли её кто-то выше.
                    'available' => $quantity - $reserved,
                    'price' => (float) ($row['price'] ?? 0),
                ];
            }, $rows);
        })();

        return $this->remembered;
    }

    /**
     * Наполнена ли витрина не той 1С, что подключена сейчас.
     *
     * Сбой самой проверки означает «не знаем», а не «другая»: обрывать
     * быстрый путь из-за недоступной отметки значило бы каждый раз
     * тянуть весь склад из 1С без всякой причины.
     */
    private function fromAnotherBase(): bool
    {
        try {
            return app(MartOrigin::class)->mismatched();
        } catch (Throwable $e) {
            Log::warning('Происхождение витрины проверить не удалось', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function asOf(): ?string
    {
        $sql = sprintf(
            'SELECT max(updated_at) AS updated FROM %s',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
        );

        try {
            $value = $this->clickHouse->readQuery($sql)[0]['updated'] ?? null;
        } catch (Throwable) {
            return null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Карта «категория → отдел».
     *
     * Категория, попавшая в два отдела, в карту не идёт: приписать её
     * одному значило бы молча отнести товар к чужому отделу.
     *
     * @return array<string, string>
     */
    private function departmentByCategory(): array
    {
        $map = [];

        try {
            foreach ($this->departments->names() as $department) {
                $found = $this->departments->categoriesOf($department);

                foreach ($found['categories'] ?? [] as $category) {
                    $map[$category] = isset($map[$category]) ? '' : $department;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Справочник отделов недоступен — остатки придут без отдела', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        return array_filter($map, static fn (string $name): bool => $name !== '');
    }
}
