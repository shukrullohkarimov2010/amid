<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Verification;

use App\Services\Verification\AnswerLanguageGuard;
use PHPUnit\Framework\TestCase;

/**
 * Определение языка ответа.
 *
 * Обе ошибки здесь имеют цену, но разную. Пропустить английский ответ —
 * значит показать пользователю текст, который он не читает. Отправить
 * русский ответ на перевод — значит потратить лишний вызов модели и
 * рискнуть искажением при переводе. Поэтому проверяется главным образом
 * то, что таблицы с артикулами, кодами складов и единицами измерения
 * английскими не считаются.
 */
class AnswerLanguageGuardTest extends TestCase
{
    private AnswerLanguageGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->guard = new AnswerLanguageGuard;
    }

    public function test_an_english_answer_needs_translation(): void
    {
        $this->assertTrue($this->guard->needsTranslation(
            "I can see you've shared detailed inventory data for dairy products across warehouses. "
            .'The JSON contains key data points.',
        ));
    }

    public function test_a_chinese_answer_needs_translation(): void
    {
        $this->assertTrue($this->guard->needsTranslation('库存数据如下所示'));
    }

    public function test_a_russian_answer_is_left_alone(): void
    {
        $this->assertFalse($this->guard->needsTranslation(
            'В Казани 378 позиций, из них закончилось 30.',
        ));
    }

    /**
     * Главный случай ложного срабатывания: русский ответ, состоящий
     * в основном из таблицы с артикулами и кодами складов.
     */
    public function test_a_russian_table_of_latin_codes_is_not_english(): void
    {
        $answer = <<<'MARKDOWN'
            В Казани по отделу «Молочные продукты» 12 позиций:

            | Артикул | Остаток | Цена |
            | --- | --- | --- |
            | MILK-00013 | 44 | 59.49 |
            | MILK-00020 | 0 | 1109.99 |
            MARKDOWN;

        $this->assertFalse($this->guard->needsTranslation($answer));
    }

    /**
     * Ответ без букв вовсе (одни цифры) переводить не нужно и нечем.
     */
    public function test_a_numeric_answer_is_not_translated(): void
    {
        $this->assertFalse($this->guard->needsTranslation('378 / 30 / 348'));
        $this->assertFalse($this->guard->needsTranslation(''));
    }

    /**
     * Короткое латинское вкрапление — это название или единица, а не язык.
     */
    public function test_a_short_latin_fragment_alone_is_not_enough(): void
    {
        $this->assertFalse($this->guard->needsTranslation('Гипермаркет Казань, склад S08.'));
    }

    /**
     * Указание переводчику обязано запрещать правку чисел: перевод, меняющий
     * суммы, ничем не лучше выдумки.
     */
    public function test_the_translation_prompt_forbids_changing_numbers(): void
    {
        $messages = $this->guard->translationMessages('Revenue is 1000000.');

        $this->assertSame('system', $messages[0]['role']);
        $this->assertStringContainsString('Числа', $messages[0]['content']);
        $this->assertSame('Revenue is 1000000.', $messages[1]['content']);
    }
}
