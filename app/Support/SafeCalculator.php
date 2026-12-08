<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\InvalidExpressionException;

/**
 * Вычислитель арифметических выражений.
 *
 * Нужен ровно за тем, чтобы считал не языковая модель. Модель складывает
 * и делит с ошибкой, которую невозможно заметить в тексте ответа: цифры
 * выглядят правдоподобно и согласуются между собой. Поэтому выражение
 * разбирается здесь, а результат возвращается инструментом как обычные
 * данные — со всеми проверками происхождения, что и цифры из витрины.
 *
 * Разбор — рекурсивный спуск по явной грамматике:
 *
 *   expression := term (('+' | '-') term)*
 *   term       := factor (('*' | '/' | '%') factor)*
 *   factor     := ('+' | '-')? primary
 *   primary    := number | identifier | function '(' args ')' | '(' expression ')'
 *
 * eval() здесь нет и быть не может: строку пишет модель, и любой путь,
 * где она превращается в исполняемый код, — это выполнение произвольного
 * кода по тексту из чата.
 */
final class SafeCalculator
{
    /**
     * Функции, разрешённые в выражении.
     *
     * Список закрытый: неизвестное имя — ошибка с перечнем допустимых,
     * а не попытка угадать намерение.
     */
    private const FUNCTIONS = ['abs', 'round', 'min', 'max', 'sqrt', 'pow'];

    private const MAX_LENGTH = 500;

    /** @var list<array{type: string, value: string}> */
    private array $tokens = [];

    private int $position = 0;

    /** @var array<string, float> */
    private array $variables = [];

    /**
     * Вычислить выражение.
     *
     * @param  array<string, float|int>  $variables  именованные значения,
     *                                               подставляемые вместо идентификаторов
     *
     * @throws InvalidExpressionException если выражение синтаксически неверно,
     *                                    содержит неизвестное имя или ведёт
     *                                    к неопределённому результату
     */
    public function evaluate(string $expression, array $variables = []): float
    {
        if (mb_strlen($expression) > self::MAX_LENGTH) {
            throw InvalidExpressionException::because('выражение слишком длинное');
        }

        $this->variables = array_map(static fn (float|int $value): float => (float) $value, $variables);
        $this->tokens = $this->tokenize($expression);
        $this->position = 0;

        if ($this->tokens === []) {
            throw InvalidExpressionException::because('пустое выражение');
        }

        $result = $this->parseExpression();

        if ($this->position < count($this->tokens)) {
            throw InvalidExpressionException::because(
                'лишний символ «'.$this->tokens[$this->position]['value'].'» в конце выражения',
            );
        }

        // Бесконечность и NaN нельзя отдавать как число: в JSON они
        // превращаются в null, и ответ получает пустое место там,
        // где пользователь ждёт итог.
        if (! is_finite($result)) {
            throw InvalidExpressionException::because('результат не является конечным числом');
        }

        return $result;
    }

    /**
     * Разбить выражение на токены.
     *
     * @return list<array{type: string, value: string}>
     */
    private function tokenize(string $expression): array
    {
        $tokens = [];
        $length = mb_strlen($expression);
        $index = 0;

        while ($index < $length) {
            $char = mb_substr($expression, $index, 1);

            if (preg_match('/\s/u', $char) === 1) {
                $index++;

                continue;
            }

            if (preg_match('/[0-9.]/', $char) === 1) {
                $number = '';

                while ($index < $length && preg_match('/[0-9.]/', mb_substr($expression, $index, 1)) === 1) {
                    $number .= mb_substr($expression, $index, 1);
                    $index++;
                }

                if (! is_numeric($number)) {
                    throw InvalidExpressionException::because("«{$number}» не является числом");
                }

                $tokens[] = ['type' => 'number', 'value' => $number];

                continue;
            }

            // Имена переменных приходят от модели и по смыслу описывают
            // показатель («revenue_2025»), поэтому допускаются буквы,
            // цифры и подчёркивание — но не точка и не скобка.
            if (preg_match('/[A-Za-z_]/', $char) === 1) {
                $name = '';

                while ($index < $length && preg_match('/[A-Za-z0-9_]/', mb_substr($expression, $index, 1)) === 1) {
                    $name .= mb_substr($expression, $index, 1);
                    $index++;
                }

                $tokens[] = ['type' => 'name', 'value' => $name];

                continue;
            }

            if (str_contains('+-*/%(),', $char)) {
                $tokens[] = ['type' => 'operator', 'value' => $char];
                $index++;

                continue;
            }

            throw InvalidExpressionException::because("недопустимый символ «{$char}»");
        }

        return $tokens;
    }

    private function parseExpression(): float
    {
        $value = $this->parseTerm();

        while ($this->isOperator('+') || $this->isOperator('-')) {
            $operator = $this->consume()['value'];
            $right = $this->parseTerm();

            $value = $operator === '+' ? $value + $right : $value - $right;
        }

        return $value;
    }

    private function parseTerm(): float
    {
        $value = $this->parseFactor();

        while ($this->isOperator('*') || $this->isOperator('/') || $this->isOperator('%')) {
            $operator = $this->consume()['value'];
            $right = $this->parseFactor();

            if (($operator === '/' || $operator === '%') && $right == 0.0) {
                // Деление на ноль — это не «ноль» и не «бесконечность»,
                // а отсутствие ответа. Подмена нулём дала бы правдоподобную
                // цифру там, где показателя не существует.
                throw InvalidExpressionException::because('деление на ноль');
            }

            $value = match ($operator) {
                '*' => $value * $right,
                '/' => $value / $right,
                default => fmod($value, $right),
            };
        }

        return $value;
    }

    private function parseFactor(): float
    {
        if ($this->isOperator('-')) {
            $this->consume();

            return -$this->parseFactor();
        }

        if ($this->isOperator('+')) {
            $this->consume();

            return $this->parseFactor();
        }

        return $this->parsePrimary();
    }

    private function parsePrimary(): float
    {
        $token = $this->current();

        if ($token === null) {
            throw InvalidExpressionException::because('выражение оборвано');
        }

        if ($token['type'] === 'number') {
            $this->consume();

            return (float) $token['value'];
        }

        if ($token['type'] === 'name') {
            $this->consume();

            if ($this->isOperator('(')) {
                return $this->parseFunction($token['value']);
            }

            return $this->variable($token['value']);
        }

        if ($token['value'] === '(') {
            $this->consume();
            $value = $this->parseExpression();
            $this->expect(')');

            return $value;
        }

        throw InvalidExpressionException::because("неожиданный символ «{$token['value']}»");
    }

    private function parseFunction(string $name): float
    {
        $function = mb_strtolower($name);

        if (! in_array($function, self::FUNCTIONS, true)) {
            throw InvalidExpressionException::because(sprintf(
                'функция «%s» недоступна. Допустимы: %s',
                $name,
                implode(', ', self::FUNCTIONS),
            ));
        }

        $this->expect('(');
        $arguments = [$this->parseExpression()];

        while ($this->isOperator(',')) {
            $this->consume();
            $arguments[] = $this->parseExpression();
        }

        $this->expect(')');

        return $this->applyFunction($function, $arguments);
    }

    /**
     * @param  list<float>  $arguments
     */
    private function applyFunction(string $function, array $arguments): float
    {
        $count = count($arguments);

        return match ($function) {
            'abs' => $count === 1
                ? abs($arguments[0])
                : throw InvalidExpressionException::because('abs принимает один аргумент'),
            'sqrt' => $count === 1
                ? ($arguments[0] < 0
                    ? throw InvalidExpressionException::because('корень из отрицательного числа не определён')
                    : sqrt($arguments[0]))
                : throw InvalidExpressionException::because('sqrt принимает один аргумент'),
            'round' => match ($count) {
                1 => round($arguments[0]),
                2 => round($arguments[0], (int) $arguments[1]),
                default => throw InvalidExpressionException::because('round принимает один или два аргумента'),
            },
            'pow' => $count === 2
                ? $arguments[0] ** $arguments[1]
                : throw InvalidExpressionException::because('pow принимает два аргумента'),
            'min' => $count >= 2
                ? min($arguments)
                : throw InvalidExpressionException::because('min принимает не меньше двух аргументов'),
            'max' => $count >= 2
                ? max($arguments)
                : throw InvalidExpressionException::because('max принимает не меньше двух аргументов'),
            default => throw InvalidExpressionException::because("функция «{$function}» недоступна"),
        };
    }

    private function variable(string $name): float
    {
        if (! array_key_exists($name, $this->variables)) {
            throw InvalidExpressionException::because(sprintf(
                'значение «%s» не передано. Передай его в values вместе с числом из результата инструмента%s',
                $name,
                $this->variables === []
                    ? ''
                    : '. Переданы: '.implode(', ', array_keys($this->variables)),
            ));
        }

        return $this->variables[$name];
    }

    /**
     * @return array{type: string, value: string}|null
     */
    private function current(): ?array
    {
        return $this->tokens[$this->position] ?? null;
    }

    /**
     * @return array{type: string, value: string}
     */
    private function consume(): array
    {
        $token = $this->current();

        if ($token === null) {
            throw InvalidExpressionException::because('выражение оборвано');
        }

        $this->position++;

        return $token;
    }

    private function isOperator(string $operator): bool
    {
        $token = $this->current();

        return $token !== null && $token['type'] === 'operator' && $token['value'] === $operator;
    }

    private function expect(string $operator): void
    {
        if (! $this->isOperator($operator)) {
            throw InvalidExpressionException::because("ожидался символ «{$operator}»");
        }

        $this->consume();
    }
}
