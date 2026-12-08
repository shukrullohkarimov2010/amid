<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\OneCSetting;

/**
 * Кто знает типы колонок таблицы подключённой SQL-базы.
 *
 * Отдельный контракт заведён ради проверяемости: правило «есть ли у продаж время суток»
 * проверяется тестом без живой СУБД.
 */
interface DescribesColumnTypes
{
    /**
     * Колонки таблицы вместе с типами: имя => тип, как его назвала СУБД (в нижнем регистре).
     *
     * @return array<string, string>
     */
    public function columnTypes(OneCSetting $settings, string $table): array;
}
