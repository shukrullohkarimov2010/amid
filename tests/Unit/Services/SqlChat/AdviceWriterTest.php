<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\AdviceWriter;
use App\Services\Verification\AnswerExtractor;
use App\Services\Verification\NumericProvenanceChecker;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Совет пишет модель, но только числами из фактов: выдуманное число возвращается ей один раз, дальше — отчёт по шаблону.
 */
final class AdviceWriterTest extends TestCase
{
    private const SECTIONS = [['title' => 'Списания по видам', 'note' => null, 'rows' => [['operation' => 'Утилизация', 'amount_total' => '913421.75']]]];

    private function write(ScriptedLlm $llm): ?string
    {
        return (new AdviceWriter($llm, new NumericProvenanceChecker(new AnswerExtractor)))->write('как уменьшить списания', 'полные дни продаж', self::SECTIONS, 'ru');
    }

    public function test_the_model_sees_the_facts_and_its_advice_is_returned(): void
    {
        $llm = new ScriptedLlm(["Больше всего теряется на утилизации: 913\u{00A0}421,75 сомони. Проверьте сроки."]);

        $this->assertStringContainsString('913', (string) $this->write($llm));
        $this->assertStringContainsString('Утилизация', $llm->calls[0][1]['content']);
    }

    public function test_an_invented_number_is_sent_back_once_and_the_rewrite_is_used(): void
    {
        $llm = new ScriptedLlm(['Вы сэкономите 500 000 сомони.', 'Проверьте сроки годности.']);

        $this->assertSame('Проверьте сроки годности.', $this->write($llm));
        $this->assertCount(2, $llm->calls);
    }

    public function test_a_second_invented_number_gives_up(): void
    {
        $this->assertNull($this->write(new ScriptedLlm(['Экономия 500 000 сомони.', 'Экономия 700 000 сомони.'])));
    }

    public function test_a_store_the_facts_do_not_name_is_sent_back(): void
    {
        $llm = new ScriptedLlm(['Проверьте магазины Амид-4 и Амид-19.', 'Проверьте сроки годности.']);

        $this->assertSame('Проверьте сроки годности.', $this->write($llm));
        $this->assertStringContainsString('Амид-4, Амид-19', $llm->calls[1][3]['content']);
    }

    public function test_a_store_named_in_the_question_is_allowed(): void
    {
        $writer = new AdviceWriter(new ScriptedLlm(['По Амид-5 разбивки нет: проверьте сроки годности.']), new NumericProvenanceChecker(new AnswerExtractor));

        $this->assertNotNull($writer->write('списания в Амид-5', 'полные дни продаж', self::SECTIONS, 'ru'));
    }

    public function test_an_unavailable_model_gives_up(): void
    {
        $this->assertNull($this->write(new ScriptedLlm));
    }
}
