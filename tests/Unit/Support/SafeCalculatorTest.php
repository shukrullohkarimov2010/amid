<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Exceptions\InvalidExpressionException;
use App\Support\SafeCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Вычислитель выражений.
 *
 * Строку сюда пишет языковая модель, поэтому проверяется не только
 * арифметика, но и то, что ничего кроме арифметики выполнить нельзя.
 */
class SafeCalculatorTest extends TestCase
{
    private SafeCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = new SafeCalculator;
    }

    public function test_it_respects_operator_precedence(): void
    {
        $this->assertSame(14.0, $this->calculator->evaluate('2 + 3 * 4'));
        $this->assertSame(20.0, $this->calculator->evaluate('(2 + 3) * 4'));
        $this->assertSame(-1.0, $this->calculator->evaluate('2 - 3'));
    }

    public function test_it_substitutes_named_values(): void
    {
        $result = $this->calculator->evaluate(
            '(revenue_july - revenue_june) / revenue_june * 100',
            ['revenue_july' => 1250000.0, 'revenue_june' => 1000000.0],
        );

        $this->assertSame(25.0, round($result, 6));
    }

    public function test_it_supports_the_allowed_functions(): void
    {
        $this->assertSame(5.0, $this->calculator->evaluate('abs(0 - 5)'));
        $this->assertSame(3.33, $this->calculator->evaluate('round(10 / 3, 2)'));
        $this->assertSame(7.0, $this->calculator->evaluate('max(3, 7)'));
        $this->assertSame(3.0, $this->calculator->evaluate('min(3, 7)'));
    }

    /**
     * Деление на ноль — отсутствие ответа, а не ноль. Подмена нулём дала бы
     * правдоподобную цифру там, где показателя не существует.
     */
    public function test_division_by_zero_is_an_error_not_a_zero(): void
    {
        $this->expectException(InvalidExpressionException::class);

        $this->calculator->evaluate('revenue / sales', ['revenue' => 100.0, 'sales' => 0.0]);
    }

    /**
     * Забытое значение обязано остановить вычисление: подстановка нуля
     * вместо него вернула бы ответ, отличающийся от правильного молча.
     */
    public function test_an_unknown_name_stops_the_calculation(): void
    {
        $this->expectException(InvalidExpressionException::class);

        $this->calculator->evaluate('revenue * 2');
    }

    /**
     * Главное свойство: строка от модели не является кодом.
     *
     * @param  string  $expression  выражение, которое обязано быть отвергнуто
     */
    #[DataProvider('hostileExpressions')]
    public function test_it_never_executes_anything_but_arithmetic(string $expression): void
    {
        $this->expectException(InvalidExpressionException::class);

        $this->calculator->evaluate($expression, ['revenue' => 1.0]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostileExpressions(): array
    {
        return [
            'вызов функции PHP' => ['phpinfo()'],
            'системный вызов' => ['system("dir")'],
            'обращение к файлу' => ['file_get_contents("/etc/passwd")'],
            'переменная PHP' => ['$revenue + 1'],
            'конкатенация строк' => ['"a" . "b"'],
            'точка с запятой' => ['1 + 1; phpinfo()'],
            'обратные кавычки' => ['`dir`'],
            'недопустимая функция' => ['exec(revenue)'],
        ];
    }

    public function test_an_infinite_result_is_rejected(): void
    {
        $this->expectException(InvalidExpressionException::class);

        $this->calculator->evaluate('pow(10, 400)');
    }
}
