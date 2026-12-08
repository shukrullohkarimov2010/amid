<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use RuntimeException;

/**
 * Загруженное в витрину не совпало с источником.
 *
 * Выгрузка, которая не сошлась, не подменяет боевую витрину: чат продолжает
 * отвечать по прежним, полным данным, а причина названа поимённо.
 */
final class MartMismatchException extends RuntimeException {}
