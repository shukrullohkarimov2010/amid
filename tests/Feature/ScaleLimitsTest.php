<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Tools\AverageCheckTool;
use ReflectionClass;
use Tests\TestCase;

/**
 * Пределы рассчитаны на промышленный объём, а не на тестовый.
 *
 * Замер на 5,07 млн строк: полный скан 0,33 с, разрез «товар × склад»
 * за 90 дней 0,25 с. На сорока супермаркетах с настоящей плотностью чеков
 * (1 500 в день против 81 в тестовом наборе) это около 330 млн строк —
 * в 65 раз больше. Прежние 15 секунд и 50 млн строк отклонили бы годовое
 * окно и любой вопрос по всей истории, а пользователь увидел бы
 * «витрина недоступна» при исправной витрине.
 *
 * Проверяются сами пределы, а не скорость: время зависит от машины,
 * а числа — решение, и меняться они должны осознанно.
 */
final class ScaleLimitsTest extends TestCase
{
    /**
     * Годовое окно на сорока супермаркетах — около 110 млн строк,
     * полная история — около 330 млн. Предел обязан их пропускать.
     */
    public function test_the_row_limit_covers_a_full_history_scan(): void
    {
        $limit = (int) config('services.clickhouse.max_rows_to_read');

        $this->assertGreaterThanOrEqual(
            330_000_000,
            $limit,
            'предел строк меньше полной истории сорока супермаркетов — вопросы по всей истории будут отклоняться',
        );
    }

    public function test_the_time_limit_covers_a_full_history_scan(): void
    {
        $seconds = (int) config('services.clickhouse.max_execution_time');

        $this->assertGreaterThanOrEqual(
            30,
            $seconds,
            'полный скан 330 млн строк занимает около 20 секунд — предела в 15 не хватит',
        );
    }

    /**
     * Память ограничивается отдельно от строк.
     *
     * Точный агрегат читает столько же строк, сколько обычная сумма,
     * а памяти просит на порядки больше: uniqExact и quantileExact держат
     * все значения. Счётчик строк такую нагрузку не видит вовсе, и без
     * отдельного предела запрос о среднем чеке способен занять память
     * всего сервера.
     */
    public function test_memory_is_limited_separately(): void
    {
        $memory = (int) config('services.clickhouse.max_memory_usage');

        $this->assertGreaterThan(0, $memory, 'предел памяти на запрос не задан');
        $this->assertLessThanOrEqual(
            8 * 1024 * 1024 * 1024,
            $memory,
            'предел памяти выше восьми гигабайт защитой уже не является',
        );
    }

    /**
     * Порог точной медианы должен оставлять её точной на обычном объёме.
     *
     * Тестовый набор — 5,07 млн строк, и медиана по нему обязана считаться
     * точно: приблизительное значение здесь ничем не оправдано, а сверка
     * с витриной на нём и делается.
     */
    public function test_the_median_stays_exact_at_the_current_scale(): void
    {
        $limit = (new ReflectionClass(AverageCheckTool::class))
            ->getConstant('EXACT_MEDIAN_ROW_LIMIT');

        $this->assertIsInt($limit);
        $this->assertGreaterThan(
            5_073_267,
            $limit,
            'порог ниже нынешнего объёма — медиана станет оценкой там, где может быть точной',
        );
    }

    /**
     * Шаблон .env.example обязан раздавать те же пределы, что и умолчания
     * в config/services.php, — а не старые заниженные числа.
     *
     * Тесты выше проверяют config(), но в тестовом окружении переменные
     * из .env.example не участвуют вовсе: PHPUnit подставляет свои env
     * (см. phpunit.xml), и заниженный шаблон проходил бы предыдущие
     * проверки незамеченным. Разворачивание по этому файлу получало бы
     * ровно ту поломку, от которой тесты выше защищают: на большой базе
     * пользователь увидел бы «витрина недоступна» при исправной витрине.
     */
    public function test_the_env_example_template_matches_the_production_scale_limits(): void
    {
        $values = $this->parseEnvExample();

        $this->assertArrayHasKey(
            'CLICKHOUSE_MAX_EXECUTION_TIME',
            $values,
            '.env.example не задаёт CLICKHOUSE_MAX_EXECUTION_TIME',
        );
        $this->assertGreaterThanOrEqual(
            30,
            (int) $values['CLICKHOUSE_MAX_EXECUTION_TIME'],
            '.env.example раздаёт предел времени ниже 30 секунд — полный скан истории по нему отклонится',
        );

        $this->assertArrayHasKey(
            'CLICKHOUSE_MAX_RESULT_ROWS',
            $values,
            '.env.example не задаёт CLICKHOUSE_MAX_RESULT_ROWS',
        );
        $this->assertGreaterThanOrEqual(
            200_000,
            (int) $values['CLICKHOUSE_MAX_RESULT_ROWS'],
            '.env.example раздаёт предел строк ответа ниже законной потребности ABC/XYZ-анализа',
        );

        $this->assertArrayHasKey(
            'CLICKHOUSE_MAX_ROWS_TO_READ',
            $values,
            '.env.example не задаёт CLICKHOUSE_MAX_ROWS_TO_READ',
        );
        $this->assertGreaterThanOrEqual(
            330_000_000,
            (int) $values['CLICKHOUSE_MAX_ROWS_TO_READ'],
            '.env.example раздаёт предел прочитанных строк меньше полной истории сорока супермаркетов',
        );

        $this->assertArrayHasKey(
            'CLICKHOUSE_MAX_MEMORY_USAGE',
            $values,
            '.env.example не задаёт CLICKHOUSE_MAX_MEMORY_USAGE — точный агрегат по всей истории',
        );
        $memory = (int) $values['CLICKHOUSE_MAX_MEMORY_USAGE'];
        $this->assertGreaterThan(0, $memory, '.env.example задаёт нулевой предел памяти');
        $this->assertLessThanOrEqual(
            8 * 1024 * 1024 * 1024,
            $memory,
            '.env.example раздаёт предел памяти выше восьми гигабайт — защитой уже не является',
        );
    }

    /**
     * Разобрать .env.example в пары «переменная => значение».
     *
     * Разбор простой и намеренно: полноценный парсер .env (кавычки,
     * многострочные значения) здесь не нужен — CLICKHOUSE_* переменные
     * записаны в один ряд, без кавычек и инлайн-комментариев.
     *
     * @return array<string, string>
     */
    private function parseEnvExample(): array
    {
        $path = base_path('.env.example');

        $this->assertFileExists($path, '.env.example отсутствует в корне проекта');

        $values = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $matches) !== 1) {
                continue;
            }

            // Первое определение выигрывает: переменная в этом файле
            // задаётся один раз, а повторный ключ — либо опечатка,
            // либо намеренное переопределение раньше по файлу.
            $values[$matches[1]] ??= trim($matches[2]);
        }

        return $values;
    }
}
