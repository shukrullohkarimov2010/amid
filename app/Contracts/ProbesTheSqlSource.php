<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\OneCSetting;

/**
 * Кто умеет проверить прямое подключение к SQL-базе.
 *
 * Отдельный контракт заведён ради проверяемости, как и SearchesTheSqlSource:
 * правила согласования подключения проверяются тестом без живой СУБД.
 */
interface ProbesTheSqlSource
{
    /**
     * Проверить подключение и осмотреться.
     *
     * @return array{success: bool, message: string, details?: array<string, mixed>}
     */
    public function probe(OneCSetting $settings): array;
}
