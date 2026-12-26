<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\StreamsExchangeRows;
use App\Models\OneCSetting;
use Generator;
use PDOException;
use RuntimeException;

/** Консольный импорт SQL Server через .NET на Windows без системного драйвера ODBC. */
final class WindowsSqlServerReader implements StreamsExchangeRows
{
    public function __construct(private readonly ReadOnlyQueryGuard $guard) {}

    public function select(OneCSetting $settings, string $sql): array
    {
        $rows = [];
        foreach ($this->stream($settings, $sql) as $chunk) {
            array_push($rows, ...$chunk);
        }

        return $rows;
    }

    public function stream(OneCSetting $settings, string $sql, int $batch = 50000): Generator
    {
        $this->guard->assertReadOnly($sql);
        $shell = config('one-c-exchange.sqlserver_retail.powershell');
        if (! app()->runningInConsole() || PHP_OS_FAMILY !== 'Windows' || $settings->sqlDriver() !== 'sqlsrv' || ! $shell || ! is_file($shell) || strtolower(basename($shell)) !== 'pwsh.exe') {
            throw new RuntimeException('Нет настроенного PowerShell для чтения SQL Server.');
        }
        $process = proc_open([$shell, '-NoProfile', '-NonInteractive', '-File', base_path('scripts/read-sqlserver.ps1')], [['pipe', 'r'], ['pipe', 'w'], ['file', 'NUL', 'a']], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Не удалось открыть процесс чтения 1С.');
        }
        try {
            // Реквизиты подключения передаются только через стандартный ввод.
            $request = base64_encode(json_encode([
                'host' => $settings->mysql_host, 'port' => $settings->sqlPort(), 'database' => $settings->mysql_database,
                'username' => $settings->mysql_username, 'password' => $settings->mysql_password,
                'trust' => (bool) config('one-c-exchange.sqlserver_retail.trust_server_certificate', true),
                'sql' => $sql,
            ], JSON_THROW_ON_ERROR))."\n";
            if (fwrite($pipes[0], $request) !== strlen($request)) {
                throw new RuntimeException('Запрос не передан полностью.');
            }
            fclose($pipes[0]);
            $columns = null;
            $chunk = [];
            $count = 0;
            while (($line = fgets($pipes[1])) !== false) {
                if (str_starts_with($line, 'END ')) {
                    if ($columns === null || trim($line) !== 'END '.$count) {
                        throw new PDOException('Не совпало число строк чтения 1С.');
                    }
                    if ($chunk !== []) {
                        yield $chunk;
                    }

                    return;
                }
                if (str_starts_with($line, 'ERR ')) {
                    throw new PDOException('Ошибка чтения 1С. Код SQL Server '.(int) substr($line, 4));
                }
                $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if ($columns === null) {
                    $columns = $record;

                    continue;
                }
                $chunk[] = array_combine($columns, $record);
                $count++;
                if (count($chunk) >= $batch) {
                    yield $chunk;
                    $chunk = [];
                }
            }
            throw new PDOException('Процесс чтения 1С прервался без подтверждения.');
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }
    }
}
