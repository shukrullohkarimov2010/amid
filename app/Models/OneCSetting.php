<?php

declare(strict_types=1);

namespace App\Models;

use App\Rules\ValidCaBundlePath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * @property int $id
 * @property string $base_url
 * @property string $odata_url
 * @property string $username
 * @property string|null $password
 * @property bool $verify_ssl
 * @property string|null $ca_bundle_path
 * @property int|null $updated_by
 * @property string $test_path
 * @property string $test_method
 * @property string $departments_endpoint
 * @property string $stock_endpoint
 * @property string $sales_endpoint
 * @property string $documents_endpoint
 * @property string $employees_endpoint
 * @property string $currency
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class OneCSetting extends Model
{
    protected $hidden = [
        'password',
        'ca_bundle_path',
    ];

    protected $fillable = [
        'base_url',
        'odata_url',
        'username',
        'password',
        'test_path',
        'test_method',
        'verify_ssl',
        'ca_bundle_path',
        'updated_by',
        'departments_endpoint',
        'stock_endpoint',
        'sales_endpoint',
        'documents_endpoint',
        'employees_endpoint',
        'is_active',
        // Прямое подключение к базе 1С — вторая дверь помимо HTTP-сервиса.
        // Поля названы mysql_* исторически; СУБД задаётся sql_driver
        // и может быть не только MySQL.
        'sql_driver',
        // Валюта базы: знак денег на экране берётся отсюда, а не из кода.
        'currency',
        'mysql_host',
        'mysql_port',
        'mysql_database',
        'mysql_username',
        'mysql_password',
    ];

    /**
     * СУБД, к которым приложение умеет подключаться на чтение.
     *
     * Список закрытый и проверяется при сохранении: значение отсюда идёт
     * в строку подключения PDO, и принимать туда произвольный текст нельзя.
     *
     * @var array<string, string>
     */
    public const SQL_DRIVERS = [
        'mysql' => 'MySQL / MariaDB',
        'pgsql' => 'PostgreSQL',
        'sqlsrv' => 'MS SQL Server',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'password' => 'encrypted',
            'verify_ssl' => 'boolean',
            // Тот же способ хранения, что и у пароля HTTP-сервиса: настройки
            // лежат в общей базе, доступной с любого рабочего места.
            'mysql_password' => 'encrypted',
            'mysql_port' => 'integer',
        ];
    }

    /**
     * Отпечаток источника, из которого наполняется витрина.
     *
     * Меняется, только когда меняется САМА база: пароль или тестовый путь
     * данных не переносят, и выгрузку из-за них запускать незачем.
     */
    public function dataSourceFingerprint(): string
    {
        if ($this->hasMysqlConnection()) {
            return implode('|', ['sql', $this->sqlDriver(), $this->mysql_host, $this->sqlPort(), $this->mysql_database]);
        }

        return 'http|'.rtrim((string) $this->base_url, '/');
    }

    /** Заполнено ли прямое подключение к базе 1С. */
    public function hasMysqlConnection(): bool
    {
        return is_string($this->mysql_host) && $this->mysql_host !== ''
            && is_string($this->mysql_database) && $this->mysql_database !== '';
    }

    /**
     * СУБД прямого подключения.
     *
     * Падает закрыто: неизвестный драйвер не подставляется в строку
     * подключения, а приводится к mysql — тому, чем все существующие
     * подключения и были до появления этого поля.
     */
    public function sqlDriver(): string
    {
        $driver = (string) ($this->sql_driver ?? 'mysql');

        return array_key_exists($driver, self::SQL_DRIVERS) ? $driver : 'mysql';
    }

    /** Порт по умолчанию для выбранной СУБД. */
    public function sqlPort(): int
    {
        $port = (int) ($this->mysql_port ?? 0);

        if ($port > 0) {
            return $port;
        }

        return match ($this->sqlDriver()) {
            'pgsql' => 5432,
            'sqlsrv' => 1433,
            default => 3306,
        };
    }

    protected static function booted(): void
    {
        self::saving(function (self $settings): void {
            if (! in_array(strtolower((string) $settings->test_method), ['get', 'head'], true)) {
                throw new InvalidArgumentException('1C test method must be GET or HEAD.');
            }

            if (! $settings->verify_ssl && ! $settings->ca_bundle_path) {
                throw new InvalidArgumentException('A CA bundle is required when SSL verification is customized.');
            }
        });
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function getVerifyOption(): string|bool
    {
        if ($this->verify_ssl) {
            return true;
        }

        if (! $this->ca_bundle_path || Validator::make(
            ['ca_bundle_path' => $this->ca_bundle_path],
            ['ca_bundle_path' => [new ValidCaBundlePath]],
        )->fails()) {
            throw new InvalidArgumentException('A valid CA bundle is required for SSL verification.');
        }

        return $this->ca_bundle_path;
    }

    /**
     * Get the active 1C settings.
     */
    public static function getActive(): ?self
    {
        return self::where('is_active', true)->latest()->first();
    }
}
