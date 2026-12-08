<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Exceptions\UnsafeQueryException;
use App\Models\OneCSetting;

/**
 * Кто умеет искать строки прямо в подключённой SQL-базе.
 *
 * Отдельный контракт заведён ради проверяемости, как и ReadsExchangeSchema:
 * правило «модель не пишет SQL, а имена берутся из самой базы» должно
 * проверяться тестом без живой СУБД. Тест на настоящей базе доказывал бы
 * работу конкретного сервера, а не правила, и не прогонялся бы там,
 * где базы нет.
 */
interface SearchesTheSqlSource
{
    /**
     * Найти строки таблицы по подстроке — во всех её текстовых колонках.
     *
     * Возвращает строки ЦЕЛИКОМ, со всеми колонками: смысл живого поиска
     * в том, чтобы показать то, что в базе есть на самом деле, включая
     * поля, которых нет в витрине.
     *
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, searched: list<string>}
     *
     * @throws \RuntimeException если таблицы нет или в ней нечего искать
     * @throws UnsafeQueryException если собранный запрос не только читает
     */
    public function searchRows(OneCSetting $settings, string $table, string $needle, int $limit = 25): array;
}
