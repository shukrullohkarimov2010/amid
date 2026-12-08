<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedNumbers;
use App\Contracts\SourceAgnostic;
use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidExpressionException;
use App\Models\User;
use App\Support\SafeCalculator;

/**
 * Арифметика над числами, уже полученными из источников.
 *
 * Системная инструкция запрещает модели считать самой — и это правильно:
 * ошибка в устном счёте не видна в тексте, а проверка происхождения чисел
 * отвергает ответ целиком, и пользователь не получает ничего. Но вопросы
 * вида «сколько это в месяц», «на сколько процентов больше», «хватит ли
 * остатка на месяц» осмысленны и звучат постоянно.
 *
 * Инструмент закрывает этот разрыв единственным допустимым способом:
 * вычисление выполняет PHP, результат приходит как обычные данные
 * инструмента, а входные значения проверяются на происхождение до вызова
 * (см. RequiresGroundedNumbers) — придумать слагаемое нельзя.
 *
 * Данных он не читает и к источникам не обращается вовсе, поэтому доступен
 * при любом состоянии витрины и 1С.
 */
final class CalculatorTool extends BaseTool implements RequiresGroundedNumbers, SourceAgnostic
{
    /**
     * Право на чат: инструмент не открывает доступа ни к каким данным —
     * он считает по числам, которые пользователю уже показали. Привязка
     * к module.analytics закрыла бы вычисления тем ролям, которым остатки
     * и продажи как раз доступны.
     */
    protected string $permission = 'chat.query';

    /**
     * Сколько именованных значений принять за раз.
     *
     * Ограничение защищает не от нагрузки, а от подмены смысла: вычисление
     * на два десятка слагаемых уже не проверяется глазами, и агент вместо
     * пересказа данных начинает строить собственную модель.
     */
    private const MAX_VALUES = 20;

    public function __construct(private readonly SafeCalculator $calculator = new SafeCalculator) {}

    /**
     * Порог, ниже которого число в аргументах считается константой.
     *
     * Дни, месяцы, проценты и знаки округления модель вправе писать сама:
     * это единицы пересчёта, а не утверждение о данных компании. Всё, что
     * крупнее, обязано иметь источник.
     */
    public function groundingThreshold(): float
    {
        return 1000.0;
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'calculate',
            description: 'Посчитать арифметическое выражение по числам, которые УЖЕ вернули другие '
                .'инструменты. Считать в уме запрещено — для любой суммы, разницы, доли, процента, '
                .'среднего или пересчёта «в месяц / в день / на штуку» вызывай этот инструмент. '
                .'Числа крупнее тысячи обязаны быть взяты из результата предыдущего вызова или из '
                .'вопроса пользователя: выдуманное значение будет отклонено. Сначала получи данные '
                .'инструментом, затем передай нужные числа сюда через values и сошлись на них в '
                .'expression по именам. Доступные функции: abs, round, min, max, sqrt, pow.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'expression' => [
                        'type' => 'string',
                        'description' => 'Выражение с именами из values: '
                            .'«(revenue_july - revenue_june) / revenue_june * 100», «stock / daily_sales». '
                            .'Допустимы + - * / % ( ) и функции abs, round, min, max, sqrt, pow.',
                    ],
                    'values' => [
                        'type' => 'object',
                        'description' => 'Именованные числа из результатов инструментов: '
                            .'{"revenue_july": 1250000.5, "revenue_june": 1100000}. '
                            .'Имя — латиницей, значение — ровно то, что вернул инструмент, без округления.',
                        'additionalProperties' => ['type' => 'number'],
                    ],
                    'purpose' => [
                        'type' => 'string',
                        'description' => 'Что именно считаем, одной фразой по-русски: '
                            .'«прирост выручки в процентах». Попадает в ответ как подпись к числу.',
                    ],
                    'precision' => [
                        'type' => 'integer',
                        'description' => 'Знаков после запятой в результате (по умолчанию 2, максимум 6).',
                        'minimum' => 0,
                        'maximum' => 6,
                    ],
                ],
                'required' => ['expression'],
            ],
            requireAuth: true,
            requiredPermissions: ['chat.query'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        $expression = $arguments['expression'] ?? null;

        if (! is_string($expression) || trim($expression) === '') {
            return $this->error('Не передано выражение для вычисления.', 'invalid_query');
        }

        $values = $this->parseValues($arguments['values'] ?? []);

        if (is_string($values)) {
            return $this->error($values, 'invalid_query');
        }

        $precision = $this->parsePrecision($arguments['precision'] ?? null);

        try {
            $result = $this->calculator->evaluate($expression, $values);
        } catch (InvalidExpressionException $e) {
            // Ошибка модели, а не сбой: сообщение перечисляет причину,
            // и следующий вызов получается корректным.
            return $this->error($e->getMessage(), 'invalid_query');
        }

        return $this->success([
            'purpose' => $this->stringOrNull($arguments['purpose'] ?? null),
            'expression' => $expression,
            'values' => $values,
            'result' => round($result, $precision),
            // Полная точность нужна, когда результат идёт входом в следующее
            // вычисление: округлённое значение накапливало бы ошибку, и итог
            // разошёлся бы с суммой, которую видит пользователь.
            'result_exact' => $result,
            'precision' => $precision,
            'note' => 'Вычислено приложением по переданным числам. Единицу измерения '
                .'и валюту бери из результата инструмента, откуда взяты значения.',
        ], 'Вычисление выполнено');
    }

    /**
     * Разобрать именованные значения.
     *
     * @return array<string, float>|string массив значений либо текст ошибки
     */
    private function parseValues(mixed $raw): array|string
    {
        if ($raw === null || $raw === []) {
            return [];
        }

        if (! is_array($raw)) {
            return 'Поле values должно быть объектом вида {"имя": число}.';
        }

        if (count($raw) > self::MAX_VALUES) {
            return sprintf(
                'Слишком много значений: %d при максимуме %d. Разбей вычисление на шаги.',
                count($raw),
                self::MAX_VALUES,
            );
        }

        $values = [];

        foreach ($raw as $name => $value) {
            $name = (string) $name;

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                return sprintf(
                    'Имя «%s» недопустимо: латинские буквы, цифры и подчёркивание, начиная с буквы.',
                    $name,
                );
            }

            if (! is_numeric($value)) {
                // Строка вместо числа означает, что модель передала не цифру
                // из результата, а свой пересказ. Принять её — значит начать
                // считать по угаданному значению.
                return sprintf('Значение «%s» не является числом.', $name);
            }

            $values[$name] = (float) $value;
        }

        return $values;
    }

    private function parsePrecision(mixed $raw): int
    {
        if (! is_numeric($raw)) {
            return 2;
        }

        return max(0, min(6, (int) $raw));
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
