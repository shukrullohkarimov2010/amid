<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\Glossary;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * «Что такое маржинальность» получает определение, а не цифру.
 */
class GlossaryTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function definitions(): array
    {
        return [
            'маржинальность' => ['что такое маржинальность', 'маржа, делённая на выручку'],
            'маржа' => ['что такое маржа?', 'выручка минус себестоимость'],
            'наценка' => ['Что такое наценка', 'от себестоимости'],
            'средний чек' => ['как считается средний чек', 'число чеков'],
            'abc' => ['что такое ABC анализ', '80%'],
            'abc кириллицей' => ['что такое авс-анализ', '80%'],
            'xyz' => ['что значит XYZ анализ', 'до 10%'],
            'оборачиваемость' => ['что такое оборачиваемость', 'доступный остаток'],
            'лифт' => ['что такое лифт', 'чаще'],
            'с частицей это' => ['что такое выручка это', 'сумма продаж'],
        ];
    }

    #[DataProvider('definitions')]
    public function test_a_known_term_gets_its_definition(string $question, string $fragment): void
    {
        $answer = (new Glossary)->definitionFor($question);

        $this->assertNotNull($answer, $question);
        $this->assertStringContainsString($fragment, $answer);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notDefinitions(): array
    {
        return [
            'значение за период' => ['что такое маржа за июль 2026'],
            'вопрос о величине' => ['какая маржинальность за прошлый месяц'],
            'неизвестный термин' => ['что такое блокчейн'],
            'причина' => ['объясни почему упала выручка'],
            'обычный вопрос' => ['какая выручка за июль'],
        ];
    }

    #[DataProvider('notDefinitions')]
    public function test_a_question_about_a_value_or_an_unknown_term_is_not_a_definition(string $question): void
    {
        $this->assertNull((new Glossary)->definitionFor($question), $question);
    }

    public function test_the_boundaries_match_the_calculation(): void
    {
        // Определения границ ABC/XYZ не должны разойтись с расчётом.
        $tool = file_get_contents(base_path('app/Services/Tools/AbcXyzAnalysisTool.php'));

        $this->assertStringContainsString('ABC_A_THRESHOLD = 80.0', (string) $tool);
        $this->assertStringContainsString('ABC_B_THRESHOLD = 95.0', (string) $tool);
        $this->assertStringContainsString('XYZ_X_THRESHOLD = 10.0', (string) $tool);
        $this->assertStringContainsString('XYZ_Y_THRESHOLD = 25.0', (string) $tool);
    }
}
