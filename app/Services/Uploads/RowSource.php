<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use Generator;

/**
 * Источник строк одного листа или одного csv.
 *
 * Отдаёт строки как есть, подряд, с их номерами в файле, — пустые строки и
 * заголовок различает уже читатель таблицы (TableReader). Читается дважды:
 * первым проходом определяются типы столбцов, вторым идёт запись.
 */
interface RowSource
{
    /**
     * @return Generator<int, list<mixed>> номер строки в файле (с 1) => значения ячеек
     */
    public function rows(): Generator;

    /** Освободить память: лист xlsx держится в ней целиком, пока источник жив. */
    public function close(): void;
}
