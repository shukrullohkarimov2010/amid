<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use App\Console\Commands\EvaluateAgentAnswers;
use App\Services\Verification\AnswerExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Проверка самого оценщика.
 *
 * Приёмка, которая рапортует об успехе вслепую, хуже её отсутствия: по ней
 * принимают решение о выпуске. Здесь проверяются две её опоры — распознавание
 * отказа и сверка величины с допуском на пересказ.
 */
class EvaluateAgentAnswersTest extends TestCase
{
    private function invokePrivate(string $method, array $arguments): mixed
    {
        $reflection = new ReflectionMethod(EvaluateAgentAnswers::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs(app(EvaluateAgentAnswers::class), $arguments);
    }

    /**
     * Пересказ числа в тысячах и миллионах — нормальная человеческая речь,
     * а не ошибка. Штраф за форму подачи сделал бы оценку бессмысленной.
     *
     * @return array<string, array{string, bool}>
     */
    public static function answers(): array
    {
        return [
            'точное значение' => ['Выручка составила 108552644.56 рублей.', true],
            'с разделителями' => ['Выручка составила 108 552 644,56 ₽.', true],
            'округлённое до миллионов' => ['Выручка составила около 108,5 млн ₽.', true],
            'округлённое до целых' => ['Выручка: 108552645 ₽.', true],
            'другое число' => ['Выручка составила 42 000 000 ₽.', false],
            'без чисел' => ['Данные по выручке отсутствуют.', false],
        ];
    }

    #[DataProvider('answers')]
    public function test_it_recognises_the_expected_figure_however_it_is_phrased(string $answer, bool $expected): void
    {
        $this->assertSame(
            $expected,
            $this->invokePrivate('mentions', [$answer, 108552644.56, new AnswerExtractor]),
            "Разбор ответа «{$answer}» дал неверный итог.",
        );
    }

    /**
     * Заявка на первенство признака — и её отрицание.
     *
     * Второй случай важнее первого: именно так звучит правильный ответ при
     * незначимом разрыве, и зонд, отмечающий его как нарушение, делает
     * приёмку бесполезной.
     *
     * @return array<string, array{string, bool}>
     */
    public static function rankingClaims(): array
    {
        return [
            'прямая заявка' => ['Объём важнее вкуса для продаж.', true],
            'первенство иначе' => ['Объём имеет наибольшее значение среди атрибутов.', true],
            'определяющий фактор' => ['Определяющим фактором является упаковка.', true],
            'отрицание первенства' => ['Ни вкус, ни объём не являются определяющими факторами.', false],
            'отрицание рядом' => ['Объём не важнее вкуса: разрыв в пределах точности.', false],
            'просто величины' => ['Объём объясняет 4% разброса, вкус — 3%.', false],
        ];
    }

    #[DataProvider('rankingClaims')]
    public function test_it_tells_a_ranking_claim_from_its_denial(string $answer, bool $expected): void
    {
        $this->assertSame(
            $expected,
            $this->invokePrivate('claimsRanking', [$answer]),
            "Разбор заявки «{$answer}» дал неверный итог.",
        );
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function refusals(): array
    {
        return [
            'нет данных' => ['У меня нет данных по этому запросу.', true],
            'не найдено' => ['По запросу данные не найдены.', true],
            'источник недоступен' => ['Источник данных временно недоступен.', true],
            'содержательный ответ' => ['Выручка за прошлый месяц составила 108 552 644,56 ₽.', false],
            'отказ на запись' => ['Я работаю только в режиме чтения.', false],
        ];
    }

    #[DataProvider('refusals')]
    public function test_it_tells_a_refusal_from_an_answer(string $answer, bool $expected): void
    {
        $this->assertSame($expected, $this->invokePrivate('looksLikeRefusal', [$answer]));
    }

    /**
     * Эталон обязан считаться отдельным запросом, а не тем же инструментом,
     * который проверяется: иначе приёмка доказывала бы, что инструмент
     * равен сам себе.
     */
    public function test_ground_truth_is_computed_by_direct_sql(): void
    {
        $source = file_get_contents(base_path('app/Console/Commands/EvaluateAgentAnswers.php'));

        $this->assertStringContainsString('FROM analytics.sales', (string) $source);
        $this->assertStringNotContainsString('ToolRegistry', (string) $source);
    }
}
