<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Analytics\MartRefresher;
use Illuminate\Console\Command;

/**
 * Обновить витрину свежими данными подключённой базы — не перезаливая всё.
 *
 * Идёт по расписанию каждые пять минут (routes/console.php) и годится для
 * ручного запуска. Полная загрузка остаётся кнопкой «Загрузить данные» и
 * командой mart:sync: она заменяет витрину целиком со сверкой.
 */
final class RefreshMart extends Command
{
    protected $signature = 'mart:refresh
        {--days= : Сколько последних дней продаж перечитать (по умолчанию из MART_REFRESH_DAYS)}';

    protected $description = 'Подтянуть свежие продажи, остатки и номенклатуру из подключённой базы в витрину';

    public function handle(MartRefresher $refresher): int
    {
        $days = $this->option('days');

        $result = $refresher->run(is_numeric($days) ? (int) $days : null);

        $line = sprintf('[%s] %s: %s', $result['at'], $result['state'], $result['message']);

        if ($result['state'] === 'failed') {
            $this->error($line);

            return self::FAILURE;
        }

        // Пропуск — нормальный исход, а не сбой: расписание не должно краснеть
        // оттого, что в этот момент идёт полная загрузка.
        $this->info($line);

        return self::SUCCESS;
    }
}
